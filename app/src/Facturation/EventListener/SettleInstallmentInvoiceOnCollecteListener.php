<?php

declare(strict_types=1);

namespace App\Facturation\EventListener;

use App\Audit\Service\JournalAudit;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\InstallmentInvoice;
use App\Facturation\Enum\StatutFacture;
use App\Facturation\Service\ReglementFactureHandler;
use App\Securite\Entity\Utilisateur;
use App\Securite\Enum\StatutUtilisateur;
use App\Sepa\Event\EcheancesCollecteesEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Une échéance SEPA prélevée SOLDE sa facture — et l'argent entre au grand livre.
 *
 * ── LE TROU QUE CE LOT FERME ────────────────────────────────────────────────────────────────────
 *
 * La facture d'échéance naît à l'échéance (avant le prélèvement), au journal FAC : la créance 411 est
 * débitée. Jusqu'ici, un prélèvement RÉUSSI ne produisait NI règlement NI écriture d'encaissement :
 * la créance restait débitrice au grand livre alors que l'argent était rentré. On solde donc la
 * facture sur la collecte, ce qui écrit l'encaissement (journal ENC : 512 trésorerie / 411 client) et
 * lettre la créance — exactement le geste manquant.
 *
 * ── D2 : ÉVÉNEMENT, PAS D'APPEL DIRECT ─────────────────────────────────────────────────────────
 *
 * `App\Sepa` émet `EcheancesCollecteesEvent` ; c'est ICI (Facturation) qu'on résout la pièce. Même
 * sens de dépendance et même patron que `SettleInvoiceOnIncidentResolvedListener`, qui solde sur la
 * résolution d'un impayé. On réutilise `ReglementFactureHandler` : aucun second moteur d'écritures.
 *
 * ── LE MOYEN « PRÉLÈVEMENT », DÉDIÉ ────────────────────────────────────────────────────────────
 *
 * On enregistre le règlement sous le moyen `prelevement` (référentiel comptable, compte de
 * trésorerie 512 par exploitant — voir `Version20260921120000`). C'est un moyen SYSTÈME, INACTIF :
 * l'encaissement d'un prélèvement est automatique, il ne se choisit pas à un pavé — mais on le
 * retrouve ici par son code (une recherche par code ne filtre pas l'actif).
 */
#[AsEventListener]
final class SettleInstallmentInvoiceOnCollecteListener
{
    /** Un compte système dédié, créé paresseusement : la trace dit QUI a soldé (pas « système » tout court). */
    private const EMAIL_SYSTEME = 'systeme+sepa-encaissement@fluvia.local';

    /** Le prélèvement SEPA : moyen dédié au référentiel (compte banque 512), inactif car système. */
    private const MOYEN = 'prelevement';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReglementFactureHandler $reglements,
        private readonly JournalAudit $journal,
    ) {
    }

    public function __invoke(EcheancesCollecteesEvent $event): void
    {
        // Résolu paresseusement : on ne crée le compte système que s'il y a au moins une facture à
        // solder (une remise peut ne porter que des échéances non encore facturées).
        $auteur = null;

        foreach ($event->referencesOrigine as $reference) {
            $reservation = $this->em->getRepository(InstallmentInvoice::class)
                ->findOneBy(['originReference' => $reference]);
            $invoiceId = $reservation?->getInvoiceId();
            if ($invoiceId === null) {
                // Échéance sans facture émise (arriéré pas encore facturé) : rien à solder ici.
                continue;
            }

            // ⚠ CLOISONNEMENT. La référence d'origine est globalement unique mais opaque : on ne solde que la facture
            //    de l'établissement qui a confirmé la remise. Une autre est ignorée ET tracée (dans l'établissement de
            //    la remise, sans exposer la pièce de l'autre).
            if (!$reservation->getEtablissement()?->getId()->equals($event->etablissementId)) {
                $this->nonSolde($event, 'reference_inconnue', 'ReferenceOrigine', $reference);
                continue;
            }

            $facture = $this->em->getRepository(Facture::class)->find($invoiceId);
            if (!$facture instanceof Facture) {
                $this->nonSolde($event, 'reference_inconnue', 'ReferenceOrigine', $reference);
                continue;
            }
            if (!$facture->getEtablissement()?->getId()->equals($event->etablissementId)) {
                $this->nonSolde($event, 'reference_inconnue', 'ReferenceOrigine', $reference);
                continue;
            }

            // Le verrou de la facture et les gardes sous verrou sont dans `ReglementFactureHandler::enregistrer` : un règlement
            // concurrent qui a soldé la facture entre-temps y est refusé (409), ce qui se trace ci-dessous (`reglement_refuse`).

            // ⚠ IDEMPOTENCE. `enregistrer` lève un 409 sur une facture qui n'attend plus de paiement,
            // et une collecte peut être rejouée (reprise). On saute donc AVANT d'appeler, sur le même
            // critère que la garde interne du handler : un rejeu devient un no-op, pas une erreur.
            // Mais « ne plus attendre de paiement » ne se tait pas : réglée à la main, annulée, avoirisée, c'est
            // de l'argent encaissé sans écriture, que l'exploitant doit voir (audit).
            if (!\in_array(
                $facture->getStatut(),
                [StatutFacture::EnAttentePaiement, StatutFacture::PartiellementReglee],
                true,
            )) {
                $this->nonSolde($event, 'facture_non_soldable_' . $facture->getStatut()->value, 'Facture', (string) $facture->getId());
                continue;
            }

            try {
                $this->reglements->enregistrer(
                    $facture,
                    // Le solde restant dû = le TTC pour une facture d'échéance encore non réglée.
                    $facture->getSoldeDu(),
                    self::MOYEN,
                    $event->referenceTransmission,
                    $auteur ??= $this->auteurSysteme(),
                );
            } catch (\Throwable $echec) {
                // ⚠ L'ÉCHEC D'UNE FACTURE NE BLOQUE PAS LES AUTRES. Une remise solde N factures ;
                // qu'une seule refuse (période comptable close, mapping trésorerie absent, écart de
                // solde…) ne doit pas laisser les N-1 autres impayées. On passe : le trou se voit
                // alors sur UNE facture au grand livre, pas en silence sur toute la remise.
                //
                // Il se voit aussi dans l'audit (G-9). `enregistrer` n'écrit le règlement qu'avec son écriture
                // d'encaissement (un seul flush) : un refus ne laisse aucun règlement orphelin. `enregistrer` ne
                // flushe pas l'audit, l'appelant (confirmation de remise) le fait.
                //
                // ⚠ SEUL UN REFUS MÉTIER SE TAIT (liste blanche : `HttpExceptionInterface`, ce que lèvent les gardes de
                //    `ReglementFactureHandler`, `PaymentLedgerPoster`, ses résolveurs et le lettrage : 409/422). Tout le reste
                //    (deadlock InnoDB, connexion perdue, EntityManager fermé, bogue) est RELANCÉ : InnoDB tue alors la
                //    transaction côté serveur, et continuer en autocommit ferait « commiter » le runner sans effet, avec un 200.
                //    Relancé, le runner défait tout (rollback + `clear`) : la confirmation échoue en bloc et se rejoue.
                if (!$echec instanceof HttpExceptionInterface) {
                    throw $echec;
                }
                $this->nonSolde($event, 'reglement_refuse', 'Facture', (string) $facture->getId(), $echec::class);
            }
        }
    }

    /**
     * Trace « encaissé mais pas soldé » dans l'établissement de la remise (G-9), avec un motif.
     * `reference_inconnue` sert à la fois pour une facture introuvable et pour une pièce d'un autre établissement : deux motifs
     * seraient un oracle d'existence inter-établissements.
     */
    private function nonSolde(EcheancesCollecteesEvent $event, string $motif, string $cibleType, string $cibleId, ?string $detail = null): void
    {
        // `cibleId` tient dans sa colonne (64) quelle que soit la référence reçue.
        $entree = $this->journal->enregistrer('sepa.encaissement_non_solde', $cibleType, mb_substr($cibleId, 0, 64), $event->etablissementId);
        $entree->setValeurApres(array_filter(['motif' => $motif, 'detail' => $detail, 'reference' => $event->referenceTransmission], static fn (?string $v): bool => null !== $v));
    }

    private function auteurSysteme(): Utilisateur
    {
        $existant = $this->em->getRepository(Utilisateur::class)->findOneBy(['email' => self::EMAIL_SYSTEME]);
        if ($existant instanceof Utilisateur) {
            return $existant;
        }

        $utilisateur = (new Utilisateur())
            ->setEmail(self::EMAIL_SYSTEME)
            ->setNom('Système (encaissement des échéances SEPA)')
            ->setStatut(StatutUtilisateur::Actif)
            ->setMotDePasse(bin2hex(random_bytes(32)))
            ->setRolesSecurite(['ROLE_SYSTEME']);
        $this->em->persist($utilisateur);
        $this->em->flush();

        return $utilisateur;
    }
}
