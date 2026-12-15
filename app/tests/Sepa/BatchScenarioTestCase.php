<?php

declare(strict_types=1);

namespace App\Tests\Sepa;

use App\Audit\Entity\EntreeAudit;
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
}
