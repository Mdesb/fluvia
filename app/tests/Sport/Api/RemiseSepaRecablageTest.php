<?php

declare(strict_types=1);

namespace App\Tests\Sport\Api;

use App\Platform\Notification\NotificationOutcome;
use App\Sepa\Entity\ConfigCreancierSepa;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Enum\PreNotificationReason;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\ReglementFacture;
use App\Facturation\Enum\StatutFacture;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Port\CollecteurSepaInterface;
use App\Sepa\Service\GenerationRemiseHandler;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use App\Membership\Entity\EcheanceSepa;
use App\Membership\Enum\StatutEcheanceSepa;
use App\Membership\Service\GenererRemiseSepaHandler;
use App\Tests\Sport\SportApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Preuve du recâblage Sport → module SEPA partagé (plan-sepa.md §5) : `GenererRemiseSepaHandler`
 * (Sport) délègue entièrement à `App\Sepa\Service\GenerationRemiseHandler` via le port
 * `SportEcheanceSepaSource` — la remise produite est une **vraie** `App\Sepa\Entity\RemiseSepa` avec
 * un pain.008 réel, l'échéancier fitness Sport est LU (`echeancesDues`).
 *
 * ADAPTE A L'ETAPE 5 (plan sepa-raccordement-bancaire) : la génération PRÉPARE seulement. La remise sort
 * `generee`, les lignes `preparee`, `echeance_limite_le` est calculée ; aucune échéance ne bouge, aucun
 * encaissement n'est écrit, aucune facture n'est soldée, aucun `EcheancesCollecteesEvent` n'est émis.
 * Avant l'étape 5, ce test attendait `transmise` et des échéances `prelevee` à la génération.
 */
final class RemiseSepaRecablageTest extends SportApiTestCase
{
    public function testGenererRemiseProduitUnPain008ReelSansRienTransmettreNiEncaisser(): void
    {
        [, , $idA] = $this->adminSurA();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $etablissement = $em->getRepository(\App\Organisation\Entity\Etablissement::class)->find($idA);
        self::assertNotNull($etablissement);

        $configCreancier = $em->getRepository(ConfigCreancierSepa::class)->findOneBy(['etablissement' => $etablissement]);
        self::assertNotNull($configCreancier, 'Fixture ComptaFixtures/SepaFixtures : config créancier régie requise sur A.');
        self::assertSame('regie', $configCreancier->getVariante()?->value);

        $dateExecution = new \DateTimeImmutable('today');
        $nbEcheancesDuesAvant = \count($em->getRepository(EcheanceSepa::class)->createQueryBuilder('e')
            ->join('e.abonnement', 'a')
            ->andWhere('IDENTITY(a.etablissement) = :etab')
            ->andWhere('e.statut = :av')
            ->andWhere('e.dateProgrammee <= :date')
            ->setParameter('etab', $etablissement->getId(), 'uuid')
            ->setParameter('av', StatutEcheanceSepa::AVenir->value)
            ->setParameter('date', $dateExecution, 'date_immutable')
            ->getQuery()->getResult());
        self::assertGreaterThan(0, $nbEcheancesDuesAvant, 'Le jeu de démonstration Sport doit avoir au moins une échéance due.');

        // Sans préavis, aucune échéance n'est collectable — et c'est voulu. Voir `preavisPour()`.
        $this->preavisPour($em, $etablissement, $dateExecution);

        /** @var GenererRemiseSepaHandler $handler */
        $handler = static::getContainer()->get(GenererRemiseSepaHandler::class);
        $reglementsAvant = $em->getRepository(ReglementFacture::class)->count([]);
        $facturesPayeesAvant = $em->getRepository(Facture::class)->count(['statut' => StatutFacture::Payee]);
        $factureEnAttenteAvant = $em->getRepository(Facture::class)->count(['statut' => StatutFacture::EnAttentePaiement]);
        $encaissementsAvant = $this->compterEncaissements($em);
        $remise = $handler->generer($etablissement, $dateExecution);

        self::assertSame(StatutRemiseSepa::Generee, $remise->getStatut());
        self::assertNull($remise->getReferenceTransmission(), 'rien n\'a été transmis à la banque');
        self::assertNull($remise->getTransmiseLe());
        self::assertSame($nbEcheancesDuesAvant, $remise->getNbTxs());
        self::assertGreaterThan(0, $remise->getCtrlSumCentimes());
        self::assertNotNull($remise->getContenuXml());
        self::assertStringContainsString('urn:iso:std:iso:20022:tech:xsd:pain.008.001.02', (string) $remise->getContenuXml());
        // Établissement A = régie (ProfilExploitant régie directe, ComptaFixtures) : UltmtCdtr attendu.
        self::assertStringContainsString('<UltmtCdtr>', (string) $remise->getContenuXml());

        // Date limite de dépôt = date de prélèvement - délai de l'établissement (défaut 2 jours sans ligne de réglage).
        self::assertEquals($dateExecution->modify('-2 days'), $remise->getEcheanceLimiteLe());
        foreach ($remise->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Preparee, $ligne->getStatut());
        }

