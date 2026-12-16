<?php

declare(strict_types=1);

namespace App\Tests\Compta\Unit;

use App\Compta\DataFixtures\ComptaFixtures;
use App\Compta\Entity\CompteComptable;
use App\Compta\Entity\EcritureComptable;
use App\Compta\Entity\Journal;
use App\Compta\Entity\MoyenPaiement;
use App\Compta\Entity\PaymentMethodTreasuryAccount;
use App\Compta\Entity\PeriodeComptable;
use App\Compta\Entity\ProfilExploitant;
use App\Compta\Entity\TauxTva;
use App\Compta\Enum\ReferentielComptable;
use App\Compta\Enum\SensCompte;
use App\Compta\Enum\StatutPeriode;
use App\Compta\Enum\TypeExploitant;
use App\Compta\Nf525\ScellementEcritureHandler;
use App\Compta\Service\LedgerEntryReverser;
use App\Compta\Service\PaymentLedgerPoster;
use App\DataFixtures\SocleFixtures;
use App\Offre\DataFixtures\OffreFixtures;
use App\Organisation\Entity\Etablissement;
use App\Tests\SchemaDuHarnais;
use App\Compta\Entity\LettrageEcriture;
use App\Securite\Entity\Utilisateur;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Étape 8 du plan SEPA (U-3) : extourne de l'écriture d'encaissement 512/411.
 */
