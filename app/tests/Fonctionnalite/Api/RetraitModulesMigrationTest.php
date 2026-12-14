<?php

declare(strict_types=1);

namespace App\Tests\Fonctionnalite\Api;

use App\DataFixtures\SocleFixtures;
use App\Tests\Fonctionnalite\FonctionnaliteApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261214100000;
use Psr\Log\NullLogger;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261214100000.php';

/**
 * La migration de retrait de Project, Lodging et Dining, jouée sur des lignes de chaque sorte.
 *
 * Le harnais bâtit le schéma depuis le mapping : un test vert ne dit rien de la migration. Ici on pose,
 * en SQL brut (jamais par l'ORM : le test reste valable une fois les entités retirées), des lignes
 * pour les trois codes retirés ET pour des codes conservés, on joue `up()`, puis on compare :
 * chaque catégorie retirée tombe à zéro, chaque témoin conservé reste identique. Une assertion
 * d'absence n'a de valeur que si la ligne existait avant : les comptes de départ sont donc vérifiés.
 *
 * Les quatre tables sont posées ici (`CREATE TABLE IF NOT EXISTS`) : une fois le mapping débarrassé
 * des entités, le harnais ne les crée plus. Le test change la structure de la base (la migration les
 * supprime) : il le déclare en les recréant au besoin et en les supprimant en `tearDown`.
 */
final class RetraitModulesMigrationTest extends FonctionnaliteApiTestCase
{
    /** Ordre de suppression : enfants avant parents. */
    private const REMOVED_TABLES = ['project_task', 'project_project', 'dining_order_line', 'dining_order'];

    private const REMOVED = ['project', 'lodging', 'dining'];