        // ⚠ LA NON-RÉGRESSION CLÉ : AUCUN EFFET D'ENCAISSEMENT.
        $em->clear();
        self::assertSame(
            $nbEcheancesDuesAvant,
            $this->compterEcheances($em, $etablissement, StatutEcheanceSepa::AVenir, $dateExecution),
            'les échéances restent a_venir : ni transmises ni prélevées à la génération',
        );
        self::assertSame(0, $this->compterEcheances($em, $etablissement, StatutEcheanceSepa::Prelevee), 'aucune échéance prélevée');
        self::assertSame(0, $this->compterEcheances($em, $etablissement, StatutEcheanceSepa::Transmise), 'aucune échéance transmise');
        self::assertSame($reglementsAvant, $em->getRepository(ReglementFacture::class)->count([]), 'aucun règlement (donc aucune écriture ENC)');
        self::assertSame($facturesPayeesAvant, $em->getRepository(Facture::class)->count(['statut' => StatutFacture::Payee]), 'aucune facture soldée');
        self::assertSame($factureEnAttenteAvant, $em->getRepository(Facture::class)->count(['statut' => StatutFacture::EnAttentePaiement]), 'les factures restent en_attente_paiement');
        self::assertSame($encaissementsAvant, $this->compterEncaissements($em), 'aucune écriture du journal ENC');

