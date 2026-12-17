<?php

declare(strict_types=1);

namespace App\Facturation\Service;

use App\Compta\Entity\EcritureComptable;
use App\Compta\Service\LedgerEntryReverser;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\ReglementFacture;
use App\Facturation\Enum\StatutFacture;
use App\Securite\Entity\Utilisateur;
use App\Sepa\Event\InstalmentDebitRejectedEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Annule le règlement d'une facture par PRÉLÈVEMENT quand la banque rejette ce prélèvement après coup
 * (plan sepa-raccordement-bancaire, étape 9, U-3 : extourne, pas d'avoir).
 *
 * ── CE QUE LE GESTE POSE, ET CE QU'IL NE TOUCHE PAS ─────────────────────────────────────────────
 *
 *  1. une écriture d'EXTOURNE de l'encaissement 512/411 (`LedgerEntryReverser`, journal EXT, liée par `pieceExtourneDe`) ;
 *  2. un `ReglementFacture` NÉGATIF (même montant, moyen `prelevement`) qui porte cette écriture : le solde dû se
 *     corrige tout seul (`Facture::getMontantRegle()` somme les règlements), patron D45 de
 *     {@see InvoiceSettlementCorrectionHandler} ;
 *  3. le statut de la facture (`payee` -> `en_attente_paiement`, ou `partiellement_reglee`).
 *
 * La facture elle-même n'est PAS modifiée : la chaîne NF525 de Facturation scelle le contenu (numéro, totaux, lignes),
 * ni les règlements ni le statut ; son empreinte reste donc intacte (voir `FactureInalterableListener`). Un avoir ne
 * conviendrait pas : il annulerait la vente alors que le client doit toujours l'argent.
 *
 * ── IDEMPOTENCE : UN RÈGLEMENT NE SE COMPENSE QU'UNE FOIS ────────────────────────────────────────
 *
 * Le règlement à compenser est le règlement POSITIF `prelevement` de la facture, de cette référence, dont l'écriture
 * d'encaissement n'a pas encore d'extourne (lecture verrouillante). Le lien est celui du grand livre (`pieceExtourneDe`),
 * pas une convention de libellé : il ne se brouille pas par une troncature de 64 caractères. Quand il n'y a rien à compenser,
 * le résultat DIT pourquoi (jamais un silence qui consommerait le rejet) :
 *  - `deja_compense` : un règlement de cette référence est déjà compensé (rejeu) ;
 *  - `aucun_reglement_a_compenser` : la facture ne porte aucun règlement de prélèvement non compensé (ligne jamais encaissée) ;
 *  - `autre_reference_non_compensee` : aucun règlement sous cette référence, mais la facture porte un règlement de prélèvement
 *    non compensé SOUS UNE AUTRE RÉFÉRENCE (cas réel : une ligne confirmée alors que la facture était déjà payée par une autre
 *    remise n'a produit aucun règlement). Ce n'est plus un 409 : il bloquait en boucle un rejet légitime. Le rejet s'applique,
 *    l'émetteur trace le motif (`sepa.extourne_non_appliquee`) et l'exploitant règle l'autre prélèvement à la main.
 * Le règlement ne peut pas dépasser le montant du rejet (422) : la collecte pose le SOLDE dû, qui est INFÉRIEUR au montant de la
 * ligne quand la facture avait reçu un paiement partiel avant le prélèvement ; on compense alors exactement ce que la collecte a
 * réglé, pas la ligne entière. Un règlement SUPÉRIEUR au prélèvement rejeté est incohérent : refusé, à reprendre à la main
 * (`POST /compta/ecritures/{id}/extourne`, puis rejouer). Un encaissement déjà extourné hors SEPA
 * (`POST /compta/ecritures/{id}/extourne`) reçoit son règlement négatif rattaché à CETTE extourne, sans seconde extourne.
 *
 * ── VERROU ET TRANSACTION (calqués sur {@see ReglementFactureHandler}) ──────────────────────────
 *
 * Le verrou de la facture est la PREMIÈRE lecture (`refresh` PESSIMISTIC_WRITE : MariaDB est en REPEATABLE READ, une
 * lecture ordinaire verrait l'état d'avant un commit concurrent). Hors transaction, le geste ouvre la sienne (rollback +
 * `clear` sur échec, pas `wrapInTransaction` qui ferme l'EntityManager) ; dans celle d'un appelant il n'ouvre rien.
 * Le geste flushe : deux extournes d'affilée dans une même transaction sont donc sûres (numéro de séquence du journal EXT).
 *
 * ⚠ AUCUNE EXCEPTION N'EST AVALÉE ICI NI CHEZ L'ABONNÉ : période close, compte manquant, écriture d'un autre profil
 * remontent à l'appelant, qui défait tout. Un rejet consommé sans extourne surévalue la trésorerie.
 */
final class SettlementReversalHandler
{
    private const METHOD = 'prelevement';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LedgerEntryReverser $reverser,
        private readonly ResolveurComptesFacturation $accounts,
    ) {
    }

    /**
     * @param Uuid                         $expectedEstablishmentId établissement de l'appelant : une facture d'un autre est refusée (409) AVANT tout verrou
     * @param string                       $reference               référence du règlement à compenser (celle posée à la confirmation)
     * @param int                          $amountCents             montant du prélèvement rejeté : le règlement retenu ne peut pas le dépasser (422)
     * @param Utilisateur|\Closure():Utilisateur $author            auteur du règlement négatif ; une fermeture n'est appelée que s'il y a un règlement à compenser
     * @param string|null                  $endToEndId              identifiant de bout en bout (jeu SEPA, 35 au plus), seule donnée libre d'un libellé scellé
     *
     * @throws ConflictHttpException             facture d'un autre établissement
     * @throws UnprocessableEntityHttpException règlement à compenser supérieur au montant du rejet (un règlement inférieur est compensé en entier)
     * @throws \InvalidArgumentException        `$endToEndId` hors du jeu SEPA
     */
    public function reverse(Facture $invoice, Uuid $expectedEstablishmentId, string $reference, int $amountCents, Utilisateur|\Closure $author, ?string $endToEndId = null): SettlementReversalResult
    {
        if (null !== $endToEndId && 1 !== preg_match(InstalmentDebitRejectedEvent::END_TO_END_PATTERN, $endToEndId)) {
            throw new \InvalidArgumentException('« endToEndId » doit compter de 1 à 35 caractères du jeu SEPA.');
        }
        // Défense en profondeur (le listener le fait aussi) : avant le verrou, sur la facture telle que l'appelant la tient.
        $this->assertEstablishment($invoice, $expectedEstablishmentId);

        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            return $this->reverseUnderLock($invoice, $expectedEstablishmentId, $reference, $amountCents, $author, $endToEndId);
        }

        $connection->beginTransaction();
        try {
            $result = $this->reverseUnderLock($invoice, $expectedEstablishmentId, $reference, $amountCents, $author, $endToEndId);
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->em->clear();

            throw $e;
        }
    }

    private function assertEstablishment(Facture $invoice, Uuid $expected): void
    {
        if (true !== $invoice->getEtablissement()?->getId()->equals($expected)) {
            throw new ConflictHttpException('Extourne impossible : cette facture n\'appartient pas à l\'établissement du rejet.');
        }
    }

    private function reverseUnderLock(Facture $invoice, Uuid $expectedEstablishmentId, string $reference, int $amountCents, Utilisateur|\Closure $author, ?string $endToEndId): SettlementReversalResult
    {
        // Première lecture de la transaction : le verrou (dernier état validé).
        $this->em->refresh($invoice, LockMode::PESSIMISTIC_WRITE);
        $this->assertEstablishment($invoice, $expectedEstablishmentId);
        $establishment = $invoice->getEtablissement();
        \assert(null !== $establishment);
        $connection = $this->em->getConnection();
        $invoiceId = $invoice->getId()->toBinary();

        // « Compensé » = un règlement de la facture porte une extourne de l'écriture d'encaissement du règlement.
        $uncompensated = 'NOT EXISTS (SELECT 1 FROM facturation_reglement n'
            . ' JOIN compta_ecriture_comptable x ON x.id = n.ecriture_encaissement_id'
            . ' WHERE n.facture_id = p.facture_id AND x.piece_extourne_de_id = p.ecriture_encaissement_id)';
        $row = $connection->fetchAssociative(
            'SELECT p.id, p.montant FROM facturation_reglement p'
            . ' WHERE p.facture_id = ? AND p.moyen = ? AND p.reference = ? AND p.montant > 0 AND ' . $uncompensated
            . ' ORDER BY p.date_reglement, p.id LIMIT 1 FOR UPDATE',
            [$invoiceId, self::METHOD, $reference],
        );
        if (false === $row) {
            // Rien à compenser sous CETTE référence : on dit pourquoi, jamais un silence qui consommerait le rejet.
            if (false !== $connection->fetchOne(
                'SELECT 1 FROM facturation_reglement p WHERE p.facture_id = ? AND p.moyen = ? AND p.reference = ? AND p.montant > 0 LIMIT 1 FOR UPDATE',
                [$invoiceId, self::METHOD, $reference],
            )) {
                return SettlementReversalResult::skipped(SettlementReversalResult::ALREADY_COMPENSATED);
            }
            if (false !== $connection->fetchOne(
                'SELECT 1 FROM facturation_reglement p WHERE p.facture_id = ? AND p.moyen = ? AND p.montant > 0 AND ' . $uncompensated . ' LIMIT 1 FOR UPDATE',
                [$invoiceId, self::METHOD],
            )) {
                return SettlementReversalResult::skipped(SettlementReversalResult::OTHER_REFERENCE_UNCOMPENSATED);
            }

            return SettlementReversalResult::skipped(SettlementReversalResult::NO_SETTLEMENT);
        }

        $settlementCents = (int) round(((float) $row['montant']) * 100);
        $settlement = $this->em->find(ReglementFacture::class, Uuid::fromBinary($row['id']));
        $entry = $settlement?->getEcritureEncaissement();
        if (null === $settlement || null === $entry) {
            throw new UnprocessableEntityHttpException('Extourne impossible : le règlement à compenser n\'a pas d\'écriture d\'encaissement.');
        }

        // L'encaissement a pu être extourné HORS SEPA (POST /compta/ecritures/{id}/extourne) : on rattache le règlement négatif à
        // CETTE extourne (lecture verrouillante, dernier état validé), sans en créer une seconde.
        $existingId = $connection->fetchOne(
            'SELECT id FROM compta_ecriture_comptable WHERE piece_extourne_de_id = ? LIMIT 1 FOR UPDATE',
            [$entry->getId()->toBinary()],
        );
        $reused = false !== $existingId;

        // La collecte règle le SOLDE dû (inférieur à la ligne si la facture avait un paiement partiel) : on compense ce règlement
        // en entier. Un règlement supérieur au prélèvement rejeté ne s'explique pas : on n'écrit rien (reprise manuelle) — sauf si
        // l'encaissement est DÉJÀ extourné à la main : il ne reste alors qu'à rattacher le règlement négatif, le montant ne risque plus rien.
        if (!$reused && $settlementCents > $amountCents) {
            throw new UnprocessableEntityHttpException('Extourne impossible : le règlement à compenser dépasse le montant du prélèvement rejeté. Extournez l\'encaissement à la main (écriture comptable) puis rejouez le rejet.');
        }

        // Le profil qui a écrit l'encaissement (`ReglementFactureHandler`) : celui de la facture, à défaut celui de l'établissement.
        $profile = $invoice->getProfilExploitant() ?? $this->accounts->profilPour($establishment);
        $now = new \DateTimeImmutable();
        $label = mb_substr('Rejet SEPA ' . ($endToEndId ?? '') . ' facture ' . ($invoice->getNumero() ?? ''), 0, 255);

        if ($reused) {
            $reversalEntry = $this->em->find(EcritureComptable::class, Uuid::fromBinary($existingId));
            if (null === $reversalEntry || true !== $reversalEntry->getProfilExploitant()?->getId()->equals($profile->getId())) {
                throw new ConflictHttpException('Extourne impossible : l\'extourne existante n\'appartient pas au profil exploitant de la facture.');
            }
        } else {
            $reversalEntry = $this->reverser->reverse($profile, $entry, $label, $now);
        }

        $negative = (new ReglementFacture())
            ->setFacture($invoice)
            ->setMontant('-' . ltrim((string) $row['montant'], '-'))
            ->setMoyen(self::METHOD)
            ->setReference(mb_substr('Rejet SEPA ' . ($endToEndId ?? $reference), 0, 64))
            ->setDateReglement($now)
            ->setAuteur($author instanceof \Closure ? $author() : $author)
            ->setEcritureEncaissement($reversalEntry);
        $invoice->addReglement($negative);
        $this->em->persist($negative);

        // Net APRÈS compensation, sur une lecture verrouillante (pas la collection, périmée sous REPEATABLE READ).
        $netBeforeCents = (int) round(((float) $connection->fetchOne(
            'SELECT COALESCE(SUM(montant), 0) FROM facturation_reglement WHERE facture_id = ? FOR UPDATE',
            [$invoiceId],
        )) * 100);
        $netCents = $netBeforeCents - $settlementCents;
        if (\in_array($invoice->getStatut(), [StatutFacture::Payee, StatutFacture::PartiellementReglee], true)) {
            $totalCents = (int) round(((float) $invoice->getTotalTTC()) * 100);
            $invoice->setStatut(match (true) {
                $netCents <= 0 => StatutFacture::EnAttentePaiement,
                $netCents >= $totalCents => StatutFacture::Payee,
                default => StatutFacture::PartiellementReglee,
            });
        }

        // Un seul flush : écriture d'extourne, règlement négatif et statut partent ensemble.
        $this->em->flush();

        return SettlementReversalResult::reversed($negative, $reused, $settlementCents, $settlement->getId()->toRfc4122());
    }
}
