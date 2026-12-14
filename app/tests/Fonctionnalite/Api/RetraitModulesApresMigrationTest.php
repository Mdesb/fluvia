<?php

declare(strict_types=1);

namespace App\Tests\Fonctionnalite\Api;

use App\Compta\Entity\TauxTva;
use App\Crm\Entity\Client;
use App\Crm\Enum\TypeClient;
use App\DataFixtures\SocleFixtures;
use App\Facturation\Entity\Facture;
use App\Fonctionnalite\Entity\FonctionnaliteEtablissement;
use App\Fonctionnalite\Service\CatalogueCapacites;
use App\Fonctionnalite\Service\Fonctionnalites;
use App\Facturation\Service\EmettreFactureDirecteHandler;
use App\Facturation\Service\FactureDirecteBuilder;
use App\Facturation\Service\ResolveurComptesFacturation;
use App\Organisation\Entity\Etablissement;
use App\Organisation\Service\EditorTenantResolver;
use App\Securite\Entity\Permission;
use App\Securite\Entity\Role;
use App\Securite\Entity\Utilisateur;
use App\Subscription\Entity\Plan;
use App\Subscription\Entity\PlanOption;
use App\Subscription\Entity\Subscription;
use App\Subscription\Enum\ProvisioningStatus;
use App\Subscription\Enum\SubscriptionStatus;
use App\Subscription\Service\DemoConfiguration;
use App\Subscription\Service\OfferCatalog;
use App\Subscription\Service\ProrationCalculator;
use App\Subscription\Service\ProvisioningService;
use App\Subscription\Service\SubscriptionInvoicer;
use App\Tests\Facturation\FacturationApiTestCase;
use App\Website\Entity\Trade;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261214100000;
use Psr\Log\NullLogger;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261214100000.php';

/**
 * G-5 : la raison d'être de la migration de retrait, prouvée de bout en bout.
 *
 * Ce que la purge protège n'est pas une table : c'est le provisionnement d'un abonnement qui portait
 * un code retiré, sa facture, et le chargement d'un métier dont une activité a disparu. On monte donc
 * un abonnement « empoisonné » (formule, options et items citant `project`, `lodging`, `dining`, plus
 * un métier qui porte les activités `lodging` et `dining`), puis :
 *
 *  - avec la purge : tout passe, et ne reste que ce qui est conservé ;
 *  - sans la purge (témoin) : les mêmes opérations échouent ou fuient. C'est ce témoin qui donne sa
 *    valeur aux assertions d'absence du premier test : sans lui, un vert ne distinguerait pas « purgé »
 *    de « jamais empoisonné ».
 */
final class RetraitModulesApresMigrationTest extends FacturationApiTestCase
{
    private const REMOVED = ['project', 'lodging', 'dining'];

    private const MONTH = '2026-09-01 09:00:00';