        // Plus aucun lien avec le collecteur : la génération ne le reçoit plus.
        $parametres = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            (new \ReflectionMethod(GenerationRemiseHandler::class, '__construct'))->getParameters(),
        );
        self::assertNotContains(CollecteurSepaInterface::class, $parametres, 'la génération n\'appelle plus le collecteur');
        self::assertNotContains(EventDispatcherInterface::class, $parametres, 'la génération n\'émet plus d\'événement de collecte');
    }

    /** P2 : une 2e génération ne reprend pas les échéances déjà portées par une ligne ouverte ; une remise annulée les libère. */
    public function testUneSecondeGenerationNeReprendPasLesMemesEcheancesEtUneRemiseAnnuleeLesLibere(): void
    {
        [, , $idA] = $this->adminSurA();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $etablissement = $em->getRepository(\App\Organisation\Entity\Etablissement::class)->find($idA);
        self::assertNotNull($etablissement);
        $dateExecution = new \DateTimeImmutable('today');
        $this->preavisPour($em, $etablissement, $dateExecution);

        /** @var GenererRemiseSepaHandler $handler */
        $handler = static::getContainer()->get(GenererRemiseSepaHandler::class);
        $premiere = $handler->generer($etablissement, $dateExecution);
        self::assertGreaterThan(0, $premiere->getNbTxs(), 'témoin : la première remise porte des lignes');

        try {
            $handler->generer($etablissement, $dateExecution);
            self::fail('La 2e génération ne devait rien trouver : tout est déjà porté par une ligne ouverte.');
        } catch (UnprocessableEntityHttpException $e) {
            self::assertStringContainsString('Aucune échéance due', $e->getMessage());
        }

        // Une ligne REJETÉE reste une ligne ouverte pour P2 (pas de re-présentation automatique).
        foreach ($premiere->getLignes() as $ligne) {
            $ligne->setStatut(SepaLineStatus::Rejetee);
        }
        $em->flush();
        try {
            $handler->generer($etablissement, $dateExecution);
            self::fail('Une ligne rejetée ne libère pas l\'échéance.');
        } catch (UnprocessableEntityHttpException) {
            self::addToAssertionCount(1);
        }

        // Annulée : l'échéance est libérée et repart dans la remise suivante.
        foreach ($premiere->getLignes() as $ligne) {
            $ligne->setStatut(SepaLineStatus::Annulee);
        }
        $premiere->setStatut(StatutRemiseSepa::Annulee);
        $em->flush();
        $nouvelle = $handler->generer($etablissement, $dateExecution);
        self::assertSame($premiere->getNbTxs(), $nouvelle->getNbTxs());
        self::assertNotSame($premiere->getId(), $nouvelle->getId());
    }

    private function compterEcheances(EntityManagerInterface $em, \App\Organisation\Entity\Etablissement $etablissement, StatutEcheanceSepa $statut, ?\DateTimeImmutable $jusquau = null): int
    {
        $qb = $em->getRepository(EcheanceSepa::class)->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->join('e.abonnement', 'a')
            ->andWhere('IDENTITY(a.etablissement) = :etab')
            ->andWhere('e.statut = :statut')
            ->setParameter('etab', $etablissement->getId(), 'uuid')
            ->setParameter('statut', $statut->value);
        if ($jusquau !== null) {
            $qb->andWhere('e.dateProgrammee <= :date')->setParameter('date', $jusquau, 'date_immutable');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function compterEncaissements(EntityManagerInterface $em): int
    {
        return (int) $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM compta_ecriture_comptable e JOIN compta_journal j ON j.id = e.journal_id WHERE j.code = ?',
            ['ENC'],
        );
    }

    /**
     * Énonce le préavis qu'un prélèvement licite suppose déjà émis.
     *
     * **Pourquoi ce test a cessé de passer, et pourquoi ce n'est pas lui qu'il fallait réparer.**
     * `claude-D` a construit le préavis réglementaire — informer le débiteur du montant et de la date
     * avant chaque prélèvement — puis câblé la remise pour écarter les échéances non couvertes. Ce test
     * s'est mis à échouer, et sa formule est la bonne : **il ne casse pas malgré le changement, il casse
     * parce qu'il décrivait un comportement qui n'était pas licite.** Le module Sport prélevait sans que
     * personne n'ait été prévenu.
     *
     * **Adapter le test sans adapter le chemin réel remettrait le défaut là où il était**, cette fois
     * couvert par un test vert. Ce n'est donc pas ce qu'on fait ici.
     *
     * Un test **énonce un passé cohérent**, exactement comme il énonce qu'un mandat a été signé. Ce qui
     * est fabriqué ici, c'est **l'envoi**, pas la vérification : `covers()` relit ces préavis et contrôle
     * le montant et le délai comme pour n'importe quelle échéance. Un montant faux ou un délai trop court
     * ferait toujours échouer ce test.
     *
     * **⚠ Et le chemin réel n'est PAS réparé — il ne peut pas l'être ici.** Annoncer au moment de
     * générer ne satisferait jamais le délai de quatorze jours : `sentAt` serait aujourd'hui. Le préavis
     * relève d'une tâche planifiée qui annonce les échéances à venir, **et cette tâche n'existe pas** :
     * `App\Sepa` ne déclare aucune commande, et le catalogue d'ordonnancement ne connaît aucun préavis.
     * En production, aucune échéance ne serait donc jamais couverte, indéfiniment.
     *
     * C'est le motif du dépôt sous sa forme la plus coûteuse : **le mécanisme existe, l'appel manque.**
     * Signalé à `claude-D`, à qui `App\Sepa` appartient.
     */
    private function preavisPour(
        EntityManagerInterface $em,
        \App\Organisation\Entity\Etablissement $etablissement,
        \DateTimeImmutable $dateExecution,
    ): void {
        $echeances = $em->getRepository(EcheanceSepa::class)->createQueryBuilder('e')
            ->join('e.abonnement', 'a')
            ->andWhere('IDENTITY(a.etablissement) = :etab')
            ->andWhere('e.statut = :av')
            ->andWhere('e.dateProgrammee <= :date')
            ->setParameter('etab', $etablissement->getId(), 'uuid')
            ->setParameter('av', StatutEcheanceSepa::AVenir->value)
            ->setParameter('date', $dateExecution, 'date_immutable')
            ->getQuery()->getResult();

        foreach ($echeances as $echeance) {
            $mandat = $echeance->getAbonnement()?->getMandatSepa();

            if ($mandat === null) {
                continue;
            }

            $preavis = (new DebitPreNotification())
                ->setMandate($mandat)
                // La référence d'origine est celle que `SportEcheanceSepaSource` transmet : l'identifiant
                // de l'échéance. Un autre choix ici et `covers()` ne rapprocherait rien.
                ->setOriginReference((string) $echeance->getId())
                ->setAmountCents($echeance->getMontantCentimes())
                ->setAnnouncedDueDate($echeance->getDateProgrammee())
                ->setSentAt($dateExecution->modify('-20 days'))
                ->setReason(PreNotificationReason::Schedule)
                ->setOutcome(NotificationOutcome::Envoyee);

            $em->persist($preavis);
        }

        $em->flush();
    }
}
