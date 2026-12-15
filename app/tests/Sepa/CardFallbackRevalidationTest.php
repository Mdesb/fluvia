<?php

declare(strict_types=1);

namespace App\Tests\Sepa;

use App\Platform\Notification\ClientNotification;
use App\Platform\Notification\ClientNotifierInterface;
use App\Platform\Notification\NotificationOutcome;
use App\Sepa\Entity\CardFallbackDebt;
use App\Sepa\Entity\ConfigCreancierSepa;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutMandatSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Exception\StaleBatchException;
use App\Sepa\Service\CardDebitFallback;
use App\Sepa\Service\DebitPreNotifier;
use App\Sepa\Service\DeclareBatchDepositHandler;
use App\Sepa\Service\GenerationRemiseHandler;
use App\Sepa\Service\ApproveBatchHandler;
use App\Sepa\Source\CardFallbackDebtSource;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Étape 6, revérification avant envoi (plan §8), repli carte : une dette réglée ou modifiée entre la préparation
 * et l'envoi fait refuser « Valider » puis « J'ai déposé » en 409, avec la ligne nommée ; sans changement,
 * les deux gestes passent (témoin positif).
 */
final class CardFallbackRevalidationTest extends SepaApiTestCase
{
    public function testSansChangementLaDetteSeValidePuisSeDepose(): void
    {
        [$remise] = $this->preparer();

        $remise = static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);
        self::assertSame(StatutRemiseSepa::Validee, $remise->getStatut());
        $remise = static::getContainer()->get(DeclareBatchDepositHandler::class)->declareDeposit($remise);
        self::assertSame(StatutRemiseSepa::Transmise, $remise->getStatut());
        self::assertNull($this->dette()->getCollectedAt(), 'le dépôt n\'encaisse rien : la dette reste ouverte');
    }

    public function testUneDetteRegleeAvantLaValidationEstRefusee(): void
    {
        [$remise] = $this->preparer();
        $this->dette()->setCollectedAt(new \DateTimeImmutable());
        $this->em()->flush();

        $e = $this->assertRefus(fn () => static::getContainer()->get(ApproveBatchHandler::class)->approve($remise), $remise, StatutRemiseSepa::Generee);
        self::assertStringContainsString('déjà réglée', $e->lines[0]['motif']);
    }

    public function testUneDetteRegleeApresValidationEstRefuseeAuDepot(): void
    {
        [$remise] = $this->preparer();
        static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);
        $this->dette()->setCollectedAt(new \DateTimeImmutable());
        $this->em()->flush();

        $this->assertRefus(fn () => static::getContainer()->get(DeclareBatchDepositHandler::class)->declareDeposit($remise), $remise, StatutRemiseSepa::Validee);
    }

    public function testUneDetteDontLeMontantChangeEstRefusee(): void
    {
        [$remise] = $this->preparer();
        $this->dette()->setAmountCents(1000);
        $this->em()->flush();

        $e = $this->assertRefus(fn () => static::getContainer()->get(ApproveBatchHandler::class)->approve($remise), $remise, StatutRemiseSepa::Generee);
        self::assertStringContainsString('montant modifié', $e->lines[0]['motif']);
    }

    // ------------------------------------------------------------------ montage

    /** @return array{0: RemiseSepa} */
    private function preparer(): array
    {
        $em = $this->em();
        $config = $em->getRepository(ConfigCreancierSepa::class)->findOneBy([]);
        self::assertNotNull($config);
        $config->setPreNotificationDelayDays(14);
        $mandat = $em->getRepository(MandatSepa::class)->findOneBy(['etablissement' => $config->getEtablissement()]);
        self::assertNotNull($mandat);
        $mandat->setStatut(StatutMandatSepa::Actif);
        $em->flush();

        $bascule = new CardDebitFallback($em, new DebitPreNotifier($em, new class implements ClientNotifierInterface {
            public function notify(ClientNotification $notification): NotificationOutcome
            {
                return NotificationOutcome::Envoyee;
            }
        }));
        $dette = $bascule->basculer($mandat, 'paiement-refuse-reval', 4990, null, new \DateTimeImmutable('2026-09-01 10:00:00'));

        $remise = static::getContainer()->get(GenerationRemiseHandler::class)->generer($mandat->getEtablissement(), $dette->getDueDate(), new CardFallbackDebtSource($em));
        self::assertSame(1, $remise->getNbTxs());

        return [$remise];
    }

    private function dette(): CardFallbackDebt
    {
        $dette = $this->em()->getRepository(CardFallbackDebt::class)->findOneBy(['originReference' => 'paiement-refuse-reval']);
        self::assertNotNull($dette);

        return $dette;
    }

    private function assertRefus(\Closure $geste, RemiseSepa $remise, StatutRemiseSepa $statutAttendu): StaleBatchException
    {
        try {
            $geste();
            self::fail('La dette a changé : le geste devait être refusé en 409.');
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
