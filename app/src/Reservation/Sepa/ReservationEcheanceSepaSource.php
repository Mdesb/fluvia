<?php

declare(strict_types=1);

namespace App\Reservation\Sepa;

use App\Organisation\Entity\Etablissement;
use App\Reservation\Entity\FacturationNoShow;
use App\Reservation\Enum\ModeFacturationNoShow;
use App\Reservation\Enum\StatutFacturationNoShow;
use App\Crm\Recouvrement\ClientDebtorName;
use App\Sepa\Dto\DebtorRef;
use App\Sepa\Dto\DueState;
use App\Sepa\Dto\EcheanceSepaDue;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\StatutMandatSepa;
use App\Sepa\Port\EcheanceSepaSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Implémentation du port `EcheanceSepaSource` (plan §3/§5, comme `App\Membership\Sepa\SportEcheanceSepaSource`)
 * pour le mode `prelevement_differe` (squelette documenté, Risque n°1 du plan) : fournit au module SEPA
 * partagé les `FacturationNoShow` en attente (`referenceEcheanceSepa` renseignée, statut `à_facturer`)
 * dont le bénéficiaire dispose d'un mandat SEPA actif. Taguée `sepa.echeance_source` (services.yaml).
 */
final class ReservationEcheanceSepaSource implements EcheanceSepaSource
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array
    {
        /** @var list<FacturationNoShow> $facturations */
        $facturations = $this->em->getRepository(FacturationNoShow::class)->createQueryBuilder('f')
            ->join('f.reservation', 'r')
            ->addSelect('r')
            ->join('f.regleAppliquee', 'regle')
            ->andWhere('IDENTITY(r.etablissement) = :etab')
            ->andWhere('regle.modeFacturation = :mode')
            ->andWhere('f.statut = :statut')
            ->andWhere('f.referenceEcheanceSepa IS NOT NULL')
            ->setParameter('etab', $etablissement->getId(), 'uuid')
            ->setParameter('mode', ModeFacturationNoShow::PrelevementDiffere->value)
            ->setParameter('statut', StatutFacturationNoShow::AFacturer->value)
            ->getQuery()->getResult();

        $dues = [];
        foreach ($facturations as $facturation) {
            $client = $facturation->getReservation()?->getOrganisateur()?->getClient();
            if ($client === null) {
                continue;
            }
            $mandat = $this->em->getRepository(MandatSepa::class)->findOneBy(['client' => $client, 'etablissement' => $etablissement, 'statut' => StatutMandatSepa::Actif], ['dateSignature' => 'ASC', 'id' => 'ASC']);
            if ($mandat === null) {
                continue;
            }

            $dues[] = new EcheanceSepaDue(
                referenceOrigine: (string) $facturation->getId(),
                mandatId: $mandat->getId(),
                montantCentimes: (int) round(((float) $facturation->getMontant()) * 100),
                libelle: 'No-show réservation ' . (string) $facturation->getReservation()?->getId(),
                dateEcheance: $dateExecution,
                derniereEcheanceEngagement: true,
                paiementUnique: true,
            );
        }

        return $dues;
    }

    public function marquerTransmises(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
    {
        // Rien à poser : le no-show reste « à facturer » tant que l'encaissement n'est pas confirmé.
    }

    /** Confirmation de l'encaissement : seul moment où le no-show devient « facturé ». */
    public function marquerCollectees(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
    {
        foreach ($referencesOrigine as $reference) {
            $facturation = $this->owned($etablissement, $reference);
            if ($facturation !== null && $facturation->getStatut() === StatutFacturationNoShow::AFacturer) {
                $facturation->setStatut(StatutFacturationNoShow::Facturee);
            }
        }
    }

    /**
     * Le no-show n'est pas un abonnement : le redevable est le client (impayé seul, aucun accès coupé).
     * Aucun état de rejet n'est porté ici : un no-show déjà « facturé » le reste, et un rejeu rend
     * de nouveau le redevable (l'idempotence est tenue par la ligne de remise, étape 10).
     */
    public function marquerRejetee(Etablissement $etablissement, string $referenceOrigine): RejectionResult
    {
        $facturation = $this->owned($etablissement, $referenceOrigine);
        if ($facturation === null) {
            return RejectionResult::notMine();
        }
        $client = $facturation->getReservation()?->getOrganisateur()?->getClient();

        return $client === null
            ? RejectionResult::withoutDebtor()
            : RejectionResult::withDebtor(new DebtorRef(ClientDebtorName::TYPE, (string) $client->getId()));
    }

    public function currentState(Etablissement $etablissement, \DateTimeImmutable $collectionDate, array $referencesOrigine): array
    {
        $states = [];
        foreach (array_unique($referencesOrigine) as $reference) {
            $facturation = $this->owned($etablissement, $reference);
            if ($facturation === null) {
                continue;
            }
            // Mêmes conditions que `echeancesDues()` : à facturer, en prélèvement différé, avec sa référence d'échéance.
            $due = $facturation->getStatut() === StatutFacturationNoShow::AFacturer
                && $facturation->getReferenceEcheanceSepa() !== null
                && $facturation->getRegleAppliquee()?->getModeFacturation() === ModeFacturationNoShow::PrelevementDiffere;
            $client = $facturation->getReservation()?->getOrganisateur()?->getClient();
            $mandat = $client === null ? null : $this->em->getRepository(MandatSepa::class)->findOneBy(['client' => $client, 'etablissement' => $etablissement, 'statut' => StatutMandatSepa::Actif], ['dateSignature' => 'ASC', 'id' => 'ASC']);
            $states[] = new DueState(
                referenceOrigine: $reference,
                mandatId: $mandat?->getId(),
                montantCentimes: (int) round(((float) $facturation->getMontant()) * 100),
                stillDue: $due,
                reason: $due ? null : sprintf('no-show « %s » (exonéré, contesté, déjà facturé ou retiré du prélèvement différé)', $facturation->getStatut()->value),
            );
        }

        return $states;
    }

    /** La facturation désignée, si elle est de cet établissement (via sa réservation). */
    private function owned(Etablissement $etablissement, string $reference): ?FacturationNoShow
    {
        $facturation = Uuid::isValid($reference) ? $this->em->getRepository(FacturationNoShow::class)->find($reference) : null;
        if (!$facturation instanceof FacturationNoShow) {
            return null;
        }
        $proprietaire = $facturation->getReservation()?->getEtablissement();

        return $proprietaire !== null && $proprietaire->getId()->equals($etablissement->getId()) ? $facturation : null;
    }
}
