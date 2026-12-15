<?php

declare(strict_types=1);

namespace App\Tests\Sport\Api;

use App\Membership\Entity\EcheanceSepa;
use App\Membership\Enum\StatutEcheanceSepa;
use App\Membership\Sepa\SportEcheanceSepaSource;
use App\Organisation\Entity\Etablissement;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Port\EcheanceSepaSource;
use App\Sepa\Service\CompositeEcheanceSepaSource;
use App\Tests\Sport\SportApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Raccordement bancaire, étape 3 : cycle de l'échéance Sport au travers du port, bornée à
 * l'établissement et monotone, et agrégation par `CompositeEcheanceSepaSource`.
 */
final class EcheanceSepaSourceCycleTest extends SportApiTestCase
{
    public function testTransmiseALEnvoiPreleveeALaConfirmationRejeteeAuRejet(): void
    {
        [$em, $remise, $echeance, $etab] = $this->montage();
        $id = (string) $echeance->getId();
        $source = new SportEcheanceSepaSource($em);

        $source->marquerTransmises($etab, $remise, [$id]);
        $em->flush();
        $em->clear();
        $echeance = $em->find(EcheanceSepa::class, $id);
        self::assertSame(StatutEcheanceSepa::Transmise, $echeance->getStatut(), 'persisté après flush + clear');
        self::assertNull($echeance->getDateExecutionReelle(), 'rien d\'encaissé tant que la banque ne l\'a pas confirmé');

        $remise = $em->find(RemiseSepa::class, $remise->getId());
        $etab = $em->find(Etablissement::class, $etab->getId());
        $source->marquerCollectees($etab, $remise, [$id]);
        self::assertSame(StatutEcheanceSepa::Prelevee, $echeance->getStatut());
        $date = $echeance->getDateExecutionReelle();
        self::assertNotNull($date);

        // Rejeu de la confirmation : sans effet, la date n'est pas réécrite.
        $source->marquerCollectees($etab, $remise, [$id]);
        self::assertSame($date, $echeance->getDateExecutionReelle());

        $resultat = $source->marquerRejetee($etab, $id);
        self::assertSame(StatutEcheanceSepa::Rejetee, $echeance->getStatut());
        self::assertTrue($resultat->recognized);
        self::assertSame('sport.abonnement_fitness', $resultat->debtor?->type);
        self::assertSame((string) $echeance->getAbonnement()?->getId(), $resultat->debtor?->reference);

        // Rejeu du rejet : la mienne, mais plus de redevable (pas de 2e recouvrement).
        $rejeu = $source->marquerRejetee($etab, $id);
        self::assertTrue($rejeu->recognized);
        self::assertNull($rejeu->debtor);

        // Une confirmation après un rejet est refusée.
        $source->marquerCollectees($etab, $remise, [$id]);
        self::assertSame(StatutEcheanceSepa::Rejetee, $echeance->getStatut());
    }

    public function testRejeterUneEcheanceTransmiseEtConfirmerUneJamaisTransmise(): void
    {
        [$em, $remise, $echeance, $etab] = $this->montage();
        $source = new SportEcheanceSepaSource($em);
        $id = (string) $echeance->getId();

        $source->marquerTransmises($etab, $remise, [$id]);
        self::assertTrue($source->marquerRejetee($etab, $id)->debtor !== null, 'une transmise se rejette');

        $autre = $this->autreEcheance($em, $echeance);
        $source->marquerCollectees($etab, $remise, [(string) $autre->getId()]);
        // Étape 5 : la génération n'appelle plus `marquerCollectees`, `AVenir` n'est plus un état confirmable.
        self::assertSame(StatutEcheanceSepa::AVenir, $autre->getStatut(), 'une échéance jamais transmise ne se confirme pas');
    }

    /** Un statut hors cycle ne bouge pas et ne rend aucun redevable. */
    public function testLesEcheancesGeleesAnnuleesOuPreleveesNeTransmettentPas(): void
    {
        [$em, $remise, $echeance, $etab] = $this->montage();
        $source = new SportEcheanceSepaSource($em);

        foreach ([StatutEcheanceSepa::Gelee, StatutEcheanceSepa::Annulee, StatutEcheanceSepa::Prelevee] as $statut) {
            $echeance->setStatut($statut);
            $source->marquerTransmises($etab, $remise, [(string) $echeance->getId()]);
            self::assertSame($statut, $echeance->getStatut(), $statut->value . ' ne passe pas en transmise');
        }

        foreach ([StatutEcheanceSepa::Gelee, StatutEcheanceSepa::Annulee] as $statut) {
            $echeance->setStatut($statut);
            $resultat = $source->marquerRejetee($etab, (string) $echeance->getId());
            self::assertTrue($resultat->recognized);
            self::assertNull($resultat->debtor);
            self::assertSame($statut, $echeance->getStatut(), 'jamais rejetée depuis ' . $statut->value);
            $source->marquerCollectees($etab, $remise, [(string) $echeance->getId()]);
            self::assertSame($statut, $echeance->getStatut(), 'jamais collectée depuis ' . $statut->value);
        }
    }

