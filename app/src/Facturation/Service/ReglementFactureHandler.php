<?php

declare(strict_types=1);

namespace App\Facturation\Service;

use App\Compta\Entity\CompteComptable;
use App\Compta\Entity\EcritureComptable;
use App\Compta\Entity\LettrageEcriture;
use App\Compta\Entity\LigneEcriture;
use App\Compta\Entity\MoyenPaiement;
use App\Compta\Entity\ProfilExploitant;
use App\Compta\Service\LettrageHandler;
use App\Compta\Service\PaymentLedgerPoster;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\ReglementFacture;
use App\Facturation\Enum\StatutFacture;
use App\Securite\Entity\Utilisateur;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Règlement d'une facture directe (RG-FACT-06, `plan-facturation.md` §1.5). Trace le règlement dans le
 * domaine Facturation (montant, moyen, référence), **écrit son encaissement au grand livre**, et
 * lettre au moment où le cumul atteint le total TTC (CA-5). Aucun second mécanisme de lettrage n'est
 * créé : la réconciliation reste portée par M6 (`LettrageHandler`).
 *
 * ── CE QUI A CHANGÉ LE 08/09, ET POURQUOI CE N'ÉTAIT PAS VISIBLE ────────────────────────────────
 *
 * Ce service enregistrait le règlement puis lettrait la ligne 411 de la facture — **seule**, contre
 * rien. Aucune écriture ne constatait l'encaissement : le journal `ENC` existait, était semé dans
 * chaque plan comptable, et n'avait jamais reçu une ligne. Mesuré en préproduction le 08/09 :
 * `FA-2026-00001` portait `411000` débit 360,00, ses deux virements étaient bien enregistrés, sa
 * ligne 411 était lettrée — et il n'existait **aucun** débit de trésorerie en face. La créance
 * restait au bilan et l'argent n'entrait jamais dans les comptes.
 *
 * Rien ne pouvait le signaler : l'écran affichait un solde à zéro, le statut passait à `payee`, et
 * un lettrage existait. Les trois marqueurs qu'on regarde disaient « réglé ». Seul le grand livre
 * disait le contraire, et aucun écran ne le lit.
 */