    private const PROVISIONING_AT = '2026-09-15 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['EDITOR_TENANT_ID'] = $_SERVER['EDITOR_TENANT_ID'] = $this->idEtablissement(SocleFixtures::ETAB_A_NOM);
    }

    public function testApresLaPurgeLAbonnementSeProvisionneSeFactureEtLesMetiersSeChargent(): void
    {
        $subscriptionId = $this->seedPoisonedSubscription();
        $db = $this->db();

        // Départ : l'empoisonnement existe en base (sinon « zéro après » ne prouverait rien).
        self::assertSame(3, (int) $db->fetchOne("SELECT COUNT(*) FROM subscription_item WHERE capability IN ('project','lodging','dining')"));
        self::assertSame(3, (int) $db->fetchOne("SELECT COUNT(*) FROM subscription_plan_option WHERE capability IN ('project','lodging','dining')"));
        self::assertSame(2, (int) $db->fetchOne("SELECT COUNT(*) FROM website_trade_activity WHERE activity IN ('lodging','dining')"));

        $this->play();
        $this->em()->clear();

        // 1. Hydratation : le métier se charge, il ne lui reste que l'activité conservée.
        $trade = $this->em()->getRepository(Trade::class)->findOneBy(['code' => 'metier-test']);
        self::assertInstanceOf(Trade::class, $trade);
        $activities = array_map(static fn ($a): string => $a->getActivity()->value, $trade->getActivities()->toArray());
        self::assertSame(['entry'], $activities);

        // 2. Catalogue vendu : ni project, ni lodging, ni dining ; l'option conservée y est (témoin que le filtre ne vide pas tout).
        $options = array_keys($this->offerCatalog()->activeOptions());
        self::assertContains('reservation', $options);
        foreach (self::REMOVED as $code) {
            self::assertNotContains($code, $options, "Le catalogue vendu ne présente plus « $code ».");
        }

        // 3. Facturation : formule + option conservée, aucune ligne pour un code retiré.
        $subscription = $this->subscription($subscriptionId);
        $invoice = $this->invoice($subscription);
        $designations = $this->designations($invoice);
        self::assertCount(2, $designations, 'Une ligne pour la formule, une pour l\'option conservée.');
        foreach (self::REMOVED as $code) {
            foreach ($designations as $designation) {
                self::assertStringNotContainsStringIgnoringCase($code, $designation);
            }
        }

        // 4. Provisionnement : aucune exception, les modules conservés sont activés, aucun code retiré.
        $this->roleTemplate();
        $outcome = $this->provisioner()->provision($this->subscription($subscriptionId), new \DateTimeImmutable(self::PROVISIONING_AT));
        self::assertSame(ProvisioningStatus::Completed, $outcome->request->getStatus());
        $establishment = $outcome->request->getEstablishment();
        self::assertInstanceOf(Etablissement::class, $establishment);

        $active = $this->activeCodes($establishment);
        self::assertContains('reservation', $active);
        self::assertContains('stay', $active, 'Stay reste activable sans activité.');
        self::assertContains('controle_acces', $active);
        foreach (self::REMOVED as $code) {
            self::assertNotContains($code, $active);
        }
    }

    /**
     * Témoin du piège : la même base, sans jouer la migration. Chaque opération que le test précédent
     * déclare saine échoue ou fuit ici.
     */
    public function testSansLaPurgeLesMemesOperationsEchouentOuFuient(): void
    {
        $subscriptionId = $this->seedPoisonedSubscription();
        $this->em()->clear();

        // Catalogue vendu : les codes retirés fuient (l'option n'est plus reconnue « non vendable »).
        $options = array_keys($this->offerCatalog()->activeOptions());
        foreach (self::REMOVED as $code) {
            self::assertContains($code, $options, "Sans purge, « $code » redevient vendable.");
        }

        // Facturation : un code retiré se facture.
        $designations = $this->designations($this->invoice($this->subscription($subscriptionId)));
        self::assertGreaterThan(2, \count($designations), 'Sans purge, des lignes de modules retirés sont facturées.');

        // Hydratation : une activité hors enum lève une ValueError.
        $this->em()->clear();
        $caught = null;
        try {
            $trade = $this->em()->getRepository(Trade::class)->findOneBy(['code' => 'metier-test']);
            self::assertInstanceOf(Trade::class, $trade);
            $trade->getActivities()->toArray();
        } catch (\ValueError $e) {
            $caught = $e;
        }
        self::assertInstanceOf(\ValueError::class, $caught, 'Sans purge, le métier ne se charge pas.');

        // Provisionnement : `definir()` refuse un code inconnu du catalogue.
        $this->em()->clear();
        $this->roleTemplate();
        $this->expectException(\InvalidArgumentException::class);
        // Le message distingue ce refus des InvalidOfferException / InvalidPeriodException du même chemin.
        $this->expectExceptionMessage('Capacité inconnue du catalogue');
        $this->provisioner()->provision($this->subscription($subscriptionId), new \DateTimeImmutable(self::PROVISIONING_AT));
    }

    /** @return string identifiant (RFC 4122) de l'abonnement empoisonné */
    private function seedPoisonedSubscription(): string
    {
        $editor = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        \assert($editor instanceof Etablissement);

        $client = (new Client())
            ->setType(TypeClient::Morale)
            ->setRaisonSociale('Camping des Pins')
            ->setNom('Martin')
            ->setPrenom('Claire')
            ->setSiret('12345678900011')
            ->setAdresse(['rue' => '9 rue des Abonnes', 'cp' => '75016', 'ville' => 'Paris', 'pays' => 'FR'])
            ->setEmail('prospect@exemple.test')
            ->setGroupe($editor->getRegion()?->getGroupe())
            ->setEtablissementCreation($editor);
        $this->em()->persist($client);

        $plan = (new Plan())
            ->setCode('plan-empoisonne')
            ->setLabel('Formule empoisonnée')
            ->setMonthlyPriceCents(4900)
            ->setIncludedCapabilities(['controle_acces', 'stay', 'project', 'lodging'])
            ->setActive(true);
        $this->em()->persist($plan);

        foreach (['reservation', ...self::REMOVED] as $code) {
            $this->em()->persist((new PlanOption())->setCapability($code)->setLabel("Option $code")->setMonthlyPriceCents(1500)->setActive(true));
        }

        $since = new \DateTimeImmutable('2026-08-01 09:00:00');
        $subscription = (new Subscription())->setCustomerReference($client->getId()->toRfc4122())->setPlan($plan);
        foreach (['reservation', ...self::REMOVED] as $code) {
            $subscription->addOption($code, 1500, $since);
        }
        $subscription->transitionTo(SubscriptionStatus::Active, $since);
        $this->em()->persist($subscription);
        $this->em()->flush();

        // Un métier qui porte deux activités retirées et une conservée : SQL brut, l'enum ne peut plus les écrire.
        $db = $this->db();
        $db->executeStatement(
            'INSERT INTO website_trade (id, code, slug, name, search_title, lead, position, status) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?, ?, ?, ?, 0, ?)',
            ['metier-test', 'metier-test', 'Métier test', 'Métier test', 'Chapeau', 'draft'],
        );
        $tradeId = $db->fetchOne('SELECT id FROM website_trade WHERE code = ?', ['metier-test']);
        foreach (['lodging', 'dining', 'entry'] as $position => $activity) {
            $db->executeStatement(
                'INSERT INTO website_trade_activity (id, trade_id, activity, position) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?, ?)',
                [$tradeId, $activity, $position],
            );
        }

        $id = $subscription->getId()->toRfc4122();
        $this->em()->clear();

        return $id;
    }

    private function play(): void
    {
        $migration = new Version20261214100000($this->db(), new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db()->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function invoice(Subscription $subscription): Facture
    {
        $c = static::getContainer();
        /** @var ResolveurComptesFacturation $accounts */
        $accounts = $c->get(ResolveurComptesFacturation::class);
        /** @var FactureDirecteBuilder $builder */
        $builder = $c->get(FactureDirecteBuilder::class);
        /** @var EmettreFactureDirecteHandler $issuer */
        $issuer = $c->get(EmettreFactureDirecteHandler::class);
        /** @var CatalogueCapacites $capabilities */
        $capabilities = $c->get(CatalogueCapacites::class);

        $invoicer = new SubscriptionInvoicer(
            $this->em(),
            new EditorTenantResolver($this->em(), $this->idEtablissement(SocleFixtures::ETAB_A_NOM)),
            $accounts,
            $builder,
            $issuer,
            $capabilities,
            new ProrationCalculator(),
        );

        $vat = $this->em()->getRepository(TauxTva::class)->find($this->idTauxTva('Taux normal 20 %'));
        \assert($vat instanceof TauxTva);
        $author = $this->em()->getRepository(Utilisateur::class)->find($this->idAdmin());
        \assert($author instanceof Utilisateur);

        $entry = $invoicer->facturerLeMois($subscription, new \DateTimeImmutable(self::MONTH), $author, $vat);
        $invoice = $this->em()->getRepository(Facture::class)->find($entry->getInvoiceId());
        self::assertInstanceOf(Facture::class, $invoice);

        return $invoice;
    }

    /** @return list<string> */
    private function designations(Facture $invoice): array
    {
        return array_values(array_map(static fn ($l): string => $l->getDesignation(), $invoice->getLignes()->toArray()));
    }

    /** @return list<string> */
    private function activeCodes(Etablissement $establishment): array
    {
        $rows = $this->em()->getRepository(FonctionnaliteEtablissement::class)->findBy(['etablissement' => $establishment, 'active' => true]);

        return array_values(array_map(static fn (FonctionnaliteEtablissement $f): string => $f->getCapaciteCode(), $rows));
    }

    private function subscription(string $id): Subscription
    {
        $subscription = $this->em()->getRepository(Subscription::class)->find($id);
        self::assertInstanceOf(Subscription::class, $subscription);

        return $subscription;
    }

    private function offerCatalog(): OfferCatalog
    {
        /** @var CatalogueCapacites $capabilities */
        $capabilities = static::getContainer()->get(CatalogueCapacites::class);

        return new OfferCatalog($this->em(), $capabilities);
    }

    private function provisioner(): ProvisioningService
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        /** @var Fonctionnalites $features */
        $features = static::getContainer()->get(Fonctionnalites::class);

        return new ProvisioningService($this->em(), $hasher, $features, new DemoConfiguration([]));
    }

    private function roleTemplate(): void
    {
        $permission = (new Permission())->setModule('organisation')->setAction('administrer');
        $this->em()->persist($permission);
        $role = (new Role())->setNom(ProvisioningService::ADMIN_ROLE_TEMPLATE)->setEstModele(true);
        $role->addPermission($permission);
        $this->em()->persist($role);
        $this->em()->flush();
    }

    private function db(): Connection
    {
        /** @var Connection $db */
        $db = static::getContainer()->get('doctrine')->getConnection();

        return $db;
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
