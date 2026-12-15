<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use App\Platform\Notification\NotificationOutcome;
use App\Sepa\Dto\DueState;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\PreNotificationReason;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Port\EcheanceSepaSource;
use App\Sepa\Service\ApproveBatchHandler;
use App\Sepa\Service\BatchActionRunner;
use App\Sepa\Service\BatchRevalidator;
use App\Sepa\Service\CompositeEcheanceSepaSource;
use App\Sepa\Service\ConnectorResolver;
use App\Sepa\Service\DeclareBatchDepositHandler;
use App\Tests\Sepa\BatchScenarioTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Uid\Uuid;

/**
 * Gestes concurrents sur une remise (revue de l'étape 6, B1) : MariaDB tourne en REPEATABLE READ, donc un geste qui
 * attend le verrou de l'établissement doit relire l'état APRÈS l'attente, pas celui d'avant le commit concurrent.
 *
 * Vraie concurrence : la connexion « A » (seconde connexion DBAL) tient le verrou et change l'état ; le geste « B » tourne
 * dans un PROCESSUS ENFANT (`Support/run-batch-action.php`, sa propre connexion), bloqué sur le verrou ; A valide son
 * changement ; B doit alors voir le nouvel état. Rouge si le verrou est pris APRÈS une lecture ordinaire (instantané périmé).
 */
final class BatchConcurrencyTest extends BatchScenarioTestCase
{
    public function testAnnulerApresUnDepotConcurrentEstRefuseEtNeTouchePasLesLignes(): void
    {
        $remise = $this->remisePreparee();
        $id = $remise->getId();
        static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);

        $resultat = $this->gesteConcurrent(['cancel', (string) $id], function (Connection $a) use ($id): void {
            $a->executeStatement("UPDATE sepa_remise SET statut = 'transmise' WHERE id = ?", [$id->toBinary()]);
            $a->executeStatement("UPDATE sepa_ligne_remise SET statut = 'transmise' WHERE remise_id = ?", [$id->toBinary()]);
        }, $remise);

