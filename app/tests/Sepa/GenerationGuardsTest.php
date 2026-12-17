<?php

declare(strict_types=1);

namespace App\Tests\Sepa;

use App\Organisation\Entity\Etablissement;
use App\Platform\Notification\NotificationOutcome;
use App\Sepa\Dto\EcheanceSepaDue;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\ConfigCreancierSepa;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\PreNotificationReason;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutMandatSepa;
use App\Sepa\Port\EcheanceSepaSource;
use App\Sepa\Service\GenerationRemiseHandler;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Étape 5 (revue adversariale) : verrou par établissement, aucune trace d'une génération refusée,
 * `sequenceCourante` intacte, clé de la garde P2 = (mandat, référence) bornée à l'établissement.
 */
final class GenerationGuardsTest extends SepaApiTestCase
{
    /**
     * B2 : un second appel pendant qu'une autre connexion tient le verrou de l'établissement ATTEND
     * (ici : délai d'attente dépassé), puis passe une fois le verrou rendu. Preuve que `generer()` prend
     * `SELECT … FOR UPDATE` sur la configuration créancier. Limite : deux connexions dans un même
     * processus, pas deux requêtes HTTP ; l'ordre « le second voit les lignes du premier » est garanti
     * par le commit avant libération du verrou, il n'est pas rejoué ici.
     */
    public function testGenererAttendLeVerrouDeLEtablissement(): void
    {
        [$em, $handler, $mandat, $etab] = $this->montage();
        $this->preavis($em, $mandat, 'ref-verrou', 1000);
        $source = $this->source([['ref-verrou', $mandat, 1000]]);

        $meta = $em->getClassMetadata(ConfigCreancierSepa::class);
        $config = $em->getRepository(ConfigCreancierSepa::class)->findOneBy(['etablissement' => $etab]);
        self::assertNotNull($config);

        $autre = DriverManager::getConnection($em->getConnection()->getParams());
        $autre->beginTransaction();
        try {
            $autre->executeQuery('SELECT id FROM ' . $meta->getTableName() . ' WHERE id = ? FOR UPDATE', [$config->getId()->toBinary()]);
            $em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

            try {
                $handler->generer($etab, new \DateTimeImmutable('today'), $source);
                self::fail('Le verrou de l\'établissement n\'est pas pris : la génération n\'a pas attendu.');
            } catch (LockWaitTimeoutException) {
                self::addToAssertionCount(1);
            }
        } finally {
            $autre->rollBack();
            $autre->close();
        }

        self::assertSame(0, $em->getRepository(RemiseSepa::class)->count(['statut' => 'brouillon']), 'aucun brouillon laissé par l\'attente échouée');
        $em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 50');
        self::assertSame(1, $handler->generer($etab, new \DateTimeImmutable('today'), $source)->getNbTxs(), 'verrou rendu : la génération passe');
    }

