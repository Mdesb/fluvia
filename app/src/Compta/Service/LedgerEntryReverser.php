<?php

declare(strict_types=1);

namespace App\Compta\Service;

use App\Compta\Dto\DirectLedgerEntryLine;
use App\Compta\Entity\EcritureComptable;
use App\Compta\Entity\ProfilExploitant;
use App\Compta\Enum\NatureOperation;
use App\Compta\Regime\RegimeComptableResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Extourne d'une écriture scellée, appelable par un autre module (U-3 du plan SEPA : le rejet d'un
 * prélèvement déjà encaissé contre-passe l'écriture d'encaissement 512/411, il ne fabrique PAS d'avoir).
 *
 * ── CE QUE C'EST, ET CE QUE CE N'EST PAS ────────────────────────────────────────────────────────
 *
 * Même geste que `App\Compta\State\ExtourneEcritureProcessor` (POST /compta/ecritures/{id}/extourne),
 * sans lui : le processeur est une opération HTTP (il lit l'entité désérialisée, la période de
 * l'origine, flush seul) et n'est pas appelable depuis un listener. On ne le modifie pas. Ce qui est
 * repris : inversion stricte débit/crédit, journal `NatureOperation::Extourne` (EXT), statut
 * `Controlee`, `pieceExtourneDe`. Ce qui diffère, sciemment :
 *
 *  - la période est celle de la DATE DE L'EXTOURNE (`$date`), pas celle de l'origine : contre-passer
 *    dans une période déjà close est interdit (RG-CLOTURE-10), et c'est la période courante qui doit
 *    porter la correction. Période close -> 409, par {@see DirectLedgerEntryBuilder} ;
 *  - un second appel sur la même origine est REFUSÉ (409). Le processeur HTTP ne le refuse pas : sur
 *    un encaissement, une seconde contre-passation doublerait l'annulation de la trésorerie ;
 *  - on n'extourne pas une extourne (422 : son journal n'est pas celui des encaissements) ni une
 *    écriture non scellée (422) ;
 *  - seule une écriture du journal des ENCAISSEMENTS du régime s'extourne (422) : ce service est le
 *    geste « un règlement est annulé », pas une extourne générique (une vente se corrige par un avoir) ;
 *  - l'appelant désigne le profil exploitant qu'il attend ; une écriture d'un autre profil est refusée
 *    (409) avant toute lecture ;
 *  - `$date` ne peut précéder l'écriture d'origine ni être future (422) : ces bornes empêchent
 *    `resoudreOuCreer()` de fabriquer une période fantôme (mois lointain jamais ouvert par un comptable).
 *
 * ⚠ `venteOrigine` n'est PAS recopié (différence voulue avec le processeur HTTP). Une écriture portant
 * à la fois `venteOrigine` et `pieceExtourneDe` est lue par `ProjectionVenteDoctrineAdapter::
 * venteOriginesDejaExtournees()` comme « vente déjà extournée » : l'avoir réel de cette vente ne
 * serait alors jamais comptabilisé. Annuler un règlement n'annule pas la vente.
 *
 * ── SCELLEMENT ──────────────────────────────────────────────────────────────────────────────────
 *
 * `ScellementEcritureHandler::sceller()` est appelé par {@see DirectLedgerEntryBuilder}, strictement
 * tel quel. Aucune logique de chaîne ici.
 *
 * ── TRANSACTION ET CONCURRENCE (à lire avant d'appeler) ─────────────────────────────────────────
 *
 * Ne flush PAS (convention de `DirectLedgerEntryBuilder` et `PaymentLedgerPoster`) : la transaction
 * est celle de l'appelant. Le refus de double extourne est une lecture VERROUILLANTE
 * (`SELECT … FOR UPDATE`) : elle lit le dernier état validé, pas l'instantané REPEATABLE READ de la
 * transaction, donc voit une extourne commitée ailleurs après la première lecture de l'appelant, et
 * attend une extourne concurrente en cours. L'appelant garde le verrou de SON objet métier (la ligne
 * de remise). Pas de contrainte d'unicité sur `pieceExtourneDe` : elle changerait le comportement
 * HTTP actuel (décision de Maxime, plan §9). Deux extournes de la même origine dans un même flush
 * sont aussi vues (file d'insertion de l'UnitOfWork).
 *
 * ⚠ `sceller()` lit le dernier maillon en base : deux écritures du MÊME journal EXT scellées sans flush
 * entre elles recevraient le même numéro de séquence (contrainte d'unicité au flush). Le service le
 * refuse d'avance par une `\LogicException` : l'appelant flushe entre deux extournes.
 *
 * ⚠ Ne pas avaler les exceptions de ce service dans un listener de rejet : un rejet consommé sans
 * extourne laisse la trésorerie surévaluée (plan §9).
 */
final class LedgerEntryReverser
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegimeComptableResolver $regimes,
        private readonly PeriodeComptableResolver $periods,
        private readonly DirectLedgerEntryBuilder $builder,
    ) {
    }

    /**
     * @param ProfilExploitant $expectedProfile profil de l'appelant ; l'écriture doit lui appartenir
     *
     * @throws ConflictHttpException             écriture d'un autre profil, origine déjà extournée ou
     *                                           elle-même une extourne, période de `$date` close
     * @throws UnprocessableEntityHttpException origine non scellée, hors journal des encaissements, ligne
     *                                           sans compte ou taux, ou `$date` hors bornes
     * @throws \LogicException                  une extourne du même journal est déjà en attente de flush
     */
    public function reverse(ProfilExploitant $expectedProfile, EcritureComptable $entry, string $label, \DateTimeImmutable $date): EcritureComptable
    {
        $profile = $entry->getProfilExploitant();
        // Avant toute autre lecture ou écriture, comparaison par identifiant.
        if ($profile === null || !$profile->getId()->equals($expectedProfile->getId())) {
            throw new ConflictHttpException('Extourne impossible : cette écriture n\'appartient pas au profil exploitant attendu.');
        }
        if (!$entry->estScellee()) {
            throw new UnprocessableEntityHttpException('Extourne impossible : seule une écriture scellée s\'extourne.');
        }

        $regime = $this->regimes->pour($profile);
        $paymentJournal = $regime->journalPour($profile, NatureOperation::Encaissements);
        if ($entry->getJournal() === null || !$entry->getJournal()->getId()->equals($paymentJournal->getId())) {
            throw new UnprocessableEntityHttpException('Extourne impossible : seule une écriture du journal des encaissements s\'extourne.');
        }
        if ($entry->getPieceExtourneDe() !== null) {
            throw new ConflictHttpException('Extourne impossible : cette écriture est déjà une extourne.');
        }

        // Bornes de date : elles empêchent `resoudreOuCreer()` de créer une période fantôme.
        $day = $date->format('Y-m-d');
        if ($day < $entry->getDateEcriture()->format('Y-m-d')) {
            throw new UnprocessableEntityHttpException('Extourne impossible : la date précède celle de l\'écriture d\'origine.');
        }
        if ($day > (new \DateTimeImmutable('today'))->format('Y-m-d')) {
            throw new UnprocessableEntityHttpException('Extourne impossible : la date ne peut pas être dans le futur.');
        }

        if ($this->alreadyReversed($entry)) {
            throw new ConflictHttpException('Extourne impossible : cette écriture a déjà été extournée.');
        }

        $reversalJournal = $regime->journalPour($profile, NatureOperation::Extourne);
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if ($pending instanceof EcritureComptable
                && $pending->getProfilExploitant()?->getId()->equals($profile->getId()) === true
                && $pending->getJournal()?->getId()->equals($reversalJournal->getId()) === true) {
                throw new \LogicException('Une extourne du journal EXT est déjà en attente : flush requis entre deux extournes du même journal (numéro de séquence).');
            }
        }

        $source = $entry->getLignes()->toArray();
        $lines = [];
        foreach ($source as $line) {
            $account = $line->getCompte();
            $rate = $line->getTauxTva();
            if ($account === null || $rate === null) {
                throw new UnprocessableEntityHttpException('Extourne impossible : une ligne de l\'écriture n\'a pas de compte ou de taux.');
            }
            $lines[] = new DirectLedgerEntryLine(
                compte: $account,
                debitCentimes: $line->getCreditCentimes(),
                creditCentimes: $line->getDebitCentimes(),
                tauxTva: $rate,
                libelle: $label,
                counterpartyType: $line->getCounterpartyType(),
                counterpartyId: $line->getCounterpartyId(),
                counterpartyLabel: $line->getCounterpartyLabel(),
            );
        }

        $reversal = $this->builder->construire(
            $profile,
            $reversalJournal,
            $this->periods->resoudreOuCreer($profile, $date),
            $date,
            $label,
            $lines,
            null, // pas de `venteOrigine` : voir l'en-tête (l'avoir réel de la vente resterait non comptabilisé).
        );

        // Hors payload scellé (journal, date, vente, lignes : compte, débit, crédit, taux) et pas encore
        // flushé : posés après coup sans toucher au scellement. Les lignes sont dans l'ordre d'ajout.
        $reversal->setPieceExtourneDe($entry);
        foreach (array_values($reversal->getLignes()->toArray()) as $i => $new) {
            $new->setAxeSite($source[$i]->getAxeSite());
            $new->setAxeActivite($source[$i]->getAxeActivite());
            $new->setAxeFinanceur($source[$i]->getAxeFinanceur());
        }

        return $reversal;
    }

    private function alreadyReversed(EcritureComptable $entry): bool
    {
        // Insertions en attente (pas encore visibles en base).
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if ($pending instanceof EcritureComptable && $pending->getPieceExtourneDe() === $entry) {
                return true;
            }
        }

        // Lecture verrouillante : dernier état validé, pas l'instantané REPEATABLE READ (voir l'en-tête).
        return false !== $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM compta_ecriture_comptable WHERE piece_extourne_de_id = ? LIMIT 1 FOR UPDATE',
            [$entry->getId()->toBinary()],
        );
    }
}