final class ReglementFactureHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LettrageHandler $lettrage,
        private readonly PaymentLedgerPoster $encaissements,
        private readonly ResolveurComptesFacturation $comptes,
    ) {
    }

    /**
     * ⚠ ATOMIQUE ET VERROUILLÉ. Sans transaction ouverte (chemin HTTP manuel), le geste ouvre la sienne : verrou de la
     * facture, gardes, écriture, règlement, lettrage tiennent ensemble ou pas du tout (rollback + `clear`, pas
     * `wrapInTransaction` qui ferme l'EntityManager). DBAL 4 imbrique TOUJOURS par savepoints (mesuré dans
     * `Connection::beginTransaction`) : ici, dans la transaction d'un appelant (confirmation SEPA, impayé résolu), on
     * n'ouvre rien, l'appelant garde la main sur son atomicité.
     *
     * Le verrou (`refresh` PESSIMISTIC_WRITE : `SELECT … FOR UPDATE`, dernière valeur validée) est pris AVANT toute garde et
     * toute modification de la facture ; le solde se calcule sur une lecture verrouillante des règlements (sous REPEATABLE
     * READ, la collection rechargée par un SELECT simple peut venir d'un instantané antérieur au commit d'un règlement concurrent).
     */
    public function enregistrer(Facture $facture, string $montant, string $moyen, ?string $reference, Utilisateur $auteur): ReglementFacture
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            return $this->enregistrerSousVerrou($facture, $montant, $moyen, $reference, $auteur);
        }

        $connection->beginTransaction();
        try {
            $reglement = $this->enregistrerSousVerrou($facture, $montant, $moyen, $reference, $auteur);
            $connection->commit();

            return $reglement;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->em->clear();

            throw $e;
        }
    }

    private function enregistrerSousVerrou(Facture $facture, string $montant, string $moyen, ?string $reference, Utilisateur $auteur): ReglementFacture
    {
        $this->em->refresh($facture, LockMode::PESSIMISTIC_WRITE);
        $dejaRegle = (int) round(((float) $this->em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(montant), 0) FROM facturation_reglement WHERE facture_id = ? FOR UPDATE',
            [$facture->getId()->toBinary()],
        )) * 100);

        if (!\in_array($facture->getStatut(), [StatutFacture::EnAttentePaiement, StatutFacture::PartiellementReglee], true)) {
            throw new ConflictHttpException('Règlement impossible : facture non en attente de paiement (RG-FACT-06).');
        }
        if ((float) $montant <= 0.0) {
            throw new UnprocessableEntityHttpException('Le montant du règlement doit être positif.');
        }

        $soldeAvantCentimes = (int) round(((float) $facture->getTotalTTC()) * 100) - $dejaRegle;
        $soldeAvant = $soldeAvantCentimes / 100;
        if ((float) $montant > $soldeAvant + 0.001) {
            throw new UnprocessableEntityHttpException('Le règlement dépasse le solde restant dû.');
        }

        // ⚠ RÉSOUDRE LE MOYEN AVANT D'ÉCRIRE QUOI QUE CE SOIT. `$moyen` est une chaîne libre côté
        //    contrat d'API ; l'écriture d'encaissement, elle, a besoin de l'entité et de son compte de
        //    trésorerie. Résoudre après le `persist` laisserait un règlement enregistré sans écriture
        //    en cas de code inconnu — exactement la moitié de geste qu'on est en train de corriger.
        $moyenPaiement = $this->em->getRepository(MoyenPaiement::class)->findOneBy(['code' => $moyen]);
        if (!$moyenPaiement instanceof MoyenPaiement) {
            throw new UnprocessableEntityHttpException(sprintf('Moyen de paiement inconnu : « %s ».', $moyen));
        }

        $profil = $facture->getProfilExploitant();
        if (!$profil instanceof ProfilExploitant) {
            throw new UnprocessableEntityHttpException('Facture sans profil exploitant : impossible d\'écrire l\'encaissement.');
        }

        $reglement = new ReglementFacture();
        $reglement->setFacture($facture);
        $reglement->setMontant($montant);
        $reglement->setMoyen($moyen);
        $reglement->setReference($reference);
        $reglement->setAuteur($auteur);

        // --- L'écriture d'encaissement (G-2) : débit trésorerie du moyen, crédit compte client. ---
        //
        // Le compte crédité est CELUI DE LA LIGNE 411 DE LA FACTURE quand elle existe, et non un 411
        // résolu à neuf : la créance doit s'éteindre sur le compte exact où elle est née, sinon le
        // lettrage groupé rapproche deux lignes de comptes différents et le solde du client ne revient
        // jamais à zéro. Le repli n'existe que pour une facture sans écriture — cas qu'aucun chemin
        // d'émission ne produit aujourd'hui, mais qu'on ne suppose pas absent.
        $ligneClient = $facture->getLigneEcritureClient();
        $compteClient = $ligneClient?->getCompte() ?? $this->comptes->compteClient($profil);
        $destinataire = $facture->getDestinataire();
        $montantCentimes = (int) round(((float) $montant) * 100);

        $ecriture = $this->encaissements->post(
            $profil,
            $moyenPaiement,
            $montantCentimes,
            $reglement->getDateReglement(),
            $compteClient,
            'Encaissement facture ' . ($facture->getNumero() ?? ''),
            counterpartyType: 'crm_client',
            counterpartyId: $destinataire?->getClientRef(),
            counterpartyLabel: $destinataire?->denomination(),
        );
        $reglement->setEcritureEncaissement($ecriture);

        // ⚠ LE RÈGLEMENT N'EXISTE QU'AVEC SON ÉCRITURE. Il était persisté et flushé AVANT `post()` : un refus de
        //    l'écriture (pas de compte de trésorerie pour le moyen, période close, taux « hors champ » absent) laissait un
        //    règlement SANS écriture, soldeDu à zéro et facture restée « en attente » : plus jamais soldable. `post()` ne
        //    demande pas l'identifiant du règlement : on l'écrit d'abord, puis règlement et écriture partent dans UN flush.
        $facture->addReglement($reglement);
        $this->em->persist($reglement);
        $this->em->flush();

        // Le statut se pose AVANT le lettrage, dans le même flush que règlement et écriture : un lettrage qui échoue ne
        // laisse plus une facture au solde nul mais restée « en attente » (non soldable). Le solde vient de la lecture verrouillante.
        $soldeApresCentimes = $soldeAvantCentimes - $montantCentimes;
        $facture->setStatut($soldeApresCentimes <= 0 ? StatutFacture::Payee : StatutFacture::PartiellementReglee);
        $this->em->flush();

        if ($soldeApresCentimes <= 0 && $ligneClient !== null) {
            // ⚠ LETTRAGE GROUPÉ, ET IL DOIT PORTER TOUS LES RÈGLEMENTS, PAS SEULEMENT LE DERNIER.
            //    `lettrerGroupe()` exige Σdébit = Σcrédit : une facture de 360 réglée en 200 puis
            //    160 ne s'équilibre qu'en présentant la ligne débitrice de la facture ET les deux
            //    lignes créditrices. Le chemin fournisseur a buté sur ce même point (« Défaut 5 »).
            //
            //    Ce qui remplaçait ce geste — `lettrer()` sur la seule ligne de la facture —
            //    marquait la créance soldée sans qu'aucune écriture ne la solde : la ligne 411
            //    restait débitrice au grand livre, lettrée contre rien.
            //
            // ⚠ SEULES LES LIGNES NON ENCORE LETTRÉES. Après le rejet d'un prélèvement (étape 9 du plan SEPA), la
            //    créance de la facture et l'encaissement d'origine sont DÉJÀ lettrés entre eux, il n'existe aucun
            //    délettrage, et `lettrerGroupe()` refuse une ligne lettrée (409). Reste à rapprocher la ligne
            //    débitrice de l'extourne (créance rouverte) et le nouvel encaissement : leurs montants s'égalent.
            $lignes = [];
            $reglementsLettres = [];
            $creanceLettree = $this->estLettree($ligneClient);
            if (!$creanceLettree) {
                $lignes[] = $ligneClient;
            }
            foreach ($facture->getReglements() as $precedent) {
                $ligne = $this->ligneClientDe($precedent->getEcritureEncaissement(), $compteClient);
                if ($ligne !== null && !$this->estLettree($ligne)) {
                    $lignes[] = $ligne;
                    $reglementsLettres[] = $precedent;
                }
            }

            if (\count($lignes) > 1) {
                $lettrages = $this->lettrage->lettrerGroupe($lignes, $auteur, $reglement->getDateReglement());
                $code = $lettrages[0]->getReconciliationCode();
                foreach ($reglementsLettres as $precedent) {
                    $precedent->setReconciliationCode($code);
                }
            } elseif ($creanceLettree) {
                // Créance déjà lettrée sans aucune ligne rouverte à lui rapprocher (lettrage manuel préalable) : on ne
                // laisse pas une facture « payée » sans pouvoir la lettrer en silence, le refus est celui de toujours.
                throw new ConflictHttpException('Lettrage impossible : la créance de la facture est déjà lettrée.');
            }
        }
        $this->em->flush();

        return $reglement;
    }

    private function estLettree(LigneEcriture $ligne): bool
    {
        return null !== $this->em->getRepository(LettrageEcriture::class)->findOneBy(['ligne' => $ligne->getId()]);
    }

    /** La ligne de l'écriture d'encaissement qui porte le compte client — celle qui se lettre. */
    private function ligneClientDe(?EcritureComptable $ecriture, CompteComptable $compteClient): ?LigneEcriture
    {
        if ($ecriture === null) {
            return null;
        }

        foreach ($ecriture->getLignes() as $ligne) {
            if ($ligne->getCompte()?->getId()->equals($compteClient->getId())) {
                return $ligne;
            }
        }

        return null;
    }
}