    private const KEPT = ['reservation', 'stay'];

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        /** @var Connection $db */
        $db = static::getContainer()->get('doctrine')->getConnection();
        $this->db = $db;
        $this->createRemovedTables();
    }

    protected function tearDown(): void
    {
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (self::REMOVED_TABLES as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        // Le harnais ne bâtit le schéma qu'une fois par processus, et certains tests (chargement des fixtures)
        // ne passent pas par lui : tant que les entités de ces modules sont encore mappées, on leur rend leurs
        // tables. Une fois les entités retirées, le mapping n'en porte plus et rien n'est recréé.
        /** @var \Doctrine\ORM\EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $mapped = array_values(array_filter(
            $em->getMetadataFactory()->getAllMetadata(),
            static fn (\Doctrine\ORM\Mapping\ClassMetadata $m): bool => \in_array($m->getTableName(), self::REMOVED_TABLES, true),
        ));
        // Seules les instructions de ces tables : l'outil ajoute aussi celles de listeners (cache_items…).
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach ((new \Doctrine\ORM\Tools\SchemaTool($em))->getCreateSchemaSql($mapped) as $sql) {
            if (preg_match('/^(?:CREATE|ALTER) TABLE (\w+)/', $sql, $m) === 1 && \in_array($m[1], self::REMOVED_TABLES, true)) {
                $this->db->executeStatement($sql);
            }
        }
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    public function testPurgeLesLignesDesTroisCodesEtGardeLesAutres(): void
    {
        $this->seed();

        $before = $this->measure();
        // Témoins positifs : chaque catégorie retirée a des lignes avant, sinon « zéro après » ne prouve rien.
        foreach (self::REMOVED as $code) {
            foreach (['activations', 'options', 'items'] as $category) {
                self::assertSame(1, $before[$category][$code] ?? 0, "Départ : $category / $code.");
            }
        }
        foreach (self::KEPT as $code) {
            foreach (['activations', 'options', 'items'] as $category) {
                self::assertSame(1, $before[$category][$code] ?? 0, "Départ : $category / $code (témoin conservé).");
            }
        }
        self::assertSame(1, $before['activities']['lodging'] ?? 0);
        self::assertSame(1, $before['activities']['dining'] ?? 0);
        self::assertSame(1, $before['activities']['entry'] ?? 0);
        self::assertSame(3, $before['permissions']['lodging'] ?? 0);
        self::assertSame(4, $before['permissions']['dining'] ?? 0);
        self::assertSame(1, $before['permissions']['stay'] ?? 0);
        self::assertSame(3, $before['grants']['lodging'] ?? 0);
        self::assertSame(4, $before['grants']['dining'] ?? 0);
        self::assertSame(1, $before['grants']['stay'] ?? 0);
        foreach (['project_project', 'project_task', 'dining_order', 'dining_order_line'] as $table) {
            self::assertTrue($this->db->createSchemaManager()->tablesExist([$table]), "Départ : la table $table existe.");
            self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM $table"), "Départ : une ligne dans $table.");
        }
        $untouchedPlan = $this->plan('plan-intact');
        self::assertSame('["reservation","stay"]', $untouchedPlan);

        $this->play('up');

        $after = $this->measure();
        foreach (self::REMOVED as $code) {
            foreach (['activations', 'options', 'items'] as $category) {
                self::assertSame(0, $after[$category][$code] ?? 0, "Après : $category / $code.");
            }
        }
        foreach (self::KEPT as $code) {
            foreach (['activations', 'options', 'items'] as $category) {
                self::assertSame($before[$category][$code], $after[$category][$code] ?? 0, "Après : $category / $code conservé.");
            }
        }
        self::assertSame(['entry' => 1], $after['activities'], 'Seule l\'activité conservée reste.');
        self::assertSame(['stay' => 1], $after['permissions'], 'Seule la permission conservée reste (les sept retirées sont parties).');
        self::assertSame(['stay' => 1], $after['grants'], 'Les attributions des sept permissions sont parties, celle de stay.read reste.');

        self::assertSame('["reservation","stay"]', $this->plan('plan-mixte'));
        self::assertSame('["reservation"]', $this->plan('plan-doublon'));
        self::assertSame($untouchedPlan, $this->plan('plan-intact'), 'Un plan sans code retiré est inchangé octet pour octet.');
        self::assertSame('[]', $this->plan('plan-vide'));

        foreach (['project_project', 'project_task', 'dining_order', 'dining_order_line'] as $table) {
            self::assertFalse($this->db->createSchemaManager()->tablesExist([$table]), "Après : la table $table est supprimée.");
        }
    }

    public function testRejouerUpNeLeveRienEtNeChangeRien(): void
    {
        $this->seed();
        $this->play('up');
        $once = $this->measure();
        $plans = [$this->plan('plan-mixte'), $this->plan('plan-vide'), $this->plan('plan-intact')];
        // Témoin : la première passe a bien travaillé (sinon rejouer sur du vide ne prouverait rien).
        self::assertSame(['entry' => 1], $once['activities']);

        $this->play('up');

        self::assertSame($once, $this->measure());
        self::assertSame($plans, [$this->plan('plan-mixte'), $this->plan('plan-vide'), $this->plan('plan-intact')]);
    }

    public function testDownEstIrreversible(): void
    {
        $this->expectException(IrreversibleMigration::class);

        $this->play('down');
    }

    private function play(string $direction): void
    {
        $migration = new Version20261214100000($this->db, new NullLogger());
        $migration->{$direction}(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /**
     * @return array{
     *   activations: array<string, int>, options: array<string, int>, items: array<string, int>,
     *   activities: array<string, int>, permissions: array<string, int>, grants: array<string, int>
     * }
     */
    private function measure(): array
    {
        $group = fn (string $sql): array => array_map('intval', $this->db->fetchAllKeyValue($sql));

        return [
            'activations' => $group('SELECT capacite_code, COUNT(*) FROM fonctionnalite_etablissement GROUP BY capacite_code'),
            'options' => $group('SELECT capability, COUNT(*) FROM subscription_plan_option GROUP BY capability'),
            'items' => $group('SELECT capability, COUNT(*) FROM subscription_item GROUP BY capability'),
            'activities' => $group('SELECT activity, COUNT(*) FROM website_trade_activity GROUP BY activity'),
            'permissions' => $group("SELECT module, COUNT(*) FROM sec_permission WHERE module IN ('lodging','dining','stay') GROUP BY module"),
            'grants' => $group("SELECT p.module, COUNT(*) FROM sec_role_permission rp INNER JOIN sec_permission p ON p.id = rp.permission_id WHERE p.module IN ('lodging','dining','stay') GROUP BY p.module"),
        ];
    }

    private function plan(string $code): string
    {
        return (string) $this->db->fetchOne('SELECT included_capabilities FROM subscription_plan WHERE code = ?', [$code]);
    }

    private function seed(): void
    {
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        $establishment = $this->db->fetchOne('SELECT id FROM org_etablissement WHERE nom = ?', [SocleFixtures::ETAB_A_NOM]);
        self::assertNotFalse($establishment, 'Établissement des fixtures introuvable.');
        $roleId = $this->db->fetchOne('SELECT id FROM sec_role WHERE nom = ?', ['Administrateur groupe']);
        self::assertNotFalse($roleId, 'Rôle des fixtures introuvable.');

        // Table rase des catégories mesurées : les fixtures y posent déjà des lignes, le test compte les siennes.
        foreach (['fonctionnalite_etablissement', 'subscription_plan_option', 'subscription_item', 'website_trade_activity', 'subscription_plan', 'website_trade'] as $table) {
            $this->db->executeStatement('DELETE FROM ' . $table);
        }
        $this->db->executeStatement("DELETE rp FROM sec_role_permission rp INNER JOIN sec_permission p ON p.id = rp.permission_id WHERE p.module IN ('lodging','dining','stay')");
        $this->db->executeStatement("DELETE FROM sec_permission WHERE module IN ('lodging','dining','stay')");

        foreach ([...self::REMOVED, ...self::KEPT] as $code) {
            $this->db->executeStatement(
                'INSERT INTO fonctionnalite_etablissement (id, capacite_code, active, modifie_le, etablissement_id) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, 1, NOW(), ?)',
                [$code, $establishment],
            );
            $this->db->executeStatement(
                'INSERT INTO subscription_plan_option (id, capability, label, monthly_price_cents, active) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?, 1000, 1)',
                [$code, "Option $code"],
            );
            $this->db->executeStatement(
                'INSERT INTO subscription_item (id, capability, unit_price_cents, active_from, subscription_id) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, 1000, NOW(), UNHEX(REPLACE(UUID(), \'-\', \'\')))',
                [$code],
            );
        }

        foreach ([
            'plan-mixte' => ['reservation', 'lodging', 'stay', 'dining', 'project'],
            'plan-doublon' => ['dining', 'reservation', ' Dining '],
            'plan-intact' => ['reservation', 'stay'],
            'plan-vide' => ['project', 'lodging', 'dining'],
        ] as $code => $codes) {
            $this->db->executeStatement(
                'INSERT INTO subscription_plan (id, code, label, monthly_price_cents, included_capabilities, active) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?, 0, ?, 1)',
                [$code, $code, json_encode($codes, JSON_THROW_ON_ERROR)],
            );
        }

        $this->db->executeStatement(
            'INSERT INTO website_trade (id, code, slug, name, search_title, lead, position, status) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?, ?, ?, ?, 0, ?)',
            ['metier-test', 'metier-test', 'Métier test', 'Métier test', 'Chapeau', 'draft'],
        );
        $trade = $this->db->fetchOne('SELECT id FROM website_trade WHERE code = ?', ['metier-test']);
        foreach (['lodging', 'dining', 'entry'] as $position => $activity) {
            $this->db->executeStatement(
                'INSERT INTO website_trade_activity (id, trade_id, activity, position) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?, ?)',
                [$trade, $activity, $position],
            );
        }

        foreach (['lodging' => ['read', 'write', 'manage_rates'], 'dining' => ['read', 'write', 'fire', 'void'], 'stay' => ['read']] as $module => $actions) {
            foreach ($actions as $action) {
                $this->db->executeStatement(
                    'INSERT IGNORE INTO sec_permission (id, module, action) VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, ?)',
                    [$module, $action],
                );
                $this->db->executeStatement(
                    'INSERT IGNORE INTO sec_role_permission (role_id, permission_id) SELECT ?, id FROM sec_permission WHERE module = ? AND action = ?',
                    [$roleId, $module, $action],
                );
            }
        }

        // Une ligne par table retirée, parent puis enfant.
        $this->db->executeStatement(
            'INSERT INTO project_project (id, name, status, created_at, establishment_id) VALUES (UNHEX(\'00000000000000000000000000000001\'), ?, ?, NOW(), ?)',
            ['Projet', 'active', $establishment],
        );
        $this->db->executeStatement(
            'INSERT INTO project_task (id, title, status, position, project_id) VALUES (UNHEX(\'00000000000000000000000000000002\'), ?, ?, 0, UNHEX(\'00000000000000000000000000000001\'))',
            ['Tâche', 'todo'],
        );
        $this->db->executeStatement(
            'INSERT INTO dining_order (id, establishment_id, reference, table_label, opened_at) VALUES (UNHEX(\'00000000000000000000000000000003\'), ?, ?, ?, NOW())',
            [$establishment, 'ADD-1', 'T1'],
        );
        $this->db->executeStatement(
            'INSERT INTO dining_order_line (id, dining_order_id, establishment_id, course_code, course_rank, label, quantity, unit_amount) VALUES (UNHEX(\'00000000000000000000000000000004\'), UNHEX(\'00000000000000000000000000000003\'), ?, ?, 1, ?, 1, 10.00)',
            [$establishment, 'main', 'Plat'],
        );
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** DDL copiée de `Version20260827150000` et `Version20260901023900`, sans clé étrangère superflue. */
    private function createRemovedTables(): void
    {
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['project_task', 'project_project', 'dining_order_line', 'dining_order'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        $this->db->executeStatement('CREATE TABLE project_project (id BINARY(16) NOT NULL, name VARCHAR(200) NOT NULL, description LONGTEXT DEFAULT NULL, status VARCHAR(20) NOT NULL, start_date DATE DEFAULT NULL, due_date DATE DEFAULT NULL, created_at DATETIME NOT NULL, establishment_id BINARY(16) NOT NULL, owner_id BINARY(16) DEFAULT NULL, INDEX IDX_B9ADDC8B8565851 (establishment_id), INDEX IDX_B9ADDC8B7E3C61F9 (owner_id), INDEX idx_project_establishment_status (establishment_id, status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->db->executeStatement('CREATE TABLE project_task (id BINARY(16) NOT NULL, title VARCHAR(250) NOT NULL, status VARCHAR(20) NOT NULL, due_date DATE DEFAULT NULL, position INT DEFAULT 0 NOT NULL, done_at DATETIME DEFAULT NULL, project_id BINARY(16) NOT NULL, assignee_id BINARY(16) DEFAULT NULL, INDEX IDX_6BEF133D166D1F9C (project_id), INDEX IDX_6BEF133D59EC7D60 (assignee_id), INDEX idx_project_task_project (project_id, status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->db->executeStatement('ALTER TABLE project_task ADD CONSTRAINT FK_6BEF133D166D1F9C FOREIGN KEY (project_id) REFERENCES project_project (id)');
        $this->db->executeStatement('CREATE TABLE dining_order (id BINARY(16) NOT NULL, establishment_id BINARY(16) NOT NULL, reference VARCHAR(32) NOT NULL, table_label VARCHAR(64) NOT NULL, covers INT DEFAULT 1 NOT NULL, status VARCHAR(16) DEFAULT \'open\' NOT NULL, opened_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, settled_at DATETIME DEFAULT NULL, INDEX IDX_DINING_ORDER_ETAB_STATUS (establishment_id, status), INDEX IDX_DINING_ORDER_ETAB_OPENED (establishment_id, opened_at), UNIQUE INDEX UNIQ_DINING_ORDER_ETAB_REFERENCE (establishment_id, reference), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->db->executeStatement('CREATE TABLE dining_order_line (id BINARY(16) NOT NULL, dining_order_id BINARY(16) NOT NULL, establishment_id BINARY(16) NOT NULL, course_code VARCHAR(40) NOT NULL, course_rank INT NOT NULL, label VARCHAR(255) NOT NULL, quantity INT NOT NULL, unit_amount NUMERIC(10, 2) NOT NULL, status VARCHAR(16) DEFAULT \'draft\' NOT NULL, fired_at DATETIME DEFAULT NULL, void_reason VARCHAR(255) DEFAULT NULL, INDEX IDX_DINING_LINE_ORDER (dining_order_id), INDEX IDX_DINING_LINE_ETAB_STATUS (establishment_id, status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->db->executeStatement('ALTER TABLE dining_order_line ADD CONSTRAINT FK_DINING_LINE_ORDER FOREIGN KEY (dining_order_id) REFERENCES dining_order (id) ON DELETE CASCADE');
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }
}