final class LedgerEntryReverserTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private LedgerEntryReverser $reverser;
    private PaymentLedgerPoster $poster;
    private ScellementEcritureHandler $seal;
    private ProfilExploitant $profil;
    private CompteComptable $compteClient;
    private CompteComptable $compteBanque;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine')->getManager();
        $this->em = $em;
        SchemaDuHarnais::reinitialiser($em);
        foreach ([SocleFixtures::class, OffreFixtures::class, ComptaFixtures::class] as $classe) {
            $container->get($classe)->load($em);
        }
        $this->reverser = $container->get(LedgerEntryReverser::class);
        $this->poster = $container->get(PaymentLedgerPoster::class);
        $this->seal = $container->get(ScellementEcritureHandler::class);

        $this->profil = $em->getRepository(ProfilExploitant::class)->findOneBy(['siren' => ComptaFixtures::PROFIL_SIREN]);
        $this->compteClient = $em->getRepository(CompteComptable::class)->findOneBy(['profilExploitant' => $this->profil->getId(), 'numero' => '411000']);
        $this->compteBanque = $em->getRepository(CompteComptable::class)->findOneBy(['profilExploitant' => $this->profil->getId(), 'numero' => '512000']);
        $this->periode($this->profil, '2026-08-01', '2026-08-31');
        $this->mapMethod($this->profil, $this->compteBanque);
    }

    public function testUneEcritureEncaissementExtourneeEstEquilibreeScelleeEtLiee(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 36000);
        $this->em->flush();

        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet SEPA AM04', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();

        self::assertSame('EXT', $reversal->getJournal()?->getCode());
        self::assertTrue($reversal->estEquilibree());
        self::assertTrue($reversal->estScellee());
        self::assertSame($origin->getId()->toRfc4122(), $reversal->getPieceExtourneDe()?->getId()->toRfc4122());
        self::assertSame('2026-08-20', $reversal->getDateEcriture()->format('Y-m-d'));
        self::assertSame($origin->getPeriode()?->getId()->toRfc4122(), $reversal->getPeriode()?->getId()->toRfc4122());

        // Inversion stricte : la trésorerie sort, la créance renaît.
        foreach ($reversal->getLignes() as $line) {
            $numero = $line->getCompte()?->getNumero();
            if ($numero === '512000') {
                self::assertSame([0, 36000], [$line->getDebitCentimes(), $line->getCreditCentimes()]);
            } else {
                self::assertSame('411000', $numero);
                self::assertSame([36000, 0], [$line->getDebitCentimes(), $line->getCreditCentimes()]);
            }
            self::assertSame('Rejet SEPA AM04', $line->getLibelle());
        }
        self::assertSame(2, $reversal->getLignes()->count());
        // L'origine n'a pas bougé (jamais de suppression ni de modification).
        self::assertSame(36000, $origin->totalDebitCentimes());
    }

    /**
     * Une extourne portant `venteOrigine` serait lue par `ProjectionVenteDoctrineAdapter` comme « vente
     * déjà extournée » : l'avoir réel de la vente ne serait jamais comptabilisé. Annuler un règlement
     * n'annule pas la vente : l'extourne ne porte donc jamais `venteOrigine`.
     */
    public function testLExtourneNePortePasLaVenteDOrigine(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 36000);
        $origin->setVenteOrigine(Uuid::v7()); // encaissement de caisse lié à une vente (avant le premier flush)
        $this->em->flush();

        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet SEPA AM04', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();

        self::assertNull($reversal->getVenteOrigine());
        self::assertTrue($reversal->estScellee());
    }

    public function testLaChaineNf525RestePossibleADeverifier(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $first = $this->reverser->reverse($this->profil, $origin, 'Rejet 1', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();
        $second = $this->encaisser($this->profil, $this->compteClient, 2500);
        $this->em->flush();
        $secondReversal = $this->reverser->reverse($this->profil, $second, 'Rejet 2', new \DateTimeImmutable('2026-08-21'));
        $this->em->flush();
        $this->em->clear();

        foreach ([['ENC', [1, 2]], ['EXT', [1, 2]]] as [$code, $sequences]) {
            $journal = $this->em->getRepository(Journal::class)->findOneBy(['profilExploitant' => $this->profil->getId(), 'code' => $code]);
            $entries = $this->em->getRepository(EcritureComptable::class)->createQueryBuilder('e')
                ->andWhere('IDENTITY(e.journal) = :j')->andWhere('e.numeroSequence > 0')
                ->setParameter('j', $journal->getId(), 'uuid')->orderBy('e.numeroSequence', 'ASC')
                ->getQuery()->getResult();
            $report = $this->seal->verifieChaine($entries);
            self::assertSame(2, $report['nbOperations'], $code);
            self::assertTrue($report['intacte'], $code . ' : ' . json_encode($report['anomalies']));
            self::assertSame($sequences, array_map(static fn (EcritureComptable $e): int => $e->getNumeroSequence(), $entries));
        }
        self::assertSame(1, $first->getNumeroSequence());
        self::assertSame(2, $secondReversal->getNumeroSequence());
    }

    public function testPeriodeCloseRefuseEn409(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $periode = $this->periode($this->profil, '2026-09-01', '2026-09-30', StatutPeriode::Cloturee);

        try {
            $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-09-10'));
            self::fail('Une période close doit refuser l\'extourne.');
        } catch (ConflictHttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertSame(0, $this->countReversals($origin), 'Rien d\'écrit.');
        self::assertFalse($periode->estOuverte());
    }

    public function testDoubleExtourneRefuseeMemeSansFlushIntermediaire(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();

        $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-20'));
        // File d'insertion de l'UnitOfWork : pas encore en base.
        try {
            $this->reverser->reverse($this->profil, $origin, 'Rejet bis', new \DateTimeImmutable('2026-08-20'));
            self::fail('Double extourne (avant flush) acceptée.');
        } catch (ConflictHttpException) {
        }
        $this->em->flush();

        // Après flush : lecture en base.
        try {
            $this->reverser->reverse($this->profil, $origin, 'Rejet ter', new \DateTimeImmutable('2026-08-21'));
            self::fail('Double extourne (après flush) acceptée.');
        } catch (ConflictHttpException) {
        }
        self::assertSame(1, $this->countReversals($origin));
    }

    public function testOnNExtournePasUneExtourne(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->reverser->reverse($this->profil, $reversal, 'Re-extourne', new \DateTimeImmutable('2026-08-21'));
    }

    public function testUneEcritureNonScelleeNEstPasExtournee(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $origin->setEmpreinte('');

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-20'));
    }

    /** Le service ne prend pas d'établissement : tout se dérive de l'écriture, donc du profil de l'origine. */
    public function testL_ExtourneRestePourLeProfilEtLesComptesDeLOrigine(): void
    {
        $profilB = $this->secondProfil();
        $clientB = $this->compte($profilB, '411000', 'Clients');
        $bankB = $this->compte($profilB, '512000', 'Banque');
        $this->mapMethod($profilB, $bankB);
        $this->periode($profilB, '2026-08-01', '2026-08-31');
        $originB = $this->encaisser($profilB, $clientB, 7700);
        $originA = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();

        $reversalB = $this->reverser->reverse($profilB, $originB, 'Rejet B', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();

        self::assertSame($profilB->getId()->toRfc4122(), $reversalB->getProfilExploitant()?->getId()->toRfc4122());
        self::assertSame($profilB->getId()->toRfc4122(), $reversalB->getJournal()?->getProfilExploitant()?->getId()->toRfc4122());
        self::assertSame($profilB->getId()->toRfc4122(), $reversalB->getPeriode()?->getProfilExploitant()?->getId()->toRfc4122());
        foreach ($reversalB->getLignes() as $line) {
            self::assertSame($profilB->getId()->toRfc4122(), $line->getCompte()?->getProfilExploitant()?->getId()->toRfc4122());
        }
        self::assertSame(0, $this->countReversals($originA), 'L\'écriture de A n\'a pas été touchée.');
    }

    public function testUneEcritureDUnAutreProfilEstRefuseeSansAucuneInsertion(): void
    {
        $profilB = $this->secondProfil();
        $clientB = $this->compte($profilB, '411000', 'Clients');
        $this->mapMethod($profilB, $this->compte($profilB, '512000', 'Banque'));
        $this->periode($profilB, '2026-08-01', '2026-08-31');
        $originB = $this->encaisser($profilB, $clientB, 7700);
        $this->em->flush();
        $before = $this->countAll();

        try {
            $this->reverser->reverse($this->profil, $originB, 'Rejet', new \DateTimeImmutable('2026-08-20'));
            self::fail('Une écriture d\'un autre profil doit être refusée.');
        } catch (ConflictHttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertSame([], $this->em->getUnitOfWork()->getScheduledEntityInsertions());
        $this->em->flush();
        self::assertSame($before, $this->countAll());
    }

    public function testUneEcritureHorsJournalDEncaissementsEstRefusee(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $vte = $this->em->getRepository(Journal::class)->findOneBy(['profilExploitant' => $this->profil->getId(), 'code' => 'VTE']);
        self::assertInstanceOf(Journal::class, $vte, 'Témoin : le journal des ventes existe.');
        $builder = static::getContainer()->get(\App\Compta\Service\DirectLedgerEntryBuilder::class);
        $rate = $origin->getLignes()->first()->getTauxTva();
        $sale = $builder->construire($this->profil, $vte, $origin->getPeriode(), new \DateTimeImmutable('2026-08-19'), 'Vente', [
            new \App\Compta\Dto\DirectLedgerEntryLine($this->compteClient, 1000, 0, $rate),
            new \App\Compta\Dto\DirectLedgerEntryLine($this->compteBanque, 0, 1000, $rate),
        ]);
        $this->em->flush();

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->reverser->reverse($this->profil, $sale, 'Annulation', new \DateTimeImmutable('2026-08-20'));
    }

    public function testDateAnterieureALOrigineRefusee(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-18'));
    }

    public function testDateFutureRefuseeSansCreerDePeriodeFantome(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $periods = $this->countPeriods();

        try {
            $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('tomorrow'));
            self::fail('Une date future doit être refusée.');
        } catch (UnprocessableEntityHttpException) {
        }
        $this->em->flush();
        self::assertSame($periods, $this->countPeriods(), 'Aucune période fantôme.');
    }

    public function testOrigineEnAoutExtourneEnSeptembreVaDansLaPeriodeDeSeptembre(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $sept = $this->periode($this->profil, '2026-09-01', '2026-09-30');

        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-09-10'));
        $this->em->flush();

        self::assertSame($sept->getId()->toRfc4122(), $reversal->getPeriode()?->getId()->toRfc4122());
        self::assertNotSame($origin->getPeriode()?->getId()->toRfc4122(), $reversal->getPeriode()?->getId()->toRfc4122());
    }

    public function testOrigineDansUnePeriodeCloseExtourneDansLaPeriodeOuverte(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $origin->getPeriode()->setStatut(StatutPeriode::Cloturee);
        $sept = $this->periode($this->profil, '2026-09-01', '2026-09-30');
        $this->em->flush();

        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-09-10'));
        $this->em->flush();

        self::assertSame($sept->getId()->toRfc4122(), $reversal->getPeriode()?->getId()->toRfc4122());
        self::assertTrue($reversal->estScellee());
    }

    public function testDeuxExtournesDuMemeJournalSansFlushLeveUneLogicException(): void
    {
        $a = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $b = $this->encaisser($this->profil, $this->compteClient, 2000);
        $this->em->flush();

        $this->reverser->reverse($this->profil, $a, 'Rejet A', new \DateTimeImmutable('2026-08-20'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/flush requis/');
        $this->reverser->reverse($this->profil, $b, 'Rejet B', new \DateTimeImmutable('2026-08-20'));
    }

    public function testLeLettrageDeLOrigineResteIntactEtLExtourneNEstPasLettree(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();
        $line411 = null;
        foreach ($origin->getLignes() as $line) {
            if ($line->getCompte()?->getNumero() === '411000') {
                $line411 = $line;
            }
        }
        $author = $this->em->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        self::assertInstanceOf(Utilisateur::class, $author);
        $this->em->persist((new LettrageEcriture())->setLigne($line411)->setAuteur($author)->setDateLettrage(new \DateTimeImmutable('2026-08-19')));
        $this->em->flush();

        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();

        $repo = $this->em->getRepository(LettrageEcriture::class);
        self::assertCount(1, $repo->findBy(['ligne' => $line411->getId()]), 'Le lettrage de l\'origine est intact.');
        foreach ($reversal->getLignes() as $line) {
            self::assertCount(0, $repo->findBy(['ligne' => $line->getId()]), 'Les lignes de l\'extourne ne sont pas lettrées.');
        }
        self::assertSame(2, $this->em->getRepository(\App\Compta\Entity\LigneEcriture::class)->count(['ecriture' => $reversal->getId()]));
    }

    public function testAxesEtContrepartiesSontRecopies(): void
    {
        $origin = $this->poster->post(
            $this->profil,
            $this->em->getRepository(MoyenPaiement::class)->findOneBy(['code' => 'virement']),
            1000,
            new \DateTimeImmutable('2026-08-19'),
            $this->compteClient,
            'Encaissement',
            counterpartyType: 'crm_client',
            counterpartyId: $customer = Uuid::v4(),
            counterpartyLabel: 'Dupont',
        );
        foreach ($origin->getLignes() as $line) {
            $line->setAxeSite('SITE-1')->setAxeActivite('ACT-1')->setAxeFinanceur('FIN-1');
        }
        $this->em->flush();

        $reversal = $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-20'));
        $this->em->flush();

        $found = 0;
        foreach ($reversal->getLignes() as $line) {
            self::assertSame(['SITE-1', 'ACT-1', 'FIN-1'], [$line->getAxeSite(), $line->getAxeActivite(), $line->getAxeFinanceur()]);
            if ($line->getCompte()?->getNumero() === '411000') {
                ++$found;
                self::assertSame('crm_client', $line->getCounterpartyType());
                self::assertSame($customer->toRfc4122(), $line->getCounterpartyId()?->toRfc4122());
                self::assertSame('Dupont', $line->getCounterpartyLabel());
            }
        }
        self::assertSame(1, $found);
    }

    /**
     * Deux connexions : la transaction de l'appelant a déjà lu (instantané REPEATABLE READ) quand une autre
     * connexion commite une extourne de la même origine. Un `COUNT` ordinaire ne la voit pas ; la lecture
     * verrouillante, si.
     */
    public function testUneExtourneCommiteeApresLaPremiereLectureEstVue(): void
    {
        $origin = $this->encaisser($this->profil, $this->compteClient, 1000);
        $this->em->flush();

        $conn = $this->em->getConnection();
        $other = DriverManager::getConnection($conn->getParams());
        $conn->beginTransaction();
        try {
            $conn->fetchOne('SELECT COUNT(*) FROM compta_ecriture_comptable'); // première lecture : fixe l'instantané

            $columns = array_column($other->fetchAllAssociative('SHOW COLUMNS FROM compta_ecriture_comptable'), 'Field');
            $select = array_map(static fn (string $c): string => match ($c) {
                'id' => 'UNHEX(REPLACE(UUID(), \'-\', \'\'))',
                'piece_extourne_de_id' => 'id',
                'numero_sequence' => '999',
                default => $c,
            }, $columns);
            $other->executeStatement(sprintf(
                'INSERT INTO compta_ecriture_comptable (%s) SELECT %s FROM compta_ecriture_comptable WHERE id = ?',
                implode(',', $columns),
                implode(',', $select),
            ), [$origin->getId()->toBinary()]);

            try {
                $this->reverser->reverse($this->profil, $origin, 'Rejet', new \DateTimeImmutable('2026-08-20'));
                self::fail('Une extourne commitée par une autre transaction doit être vue.');
            } catch (ConflictHttpException $e) {
                self::assertStringContainsString('déjà été extournée', $e->getMessage());
            }
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $other->close();
        }
    }

    private function countAll(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM compta_ecriture_comptable');
    }

    private function countPeriods(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM compta_periode_comptable');
    }

    private function countReversals(EcritureComptable $origin): int
    {
        return (int) $this->em->getRepository(EcritureComptable::class)->createQueryBuilder('e')
            ->select('COUNT(e.id)')->andWhere('IDENTITY(e.pieceExtourneDe) = :o')
            ->setParameter('o', $origin->getId(), 'uuid')->getQuery()->getSingleScalarResult();
    }

    private function encaisser(ProfilExploitant $profil, CompteComptable $client, int $cents): EcritureComptable
    {
        $method = $this->em->getRepository(MoyenPaiement::class)->findOneBy(['code' => 'virement']);

        return $this->poster->post($profil, $method, $cents, new \DateTimeImmutable('2026-08-19'), $client, 'Encaissement');
    }

    private function mapMethod(ProfilExploitant $profil, CompteComptable $bank): void
    {
        $method = $this->em->getRepository(MoyenPaiement::class)->findOneBy(['code' => 'virement']);
        $mapping = $this->em->getRepository(PaymentMethodTreasuryAccount::class)
            ->findOneBy(['businessProfile' => $profil->getId(), 'paymentMethod' => $method->getId()]) ?? new PaymentMethodTreasuryAccount();
        $mapping->setBusinessProfile($profil)->setPaymentMethod($method)->setTreasuryAccount($bank);
        $this->em->persist($mapping);
        $this->em->flush();
    }

    private function periode(ProfilExploitant $profil, string $from, string $to, StatutPeriode $status = StatutPeriode::Ouverte): PeriodeComptable
    {
        $periode = (new PeriodeComptable())
            ->setProfilExploitant($profil)
            ->setDateDebut(new \DateTimeImmutable($from))
            ->setDateFin(new \DateTimeImmutable($to))
            ->setStatut($status);
        $this->em->persist($periode);
        $this->em->flush();

        return $periode;
    }

    private function compte(ProfilExploitant $profil, string $numero, string $libelle): CompteComptable
    {
        $compte = (new CompteComptable())->setProfilExploitant($profil)->setNumero($numero)->setLibelle($libelle)->setSens(SensCompte::Debit);
        $this->em->persist($compte);
        $this->em->flush();

        return $compte;
    }

    private function secondProfil(): ProfilExploitant
    {
        $etabB = $this->em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_B_NOM]);
        self::assertInstanceOf(Etablissement::class, $etabB);
        $profil = new ProfilExploitant();
        $profil->setType(TypeExploitant::RegieDirecte);
        $profil->setReferentielComptable(ReferentielComptable::M57);
        $profil->setSiren('552081317');
        $profil->setEtablissementPrincipal($etabB);
        $profil->addEtablissementRattache($etabB);
        $this->em->persist($profil);
        foreach (['ENC' => 'Encaissements', 'EXT' => 'Extournes'] as $code => $libelle) {
            $this->em->persist((new Journal())->setProfilExploitant($profil)->setCode($code)->setLibelle($libelle));
        }
        $this->em->persist((new TauxTva())->setProfilExploitant($profil)->setTaux('0.00')->setLibelle(TauxTva::LIBELLE_HORS_CHAMP)->setActif(true));
        $this->em->flush();

        return $profil;
    }
}
