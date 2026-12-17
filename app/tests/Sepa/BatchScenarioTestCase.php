<?php

declare(strict_types=1);

namespace App\Tests\Sepa;

use App\Audit\Entity\EntreeAudit;
use Doctrine\DBAL\DriverManager;
use App\Sepa\Dto\EcheanceSepaDue;
use App\Securite\Entity\Utilisateur;
use App\Facturation\Entity\InstallmentInvoice;
use App\Facturation\Service\InstallmentInvoicer;
use App\Compta\Entity\TauxTva;
use App\Compta\Entity\ProfilExploitant;
use App\DataFixtures\SocleFixtures;
use App\Membership\Entity\EcheanceSepa;
use App\Membership\Enum\StatutEcheanceSepa;
use App\Membership\Service\GenererRemiseSepaHandler;
use App\Organisation\Entity\Etablissement;
use App\Platform\Notification\NotificationOutcome;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\PreNotificationReason;
use App\Tests\Sport\SportApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/** Montage commun des tests des gestes de remise : une vraie remise préparée par la source Sport. */
abstract class BatchScenarioTestCase extends SportApiTestCase
{
    protected function remisePreparee(): RemiseSepa
    {
        $em = $this->em();
        $etab = $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $date = new \DateTimeImmutable('today');
        $echeances = $em->getRepository(EcheanceSepa::class)->createQueryBuilder('e')
            ->join('e.abonnement', 'a')
            ->andWhere('IDENTITY(a.etablissement) = :etab')
            ->andWhere('e.statut = :av')
            ->andWhere('e.dateProgrammee <= :date')
            ->setParameter('etab', $etab->getId(), 'uuid')
            ->setParameter('av', StatutEcheanceSepa::AVenir->value)
            ->setParameter('date', $date, 'date_immutable')
            ->getQuery()->getResult();
        self::assertNotEmpty($echeances, 'le jeu Sport doit porter des échéances dues');
        foreach ($echeances as $echeance) {
            $mandat = $echeance->getAbonnement()?->getMandatSepa();
            if (null === $mandat) {
                continue;
            }
            if (null !== $em->getRepository(DebitPreNotification::class)->findOneBy(['mandate' => $mandat, 'originReference' => (string) $echeance->getId()])) {
                continue;
            }
            $em->persist((new DebitPreNotification())
                ->setMandate($mandat)
                ->setOriginReference((string) $echeance->getId())
                ->setAmountCents($echeance->getMontantCentimes())
                ->setAnnouncedDueDate($echeance->getDateProgrammee())
                ->setSentAt($date->modify('-20 days'))
                ->setReason(PreNotificationReason::Schedule)
                ->setOutcome(NotificationOutcome::Envoyee));
        }
        $em->flush();

        return static::getContainer()->get(GenererRemiseSepaHandler::class)->generer($etab, $date);
    }

    protected function compter(StatutEcheanceSepa $statut): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM sport_echeance_sepa WHERE statut = ?', [$statut->value]);
    }

    protected function auditCount(string $action, string $cibleId, string $idEtablissement): int
    {
        $n = 0;
        foreach ($this->em()->getRepository(EntreeAudit::class)->findBy(['action' => $action, 'cibleId' => $cibleId]) as $e) {
            self::assertSame($idEtablissement, (string) $e->getEtablissement(), 'audit dans l\'établissement de la remise');
            ++$n;
        }

        return $n;
    }

    protected function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }

    /**
     * @param list<string>                     $arguments arguments de `run-batch-action.php`
     * @param \Closure(Connection): void       $changement ce que la connexion A fait avant de rendre le verrou
     *
     * @return array{ok: bool, code?: int|null, message?: string, statut?: string}
     */
    protected function gesteConcurrent(array $arguments, \Closure $changement, ?RemiseSepa $remise, ?array $verrou = null): array
    {
        $em = $this->em();
        $etab = $remise?->getEtablissement() ?? $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $autre = DriverManager::getConnection($em->getConnection()->getParams());
        $autre->beginTransaction();
        $enfant = null;
        try {
            [$sqlVerrou, $parametresVerrou] = $verrou ?? ['SELECT id FROM sepa_config_creancier WHERE etablissement_id = ? FOR UPDATE', [$etab->getId()->toBinary()]];
            $autre->fetchOne($sqlVerrou, $parametresVerrou);

            $enfant = proc_open(
                [\PHP_BINARY, __DIR__ . '/Support/run-batch-action.php', ...$arguments],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                \dirname(__DIR__, 2),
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

    /**
     * Émet la facture d'échéance de chaque ligne dont le mandat porte un client (celle que Facturation solde à la confirmation).
     *
     * @return list<string> identifiants des factures
     */
    protected function facturerLesLignes(RemiseSepa $remise): array
    {
        $em = $this->em();
        $conteneur = static::getContainer();
        $profil = $em->getRepository(ProfilExploitant::class)->findOneBy(['siren' => \App\Compta\DataFixtures\ComptaFixtures::PROFIL_SIREN]);
        self::assertInstanceOf(ProfilExploitant::class, $profil);
        $aujourdHui = new \DateTimeImmutable('today');
        $periodeOuverte = false;
        foreach ($em->getRepository(\App\Compta\Entity\PeriodeComptable::class)->findBy(['profilExploitant' => $profil->getId()]) as $periode) {
            $periodeOuverte = $periodeOuverte || $periode->couvre($aujourdHui);
        }
        if (!$periodeOuverte) {
            $periode = (new \App\Compta\Entity\PeriodeComptable())->setProfilExploitant($profil)
                ->setDateDebut($aujourdHui->modify('first day of January'))->setDateFin($aujourdHui->modify('last day of December'))
                ->setStatut(\App\Compta\Enum\StatutPeriode::Ouverte);
            $em->persist($periode);
        }
        $parametre = $em->getRepository(\App\Facturation\Entity\ParametreFacturationEtablissement::class)->findOneBy(['profilExploitant' => $profil->getId()]);
        if (null === $parametre) {
            $parametre = (new \App\Facturation\Entity\ParametreFacturationEtablissement())->setProfilExploitant($profil);
            $em->persist($parametre);
        }
        $parametre->setTauxTvaDefaut($em->getRepository(TauxTva::class)->findOneBy(['profilExploitant' => $profil->getId(), 'taux' => '20.00', 'actif' => true]));
        $parametre->setCompteProduitDefaut($em->getRepository(\App\Compta\Entity\CompteComptable::class)->findOneBy(['profilExploitant' => $profil->getId(), 'numero' => '706100']));
        $em->flush();

        $auteur = $em->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        /** @var InstallmentInvoicer $invoicer */
        $invoicer = $conteneur->get(InstallmentInvoicer::class);
        $factures = [];
        foreach ($remise->getLignes() as $ligne) {
            if (null === $ligne->getMandat()?->getClient()) {
                continue;
            }
            $reservation = $invoicer->facturer(new EcheanceSepaDue(
                referenceOrigine: (string) $ligne->getReferenceOrigine(),
                mandatId: $ligne->getMandat()->getId(),
                montantCentimes: $ligne->getMontantCentimes(),
                libelle: 'Abonnement — mensualité',
                dateEcheance: $aujourdHui,
            ), $remise->getEtablissement(), $auteur);
            self::assertInstanceOf(InstallmentInvoice::class, $reservation);
            $factures[] = (string) $reservation->getInvoiceId();
        }

        return $factures;
    }

    protected function compterEncaissements(): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM compta_ecriture_comptable e JOIN compta_journal j ON j.id = e.journal_id WHERE j.code = ?',
            ['ENC'],
        );
    }
}