    public function testUneEcheanceDUnAutreEtablissementNeBougePasEtNeRendAucunRedevable(): void
    {
        [$em, $remise, $echeance, $etab] = $this->montage();
        $etranger = $this->autreEtablissement($em, $etab);
        $source = new SportEcheanceSepaSource($em);
        $id = (string) $echeance->getId();

        $source->marquerTransmises($etranger, $remise, [$id]);
        $source->marquerCollectees($etranger, $remise, [$id]);
        $resultat = $source->marquerRejetee($etranger, $id);

        self::assertSame(StatutEcheanceSepa::AVenir, $echeance->getStatut(), 'la vraie échéance de A ne bouge pas pour B');
        self::assertFalse($resultat->recognized);
        self::assertNull($resultat->debtor);

        // Témoin positif : le même appel avec le bon établissement agit.
        $source->marquerTransmises($etab, $remise, [$id]);
        self::assertSame(StatutEcheanceSepa::Transmise, $echeance->getStatut());
    }

    public function testUneReferenceQuiNEstPasUnUuidOuInconnueNEstPasReconnue(): void
    {
        [$em, , $echeance, $etab] = $this->montage();
        $source = new SportEcheanceSepaSource($em);

        self::assertFalse($source->marquerRejetee($etab, 'paiement-refuse-1')->recognized);
        self::assertFalse($source->marquerRejetee($etab, '00000000-0000-4000-8000-000000000000')->recognized);
        self::assertSame(StatutEcheanceSepa::AVenir, $echeance->getStatut());
    }

    public function testLeCompositeAgregeDansLesDeuxOrdresEtSupporteLesReferencesNonUuid(): void
    {
        [$em, $remise, $echeance, $etab] = $this->montage();
        $id = (string) $echeance->getId();
        $muette = new class implements EcheanceSepaSource {
            public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array
            {
                return [];
            }

            public function marquerTransmises(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
            }

            public function marquerCollectees(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
            }

            public function marquerRejetee(Etablissement $etablissement, string $referenceOrigine): RejectionResult
            {
                return RejectionResult::notMine();
            }

            public function currentState(Etablissement $etablissement, \DateTimeImmutable $collectionDate, array $referencesOrigine): array
            {
                return [];
            }
        };
        $sport = new SportEcheanceSepaSource($em);

        foreach ([[$muette, $sport], [$sport, $muette]] as $sources) {
            $echeance->setStatut(StatutEcheanceSepa::AVenir);
            $composite = new CompositeEcheanceSepaSource($sources);
            $resultat = $composite->marquerRejetee($etab, $id);
            self::assertSame('sport.abonnement_fitness', $resultat->debtor?->type);
            self::assertFalse($composite->marquerRejetee($etab, 'inconnue')->recognized);
        }

        // Une référence Sport (UUID) et une référence CardFallback (non UUID) : aucune exception, la Sport est traitée.
        $echeance->setStatut(StatutEcheanceSepa::Transmise);
        (new CompositeEcheanceSepaSource([$sport, new \App\Sepa\Source\CardFallbackDebtSource($em)]))
            ->marquerCollectees($etab, $remise, [$id, 'paiement-refuse-1']);
        self::assertSame(StatutEcheanceSepa::Prelevee, $echeance->getStatut());
    }

    /** @return array{0: EntityManagerInterface, 1: RemiseSepa, 2: EcheanceSepa, 3: Etablissement} */
    private function montage(): array
    {
        $em = $this->em();
        $remise = $em->getRepository(RemiseSepa::class)->findOneBy([]);
        $echeance = $em->getRepository(EcheanceSepa::class)->findOneBy(['statut' => StatutEcheanceSepa::AVenir]);
        self::assertNotNull($remise);
        self::assertNotNull($echeance);
        $etab = $echeance->getAbonnement()?->getEtablissement();
        self::assertNotNull($etab);

        return [$em, $remise, $echeance, $etab];
    }

    private function autreEtablissement(EntityManagerInterface $em, Etablissement $etab): Etablissement
    {
        foreach ($em->getRepository(Etablissement::class)->findAll() as $autre) {
            if (!$autre->getId()->equals($etab->getId())) {
                return $autre;
            }
        }
        self::fail('Il faut un second établissement.');
    }

    private function autreEcheance(EntityManagerInterface $em, EcheanceSepa $exclue): EcheanceSepa
    {
        foreach ($em->getRepository(EcheanceSepa::class)->findBy(['statut' => StatutEcheanceSepa::AVenir]) as $e) {
            if (!$e->getId()->equals($exclue->getId()) && $e->getAbonnement()?->getEtablissement()?->getId()->equals($exclue->getAbonnement()?->getEtablissement()?->getId())) {
                return $e;
            }
        }
        // Repli : une échéance de cet établissement remise « à venir ».
        $exclue->setStatut(StatutEcheanceSepa::AVenir);

        return $exclue;
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
