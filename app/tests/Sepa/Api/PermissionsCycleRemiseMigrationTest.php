<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Tests\Sepa\SepaApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261216092000;
use Psr\Log\NullLogger;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261216092000.php';

/**
 * M3 : les trois permissions du cycle de remise, sans doublon. `valider_remise` va aux porteurs de
 * `generer_remise`, `importer_retours` aux porteurs de `declarer_rejet` ; `confirmer_encaissement` n'est
 * rattachée à aucun rôle (décision de Maxime du 15/12/2026 : séparer qui prépare de qui atteste l'argent).
 * Rejouable, et `down()` retire permissions et rattachements.
 */
final class PermissionsCycleRemiseMigrationTest extends SepaApiTestCase
{
    public function testPoseSansDoublonEtAttribueAuxRolesDeMemeMetierSaufLaConfirmation(): void
    {
        self::bootKernel();
        /** @var Connection $db */
        $db = static::getContainer()->get('doctrine')->getConnection();
        $actions = ['valider_remise', 'confirmer_encaissement', 'importer_retours'];

        $this->jouer('down', $db);
        try {
            foreach ($actions as $action) {
                self::assertSame(0, $this->compter($db, 'SELECT COUNT(*) FROM sec_permission WHERE module = ? AND action = ?', ['sepa', $action]), 'down() retire ' . $action);
            }
            $porteursGenerer = $this->roles($db, 'generer_remise');
            $porteursRejet = $this->roles($db, 'declarer_rejet');
            self::assertNotSame([], $porteursGenerer, 'témoin : un rôle porte sepa.generer_remise');
            self::assertNotSame([], $porteursRejet, 'témoin : un rôle porte sepa.declarer_rejet');

            $this->jouer('up', $db);
            $this->jouer('up', $db); // rejeu : aucun doublon
            foreach ($actions as $action) {
                self::assertSame(1, $this->compter($db, 'SELECT COUNT(*) FROM sec_permission WHERE module = ? AND action = ?', ['sepa', $action]), 'une seule ligne pour ' . $action);
            }
            self::assertSame($porteursGenerer, $this->roles($db, 'valider_remise'));
            self::assertSame([], $this->roles($db, 'confirmer_encaissement'), 'confirmer_encaissement : aucun rôle d\'office');
            self::assertSame($porteursRejet, $this->roles($db, 'importer_retours'));
            self::assertSame(
                0,
                $this->compter($db, 'SELECT COUNT(*) FROM (SELECT role_id, permission_id FROM sec_role_permission GROUP BY role_id, permission_id HAVING COUNT(*) > 1) d', []),
                'aucun rattachement en double',
            );
        } finally {
            // Le harnais ne rejoue pas les fixtures entre deux tests d'un même processus : on laisse l'état « up ».
            $this->jouer('up', $db);
        }
    }

    /** @return list<string> */
    private function roles(Connection $db, string $action): array
    {
        /** @var list<string> $ids */
        $ids = $db->fetchFirstColumn(
            'SELECT LOWER(HEX(rp.role_id)) FROM sec_role_permission rp JOIN sec_permission p ON p.id = rp.permission_id WHERE p.module = ? AND p.action = ? ORDER BY 1',
            ['sepa', $action],
        );

        return $ids;
    }

    /** @param list<string> $params */
    private function compter(Connection $db, string $sql, array $params): int
    {
        return (int) $db->fetchOne($sql, $params);
    }

    private function jouer(string $sens, Connection $db): void
    {
        $migration = new Version20261216092000($db, new NullLogger());
        $migration->{$sens}(new Schema());
        foreach ($migration->getSql() as $requete) {
            $db->executeStatement($requete->getStatement(), $requete->getParameters(), $requete->getTypes());
        }
    }
}
