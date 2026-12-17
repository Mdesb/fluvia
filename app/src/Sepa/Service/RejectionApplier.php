<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Crm\Recouvrement\ClientDebtorName;
use App\Organisation\Entity\Etablissement;
use App\Recouvrement\Entity\IncidentImpaye;
use App\Recouvrement\Enum\StatutIncidentImpaye;
use App\Recouvrement\Service\MoteurRecouvrementHandler;
use App\Sepa\Dto\DebtorRef;
use App\Sepa\Dto\RejectionOutcome;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\RejetSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Event\InstalmentDebitRejectedEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * LA SEULE VOIE D'APPLICATION D'UN REJET BANCAIRE (plan sepa-raccordement-bancaire, étape 10, P5).
 *
 * Trois canaux y mènent : la saisie à l'écran (`DeclarerRejetSepaProcessor`), la simulation du module Sport
 * (`SimulerRejetProcessor`) et, à l'étape 13, l'import d'un pain.002 / camt.054. Ce sont des façades : aucune ne porte
 * de règle. Avant ce service, chacune en portait une moitié (la simulation n'écrivait ni `RejetSepa`, ni compteur, ni
 * extourne ; la saisie ne coupait aucun accès pour une verticale autre que le client générique), et elles divergeaient.
 *
 * ── CE QUE FAIT UN REJET, DANS UNE SEULE TRANSACTION ────────────────────────────────────────────
 *
 *  1. ligne `transmise` ou `confirmee` -> `rejetee` (une ligne `preparee`/`validee`/`annulee` n'est pas partie : 409) ;
 *     un RejetSepa est écrit ;
 *  2. l'échéance d'origine passe par le port (`marquerRejetee`, borné à l'établissement), qui désigne le redevable ;
 *  3. SI LA LIGNE ÉTAIT CONFIRMÉE : le compteur de collectes réussies du mandat recule d'une unité (à zéro, la remise suivante
 *     repart en FRST) et `InstalmentDebitRejectedEvent` est émis (Facturation extourne l'encaissement). Une ligne rejetée
 *     avant confirmation n'a rien encaissé : ni compteur, ni événement ;
 *  4. un impayé est ouvert pour le redevable (le moteur de recouvrement applique la politique : accès, représentation) ;
 *  5. la remise passe `confirmee` (état terminal) dès qu'aucune de ses lignes n'est plus `transmise`.
 *
 * ── ÉCHEC FERMÉ ─────────────────────────────────────────────────────────────────────────────────
 *
 * Aucune exception n'est avalée : période comptable close, montant incohérent (422), établissement… défont TOUT (rollback
 * + `clear` du `BatchActionRunner`). Le rejet reste à rejouer une fois corrigé. Le rejeu d'un rejet réussi, lui, ne fait
 * rien (« déjà appliqué ») : l'idempotence tient à l'état de la ligne, `rejetee`.
 *
 * ── VERROU ──────────────────────────────────────────────────────────────────────────────────────
 *
 * Même verrou d'établissement et même relecture que les autres gestes de remise (`BatchActionRunner`) : un rejet et
 * une confirmation simultanés se suivent. Le contrôle de périmètre de l'APPELANT (404) se fait avant, dans la façade.
 */
final class RejectionApplier
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BatchActionRunner $runner,
        private readonly CompositeEcheanceSepaSource $source,
        private readonly MoteurRecouvrementHandler $recovery,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Date d'un corps de requête, format strict `AAAA-MM-JJ` (jamais un format relatif comme `+1 year`, jamais un 500).
     * Absente : aujourd'hui.
     */
    public static function parseDate(mixed $value): \DateTimeImmutable
    {
        if (null === $value) {
            return new \DateTimeImmutable('today');
        }
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new UnprocessableEntityHttpException('« dateRejet » doit être une date valide au format AAAA-MM-JJ.');
        }

        return $date;
    }

    /**
     * La ligne d'un établissement qui porte cette référence d'échéance (simulation Sport : on part de l'échéance).
     * Une ligne partie (`transmise`/`confirmee`) l'emporte ; à défaut une ligne déjà rejetée (rejeu), puis n'importe
     * quelle autre (qui sera refusée en 409). `null` : aucune ligne, la façade répond 422.
     */
    public function findLineByOrigin(Etablissement $establishment, string $originReference): ?LigneRemiseSepa
    {
        /** @var list<LigneRemiseSepa> $lines */
        $lines = $this->em->getRepository(LigneRemiseSepa::class)->createQueryBuilder('l')
            ->innerJoin('l.remise', 'r')
            ->andWhere('IDENTITY(r.etablissement) = :establishment')
            ->andWhere('l.referenceOrigine = :origin')
            ->setParameter('establishment', $establishment->getId(), 'uuid')
            ->setParameter('origin', $originReference)
            ->orderBy('r.dateCreation', 'DESC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()->getResult();

        foreach ([[SepaLineStatus::Transmise, SepaLineStatus::Confirmee], [SepaLineStatus::Rejetee]] as $wanted) {
            foreach ($lines as $line) {
                if (\in_array($line->getStatut(), $wanted, true)) {
                    return $line;
                }
            }
        }

        return $lines[0] ?? null;
    }

    /**
     * @throws ConflictHttpException            ligne non partie (`preparee`, `validee`, `annulee`) ; règlement à compenser introuvable… (voir Facturation)
     * @throws UnprocessableEntityHttpException motif invalide, remise sans établissement, montant incohérent
     */
    public function apply(LigneRemiseSepa $line, string $reasonCode, ?string $reasonLabel, \DateTimeImmutable $date): RejectionOutcome
    {
        $reasonCode = trim($reasonCode);
        if ('' === $reasonCode || mb_strlen($reasonCode) > 4) {
            throw new UnprocessableEntityHttpException('Le code motif doit compter de 1 à 4 caractères (code retour SEPA, ex. AM04).');
        }
        if (null !== $reasonLabel && mb_strlen($reasonLabel) > 255) {
            throw new UnprocessableEntityHttpException('Le libellé du motif ne doit pas dépasser 255 caractères.');
        }
        $batch = $line->getRemise();
        if (null === $batch) {
            throw new UnprocessableEntityHttpException('Ligne sans remise.');
        }
        $lineId = $line->getId();

        /** @var RejectionOutcome|null $outcome */
        $outcome = null;
        $this->runner->run($batch, 'sepa.rejet_applique', function (RemiseSepa $r) use ($lineId, $reasonCode, $reasonLabel, $date, &$outcome): bool|array {
            // Relue par le runner après le verrou : c'est l'état courant, pas celui d'avant l'attente.
            $line = $this->lineOf($r, $lineId);
            $outcome = $this->applyUnderLock($r, $line, $reasonCode, $reasonLabel, $date);

            return $outcome->alreadyApplied() ? false : [
                'ligne' => $lineId->toRfc4122(),
                'codeMotif' => $reasonCode,
                'suite' => $outcome->followUp,
            ];
        });
        \assert($outcome instanceof RejectionOutcome);

        return $outcome;
    }

    private function applyUnderLock(RemiseSepa $batch, LigneRemiseSepa $line, string $code, ?string $label, \DateTimeImmutable $date): RejectionOutcome
    {
        if (SepaLineStatus::Rejetee === $line->getStatut()) {
            $existing = $this->em->getRepository(RejetSepa::class)->findOneBy(['ligne' => $line], ['dateSaisie' => 'ASC']);
            if (null === $existing) {
                // Ligne `rejetee` sans trace de rejet (donnée incohérente) : on ne fabrique pas un objet non persisté, on le dit.
                throw new ConflictHttpException('Cette ligne est déjà marquée rejetée mais aucun rejet n\'est enregistré : vérifiez-la avant de rejouer.');
            }
            $incident = $this->em->getRepository(IncidentImpaye::class)->findOneBy(['rejetOrigine' => $existing]);
            $existing->setSuiteRecouvrement(RejectionOutcome::ALREADY_APPLIED);

            return new RejectionOutcome($existing, RejectionOutcome::ALREADY_APPLIED, $incident, $existing->getAvertissement());
        }
        if (!\in_array($line->getStatut(), [SepaLineStatus::Transmise, SepaLineStatus::Confirmee], true)) {
            throw new ConflictHttpException(sprintf(
                'Seule une ligne partie à la banque (transmise ou confirmée) peut être rejetée ; celle-ci est « %s ».',
                $line->getStatut()->value,
            ));
        }
        $establishment = $batch->getEtablissement();
        if (null === $establishment) {
            throw new UnprocessableEntityHttpException('Remise sans établissement.');
        }

        // ⚠ APRÈS la détection du rejeu et du refus d'état : un rejeu ne rend jamais 422. Bornes de date : jamais après
        //   aujourd'hui ; jamais avant le geste qui a fait partir la ligne (dépôt, à défaut validation). On ne borne PAS sur la
        //   date de prélèvement : un rejet bancaire (IBAN invalide, mandat refusé, pain.002 RJCT) arrive avant elle.
        if ($date > new \DateTimeImmutable('today')) {
            throw new UnprocessableEntityHttpException('La date du rejet ne peut pas être postérieure à aujourd\'hui.');
        }
        $sentAt = $batch->getTransmiseLe() ?? $batch->getValideeLe();
        if (null !== $sentAt && $date < $sentAt->setTime(0, 0)) {
            throw new UnprocessableEntityHttpException('La date du rejet ne peut pas précéder le dépôt de la remise (' . $sentAt->format('d/m/Y') . ').');
        }

        $wasConfirmed = SepaLineStatus::Confirmee === $line->getStatut();
        $warning = null;
        $origin = $line->getReferenceOrigine();

        $rejection = $this->newRejection($line, $code, $label, $date);
        $this->em->persist($rejection);
        $line->setStatut(SepaLineStatus::Rejetee)->setRejeteeLe(new \DateTimeImmutable());

        $result = null === $origin ? RejectionResult::notMine() : $this->source->marquerRejetee($establishment, $origin);

        if ($wasConfirmed) {
            // Le compteur a été incrémenté par ligne à la confirmation : il recule du même pas (zéro => la remise suivante repart en FRST).
            // Sous le verrou : le compteur se relit au dernier état validé (REPEATABLE READ), jamais l'instantané d'avant l'attente.
            $mandate = $line->getMandat();
            if (null !== $mandate) {
                $this->em->refresh($mandate, LockMode::PESSIMISTIC_WRITE);
                $mandate->decrementerCollectesReussies();
            }
            if (null !== $origin) {
                $warning = $this->dispatchReversal($batch, $line, $origin, $establishment, $date);
            }
        }

        $debtor = $this->debtorOf($result, $line);
        $incident = null;
        $followUp = RejectionOutcome::NO_DEBTOR;
        if (null !== $debtor) {
            $open = null === $origin ? null : $this->openIncident($establishment, $origin, $debtor->reference);
            if (null !== $open) {
                $incident = $open;
                $followUp = RejectionOutcome::INCIDENT_ALREADY_OPEN;
            } else {
                $incident = $this->recovery->detecterRejet(
                    etablissement: $establishment,
                    typeRedevable: $debtor->type,
                    referenceRedevable: $debtor->reference,
                    montantCentimes: $line->getMontantCentimes(),
                    dateRejet: $date,
                    codeRetour: $code,
                    libelleRetour: $label,
                    referenceEcheanceOrigine: $origin,
                    rejetSepa: $rejection,
                );
                $followUp = RejectionOutcome::INCIDENT_OPENED;
            }
        }

        // État terminal de la remise : plus aucune ligne en route. (Une remise déjà `confirmee` le reste.)
        if (StatutRemiseSepa::Transmise === $batch->getStatut()) {
            $stillInTransit = false;
            foreach ($batch->getLignes() as $other) {
                if (SepaLineStatus::Transmise === $other->getStatut()) {
                    $stillInTransit = true;
                    break;
                }
            }
            if (!$stillInTransit) {
                $batch->setStatut(StatutRemiseSepa::Confirmee);
            }
        }

        if (null !== $warning) {
            // Ne jamais effacer l'avertissement d'un impayé déjà ouvert par un rejet sans avertissement.
            $incident?->setSepaWarning($warning);
        }
        $rejection->setAvertissement($warning);
        $this->em->flush();
        $rejection->setSuiteRecouvrement($followUp)->setAvertissement($warning);

        return new RejectionOutcome($rejection, $followUp, $incident, $warning);
    }

    /**
     * Émet l'extourne de l'encaissement confirmé, dans la transaction du rejet. Mêmes références que la confirmation
     * (`ConfirmLinesHandler` : `referenceTransmission ?? messageId`), sans quoi le règlement à compenser ne se retrouve pas.
     * L'événement se valide lui-même ; ses bornes sont traduites en 422 (jamais un 500 pour une donnée de la ligne).
     * Aucune exception du dispatch n'est avalée : un rejet consommé sans extourne laisserait la trésorerie surévaluée.
     */
    private function dispatchReversal(RemiseSepa $batch, LigneRemiseSepa $line, string $origin, Etablissement $establishment, \DateTimeImmutable $date): ?string
    {
        try {
            $event = new InstalmentDebitRejectedEvent(
                $origin,
                $batch->getReferenceTransmission() ?? $batch->getMessageId() ?? '',
                $line->getEndToEndId(),
                $line->getMontantCentimes(),
                $date,
                $establishment->getId(),
            );
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException('Rejet impossible à répercuter sur l\'encaissement : ' . $e->getMessage());
        }
        $this->dispatcher->dispatch($event);
        // Les audits `sepa.extourne_non_appliquee` / `sepa.extourne_reprise` du listener partent avec la transaction du rejet.
        $this->em->flush();

        return $event->reversalNote();
    }

    /** Le redevable désigné par la verticale ; à défaut de verticale qui reconnaisse la référence, le client du mandat. */
    private function debtorOf(RejectionResult $result, LigneRemiseSepa $line): ?DebtorRef
    {
        if ($result->recognized) {
            return $result->debtor;
        }
        $client = $line->getMandat()?->getClient();

        return null === $client ? null : new DebtorRef(ClientDebtorName::TYPE, (string) $client->getId());
    }

    /**
     * L'impayé non soldé qui existe déjà pour cette échéance et ce redevable, s'il y en a un. Borné à l'ÉTABLISSEMENT (un impayé d'un autre tenant ne fait pas obstacle) et sur le couple, et non sur
     * la seule échéance : deux redevables peuvent partager une référence si une verticale la fabrique sans garantie d'unicité.
     */
    private function openIncident(Etablissement $establishment, string $origin, string $reference): ?IncidentImpaye
    {
        foreach ($this->em->getRepository(IncidentImpaye::class)->findBy([
            'etablissement' => $establishment,
            'referenceEcheanceOrigine' => $origin,
            'referenceRedevable' => $reference,
        ]) as $incident) {
            if (StatutIncidentImpaye::Resolu !== $incident->getStatut()) {
                return $incident;
            }
        }

        return null;
    }

    private function newRejection(LigneRemiseSepa $line, string $code, ?string $label, \DateTimeImmutable $date): RejetSepa
    {
        return (new RejetSepa())
            ->setLigne($line)
            ->setEndToEndId($line->getEndToEndId())
            ->setMndtId($line->getMandat()?->getRum() ?? '')
            ->setCodeMotif($code)
            ->setLibelleMotif($label)
            ->setDateRejet($date);
    }

    private function lineOf(RemiseSepa $batch, Uuid $lineId): LigneRemiseSepa
    {
        foreach ($batch->getLignes() as $line) {
            if ($line->getId()->equals($lineId)) {
                return $line;
            }
        }
        throw new ConflictHttpException('La ligne n\'appartient plus à cette remise.');
    }
}