        self::assertFalse($resultat['ok'], 'annuler après un dépôt déjà validé : refusé');
        self::assertSame(409, $resultat['code']);
        $db = $this->em()->getConnection();
        self::assertSame('transmise', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$id->toBinary()]));
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM sepa_ligne_remise WHERE remise_id = ? AND statut <> 'transmise'", [$id->toBinary()]), 'aucune ligne annulée sur une remise partie');
    }

    public function testValiderApresUneAnnulationConcurrenteEstRefuse(): void
    {
        $remise = $this->remisePreparee();
        $id = $remise->getId();

        $resultat = $this->gesteConcurrent(['approve', (string) $id], function (Connection $a) use ($id): void {
            $a->executeStatement("UPDATE sepa_remise SET statut = 'annulee' WHERE id = ?", [$id->toBinary()]);
            $a->executeStatement("UPDATE sepa_ligne_remise SET statut = 'annulee' WHERE remise_id = ?", [$id->toBinary()]);
        }, $remise);

        self::assertFalse($resultat['ok']);
        self::assertSame(409, $resultat['code']);
        self::assertSame('annulee', $this->em()->getConnection()->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$id->toBinary()]), 'pas de remise validée à lignes annulées');
    }

    public function testUneSecondeGenerationVoitLesLignesDeLaPremiere(): void
    {
        $em = $this->em();
        $etab = $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $mandat = $em->getRepository(MandatSepa::class)->findOneBy(['etablissement' => $etab]);
        $date = new \DateTimeImmutable('today');
        $reference = 'ref-concurrence-1';
        $em->persist((new DebitPreNotification())->setMandate($mandat)->setOriginReference($reference)->setAmountCents(1234)
            ->setAnnouncedDueDate($date)->setSentAt($date->modify('-20 days'))->setReason(PreNotificationReason::Schedule)->setOutcome(NotificationOutcome::Envoyee));
        $em->flush();
        $existante = $em->getRepository(RemiseSepa::class)->findOneBy(['etablissement' => $etab]);
        self::assertNotNull($existante);

        $resultat = $this->gesteConcurrent(
            ['generate', (string) $etab->getId(), $reference, (string) $mandat->getId(), '1234'],
            function (Connection $a) use ($existante, $mandat, $reference): void {
                // « La première génération » : sa ligne est validée avant que le verrou ne soit rendu.
                $a->executeStatement(
                    "INSERT INTO sepa_ligne_remise (id, remise_id, mandat_id, seq_tp, montant_centimes, end_to_end_id, libelle, reference_origine, statut) VALUES (?, ?, ?, 'FRST', 1234, 'E2E-CONCURRENCE', 'Concurrence', ?, 'preparee')",
                    [Uuid::v4()->toBinary(), $existante->getId()->toBinary(), $mandat->getId()->toBinary(), $reference],
                );
            },
            null,
        );

        self::assertFalse($resultat['ok'], 'la seconde génération ne reprend pas l\'échéance déjà portée : ' . json_encode($resultat));
        self::assertSame(422, $resultat['code']);
        self::assertStringContainsString('Aucune échéance due', $resultat['message']);
    }

    /**
     * C2 : un échec après des mutations en mémoire ne laisse rien à flusher. `marquerTransmises` lève après que le
     * handler a passé lignes et mandats en mémoire : le flush suivant n'écrit rien.
     */
    public function testUnEchecDuDepotNeLaisseAucuneMutationFlushable(): void
    {
        $remise = $this->remisePreparee();
        $id = $remise->getId();
        static::getContainer()->get(ApproveBatchHandler::class)->approve($remise);

        $reel = static::getContainer()->get(CompositeEcheanceSepaSource::class);
        $source = new class($reel) implements EcheanceSepaSource {
            public function __construct(private readonly CompositeEcheanceSepaSource $reel)
            {
            }

            public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array
            {
                return [];
            }

            public function marquerTransmises(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
                throw new \RuntimeException('panne simulée');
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
                return $this->reel->currentState($etablissement, $collectionDate, $referencesOrigine);
            }
        };
        $handler = new DeclareBatchDepositHandler(
            static::getContainer()->get(BatchActionRunner::class),
            new BatchRevalidator(new CompositeEcheanceSepaSource([$source])),
            new CompositeEcheanceSepaSource([$source]),
            static::getContainer()->get(ConnectorResolver::class),
        );

        try {
            $handler->declareDeposit($remise);
            self::fail('La panne simulée devait remonter.');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }
        $this->em()->flush(); // ce qu'un appelant négligent ferait ensuite

        $db = $this->em()->getConnection();
        self::assertSame('validee', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$id->toBinary()]));
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM sepa_ligne_remise WHERE remise_id = ? AND statut <> 'preparee'", [$id->toBinary()]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM sepa_mandat WHERE sequence_courante IS NOT NULL'), 'aucune sequenceCourante écrite');
    }

    /**
     * @param list<string>                     $arguments arguments de `run-batch-action.php`
     * @param \Closure(Connection): void       $changement ce que la connexion A fait avant de rendre le verrou
     *
     * @return array{ok: bool, code?: int|null, message?: string, statut?: string}
     */
    private function gesteConcurrent(array $arguments, \Closure $changement, ?RemiseSepa $remise): array
    {
        $em = $this->em();
        $etab = $remise?->getEtablissement() ?? $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $autre = DriverManager::getConnection($em->getConnection()->getParams());
        $autre->beginTransaction();
        $enfant = null;
        try {
            $autre->fetchOne('SELECT id FROM sepa_config_creancier WHERE etablissement_id = ? FOR UPDATE', [$etab->getId()->toBinary()]);

            $enfant = proc_open(
                [\PHP_BINARY, \dirname(__DIR__) . '/Support/run-batch-action.php', ...$arguments],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                \dirname(__DIR__, 3),
                array_merge(array_filter($_SERVER, 'is_string'), array_filter($_ENV, 'is_string'), getenv(), ['APP_ENV' => 'test']),
            );
            self::assertIsResource($enfant);

            // Laisse à l'enfant le temps de démarrer et de se bloquer sur le verrou : il doit toujours tourner.
            sleep(8);
            if (!proc_get_status($enfant)['running']) {
                self::fail('le geste concurrent devait attendre le verrou : ' . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
            }

            $changement($autre);
            $autre->commit();

            stream_set_blocking($pipes[1], true);
            $sortie = (string) stream_get_contents($pipes[1]);
            $erreurs = (string) stream_get_contents($pipes[2]);
            $sortie .= ' exit=' . proc_close($enfant);
            $enfant = null;
        } finally {
            if ($autre->isTransactionActive()) {
                $autre->rollBack();
            }
            $autre->close();
            if (\is_resource($enfant)) {
                proc_terminate($enfant);
            }
        }

        $lignes = array_values(array_filter(explode("\n", trim($sortie)), static fn (string $l): bool => str_starts_with($l, '{')));
        self::assertNotSame([], $lignes, 'le processus enfant doit répondre : ' . $sortie . $erreurs);
        /** @var array{ok: bool, code?: int|null, message?: string, statut?: string} $resultat */
        $resultat = json_decode((string) end($lignes), true, flags: \JSON_THROW_ON_ERROR);

        return $resultat;
    }
}
