<?php

declare(strict_types=1);

namespace App\Tests\Reservation\Api;

use App\Platform\Notification\NotificationOutcome;
use App\Reservation\Entity\FacturationNoShow;
use App\Reservation\Enum\ModeFacturationNoShow;
use App\Reservation\Enum\StatutFacturationNoShow;
use App\Reservation\Sepa\ReservationEcheanceSepaSource;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\PreNotificationReason;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Exception\StaleBatchException;
use App\Sepa\Service\DeclareBatchDepositHandler;
use App\Sepa\Service\GenerationRemiseHandler;
use App\Sepa\Service\ApproveBatchHandler;
use App\Tests\Reservation\ReservationApiTestCase;
use App\Tests\Reservation\Support\NoShowBillingScenarios;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Étape 6, revérification avant envoi (plan §8), verticale Réservation : un no-show annulé (exonéré) ou
 * modifié (montant) entre la préparation et l'envoi fait refuser « Valider » puis « J'ai déposé » en 409,
 * avec la ligne nommée ; sans changement, les deux gestes passent (témoin positif).
 */
final class NoShowRevalidationTest extends ReservationApiTestCase
{
    use NoShowBillingScenarios;

    public function testSansChangementLeNoShowSeValidePuisSeDepose(): void
    {
        [$remise] = $this->preparer();

        $remise = static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);
        self::assertSame(StatutRemiseSepa::Validee, $remise->getStatut());
        $remise = static::getContainer()->get(DeclareBatchDepositHandler::class)->declareDeposit($remise);
        self::assertSame(StatutRemiseSepa::Transmise, $remise->getStatut());
        foreach ($remise->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Transmise, $ligne->getStatut());
        }
    }

    public function testUnNoShowExonereEntreLaPreparationEtLEnvoiEstRefuse(): void
    {
        [$remise, $idFacturation] = $this->preparer();
        $this->changer($idFacturation, static fn (FacturationNoShow $f) => $f->setStatut(StatutFacturationNoShow::Exoneree));

        $this->assertRefus(fn () => static::getContainer()->get(ApproveBatchHandler::class)->approve($remise), $remise, StatutRemiseSepa::Generee);
    }

    public function testUnNoShowExonereApresValidationEstRefuseAuDepot(): void
    {
        [$remise, $idFacturation] = $this->preparer();
        static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);
        $this->changer($idFacturation, static fn (FacturationNoShow $f) => $f->setStatut(StatutFacturationNoShow::Exoneree));

        $this->assertRefus(fn () => static::getContainer()->get(DeclareBatchDepositHandler::class)->declareDeposit($remise), $remise, StatutRemiseSepa::Validee);
    }

    public function testUnNoShowDontLeMontantChangeEstRefuse(): void
    {
        [$remise, $idFacturation] = $this->preparer();
        static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);
        $this->changer($idFacturation, static fn (FacturationNoShow $f) => $f->setMontant('7.00'));

        $e = $this->assertRefus(fn () => static::getContainer()->get(DeclareBatchDepositHandler::class)->declareDeposit($remise), $remise, StatutRemiseSepa::Validee);
        self::assertStringContainsString('montant modifié', $e->lines[0]['motif']);
    }

    // ------------------------------------------------------------------ montage

    /** @return array{0: RemiseSepa, 1: string} la remise préparée (source Réservation) et l'identifiant du no-show */
    private function preparer(): array
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $idFacturation = $this->creerFacturationNoShow($client, $entete, ModeFacturationNoShow::PrelevementDiffere);
        $client->request('POST', '/api/reservation/facturations-no-show/' . $idFacturation . '/emettre-vente', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();

        $em = $this->em();
        $facturation = $em->getRepository(FacturationNoShow::class)->find($idFacturation);
        $etab = $facturation->getReservation()->getEtablissement();
        $source = static::getContainer()->get(ReservationEcheanceSepaSource::class);
        $date = new \DateTimeImmutable('today');
        $due = $source->echeancesDues($etab, $date)[0] ?? null;
        self::assertNotNull($due, 'témoin : le no-show est dû');
        $em->persist((new DebitPreNotification())
            ->setMandate($em->getRepository(MandatSepa::class)->find($due->mandatId))
            ->setOriginReference($idFacturation)
            ->setAmountCents($due->montantCentimes)
            ->setAnnouncedDueDate($date)
            ->setSentAt($date->modify('-20 days'))
            ->setReason(PreNotificationReason::Schedule)
            ->setOutcome(NotificationOutcome::Envoyee));
        $em->flush();

        $remise = static::getContainer()->get(GenerationRemiseHandler::class)->generer($etab, $date, $source);
        self::assertSame(1, $remise->getNbTxs());

        return [$remise, $idFacturation];
    }

    private function changer(string $idFacturation, \Closure $changement): void
    {
        $em = $this->em();
        $changement($em->getRepository(FacturationNoShow::class)->find($idFacturation));
        $em->flush();
    }

    private function assertRefus(\Closure $geste, RemiseSepa $remise, StatutRemiseSepa $statutAttendu): StaleBatchException
    {
        try {
            $geste();
            self::fail('Le no-show a changé : le geste devait être refusé en 409.');
        } catch (StaleBatchException $e) {
            self::assertSame(409, $e->getStatusCode());
            self::assertCount(1, $e->lines);
            self::assertSame((string) $remise->getLignes()->first()->getId(), $e->lines[0]['ligne']);
        }
        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($remise->getId());
        self::assertSame($statutAttendu, $relue->getStatut(), 'rien n\'est modifié');
        foreach ($relue->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Preparee, $ligne->getStatut());
        }

        return $e;
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