    /** M3 + M2 : une génération refusée ne laisse ni brouillon, ni ligne flushable, ni `sequenceCourante`. */
    public function testUneGenerationRefuseeNeLaisseRienEtNePoseJamaisLaSequence(): void
    {
        [$em, $handler, $mandat, $etab] = $this->montage();
        $this->preavis($em, $mandat, 'ref-refus', 1000);
        $sequenceAvant = $mandat->getSequenceCourante();
        $remisesAvant = $em->getRepository(RemiseSepa::class)->count([]);

        $mandat->setStatut(StatutMandatSepa::Revoque);
        $em->flush();
        try {
            $handler->generer($etab, new \DateTimeImmutable('today'), $this->source([['ref-refus', $mandat, 1000]]));
            self::fail('Un mandat révoqué ne doit rien produire.');
        } catch (UnprocessableEntityHttpException) {
            self::addToAssertionCount(1);
        }
        $em->flush(); // rien ne doit sortir d'un flush ultérieur
        self::assertSame($remisesAvant, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM sepa_remise'), 'aucune remise (brouillon compris) en base');
        self::assertSame(0, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM sepa_ligne_remise WHERE reference_origine = 'ref-refus'"));

        // Succès : la séquence du mandat n'est pas touchée à la préparation.
        $mandat->setStatut(StatutMandatSepa::Actif);
        $em->flush();
        $remise = $handler->generer($etab, new \DateTimeImmutable('today'), $this->source([['ref-refus', $mandat, 1000]]));
        self::assertSame(1, $remise->getNbTxs());
        self::assertSame($sequenceAvant, $mandat->getSequenceCourante(), 'sequenceCourante posée au dépôt (étape 6), pas à la préparation');
    }

    /** M1 : la clé de P2 est (mandat, référence) : un autre mandat de l'établissement avec la même référence n'est pas écarté. */
    public function testLaMemeReferenceSurUnAutreMandatNEstPasEcartee(): void
    {
        [$em, $handler, $mandatA, $etab] = $this->montage();
        $mandatB = $this->secondMandat($em, $mandatA);
        $this->preavis($em, $mandatA, 'ref-commune', 1000);
        $this->preavis($em, $mandatB, 'ref-commune', 2000);

        $premiere = $handler->generer($etab, new \DateTimeImmutable('today'), $this->source([['ref-commune', $mandatA, 1000]]));
        self::assertSame(1, $premiere->getNbTxs());

        $deuxieme = $handler->generer($etab, new \DateTimeImmutable('today'), $this->source([['ref-commune', $mandatA, 1000], ['ref-commune', $mandatB, 2000]]));
        self::assertSame(1, $deuxieme->getNbTxs(), 'A déjà porté, B repart');
        self::assertSame(2000, $deuxieme->getCtrlSumCentimes());
    }

    /** M1 : une ligne ouverte d'un autre établissement, même mandat-référence, ne bloque pas. */
    public function testUneLigneOuverteDUnAutreEtablissementNeBloquePas(): void
    {
        [$em, $handler, $mandatA, $etab] = $this->montage();
        $this->preavis($em, $mandatA, 'ref-isolee', 1000);

        // Une ligne ouverte portant la même référence, rattachée à une remise d'un AUTRE établissement.
        $autreEtab = $em->getRepository(Etablissement::class)->findOneBy(['nom' => \App\DataFixtures\SocleFixtures::ETAB_B_NOM]);
        self::assertNotNull($autreEtab);
        $remiseB = (new RemiseSepa())->setEtablissement($autreEtab)->setDateCreation(new \DateTimeImmutable())
            ->setDateCollecte(new \DateTimeImmutable('today'))->setStatut(\App\Sepa\Enum\StatutRemiseSepa::Generee);
        $ligneB = (new \App\Sepa\Entity\LigneRemiseSepa())->setMandat($mandatA)->setStatut(SepaLineStatus::Preparee)
            ->setSeqTp(\App\Sepa\Enum\SeqTpSepa::Frst)->setMontantCentimes(1000)->setEndToEndId('E2E-ISOLEE')
            ->setLibelle('autre')->setReferenceOrigine('ref-isolee');
        $remiseB->addLigne($ligneB);
        $em->persist($remiseB);
        $em->flush();

        $remise = $handler->generer($etab, new \DateTimeImmutable('today'), $this->source([['ref-isolee', $mandatA, 1000]]));
        self::assertSame(1, $remise->getNbTxs(), 'la ligne ouverte de B ne bloque pas A');
    }

    // ------------------------------------------------------------------ montage

    /** @return array{0: EntityManagerInterface, 1: GenerationRemiseHandler, 2: MandatSepa, 3: Etablissement} */
    private function montage(): array
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $handler = static::getContainer()->get(GenerationRemiseHandler::class);
        $mandat = $em->getRepository(MandatSepa::class)->findOneBy(['rum' => 'RUM-DEMO-REGIE-0001']);
        self::assertInstanceOf(MandatSepa::class, $mandat);
        $etab = $mandat->getEtablissement();
        self::assertInstanceOf(Etablissement::class, $etab);

        // Les remises des fixtures ne portent pas les références de ces tests : rien à libérer.
        return [$em, $handler, $mandat, $etab];
    }

    private function secondMandat(EntityManagerInterface $em, MandatSepa $modele): MandatSepa
    {
        $m = new MandatSepa();
        $m->setRum('RUM-GUARDS-0002')
            ->setIbanToken($modele->getIbanToken() . '-2')
            ->setIban4Derniers($modele->getIban4Derniers())
            ->setIbanChiffre($modele->getIbanChiffre())
            ->setBicDebiteur($modele->getBicDebiteur())
            ->setDebiteurNom('Second mandat')
            ->setDateSignature(new \DateTimeImmutable('-1 month'))
            ->setStatut(StatutMandatSepa::Actif)
            ->setClient($modele->getClient())
            ->setEtablissement($modele->getEtablissement());
        $em->persist($m);
        $em->flush();

        return $m;
    }

    private function preavis(EntityManagerInterface $em, MandatSepa $mandat, string $reference, int $centimes): void
    {
        $date = new \DateTimeImmutable('today');
        $em->persist((new DebitPreNotification())
            ->setMandate($mandat)
            ->setOriginReference($reference)
            ->setAmountCents($centimes)
            ->setAnnouncedDueDate($date)
            ->setSentAt($date->modify('-20 days'))
            ->setReason(PreNotificationReason::Schedule)
            ->setOutcome(NotificationOutcome::Envoyee));
        $em->flush();
    }

    /** @param list<array{0: string, 1: MandatSepa, 2: int}> $dues */
    private function source(array $dues): EcheanceSepaSource
    {
        return new class($dues) implements EcheanceSepaSource {
            /** @param list<array{0: string, 1: MandatSepa, 2: int}> $dues */
            public function __construct(private readonly array $dues)
            {
            }

            public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array
            {
                return array_map(static fn (array $d): EcheanceSepaDue => new EcheanceSepaDue(
                    referenceOrigine: $d[0],
                    mandatId: $d[1]->getId(),
                    montantCentimes: $d[2],
                    libelle: 'Test ' . $d[0],
                    dateEcheance: $dateExecution,
                ), $this->dues);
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
    }
}
