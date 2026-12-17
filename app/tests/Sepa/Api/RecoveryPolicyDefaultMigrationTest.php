<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Tests\Sepa\SepaApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261216094000;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261216094000.php';

/**
 * M5 du raccordement bancaire : le défaut du moment de refus d'accès passe à `apres_1er_echec`, SANS réécrire une ligne existante.
 *
 * Le harnais monte le schéma depuis le mapping : un test vert ne dit rien de la migration. On joue donc `down()` (retour à l'ancien
 * défaut de colonne), on pose l'état d'AVANT M5 — une politique laissée au défaut d'alors et une politique réglée explicitement —
 * puis `up()`. Aucune des deux ne doit bouger ; une ligne créée APRÈS prend le nouveau défaut.
 */
final class RecoveryPolicyDefaultMigrationTest extends SepaApiTestCase
{
    public function testLeNouveauDefautNeTouchePasUneLigneExistante(): void
    {
        self::bootKernel();
        /** @var Connection $db */
        $db = static::getContainer()->get('doctrine')->getConnection();
        $etablissements = $db->fetchFirstColumn('SELECT id FROM org_etablissement ORDER BY nom LIMIT 3');
        self::assertGreaterThanOrEqual(3, \count($etablissements), 'témoin : trois établissements de fixtures');
        $db->executeStatement('DELETE FROM recouvrement_politique');

        $this->jouer('down', $db);
        try {
            self::assertStringContainsString('apres_representation_echouee', $this->defautDeColonne($db), 'témoin : down() restaure l\'ancien défaut');
            // Avant M5 : une politique qui a hérité du défaut de colonne (colonne omise), une autre réglée à la main.
            $heritee = $this->politique($db, $etablissements[0], null);
            $explicite = $this->politique($db, $etablissements[1], 'apres_n_representations_echouees');
            self::assertSame('apres_representation_echouee', $db->fetchOne('SELECT moment_refus_acces FROM recouvrement_politique WHERE id = ?', [$heritee]), 'témoin : elle a bien hérité de l\'ancien défaut');

            $this->jouer('up', $db);

            self::assertStringContainsString('apres_1er_echec', $this->defautDeColonne($db));
            self::assertSame('apres_representation_echouee', $db->fetchOne('SELECT moment_refus_acces FROM recouvrement_politique WHERE id = ?', [$heritee]), 'une ligne existante n\'est pas réécrite, même héritée de l\'ancien défaut');
            self::assertSame('apres_n_representations_echouees', $db->fetchOne('SELECT moment_refus_acces FROM recouvrement_politique WHERE id = ?', [$explicite]), 'un réglage explicite est respecté');
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM recouvrement_politique'));

            // Une ligne née APRÈS M5, sans réglage : le nouveau défaut.
            $nouvelle = $this->politique($db, $etablissements[2], null);
            self::assertSame('apres_1er_echec', $db->fetchOne('SELECT moment_refus_acces FROM recouvrement_politique WHERE id = ?', [$nouvelle]));
        } finally {
            if (!str_contains($this->defautDeColonne($db), 'apres_1er_echec')) {
                $this->jouer('up', $db);
            }
        }
    }

    private function defautDeColonne(Connection $db): string
    {
        return (string) $db->fetchOne("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recouvrement_politique' AND COLUMN_NAME = 'moment_refus_acces'");
    }

    /** Insère une politique ; `$moment` nul : la colonne est OMISE (elle prend le défaut de colonne en vigueur). */
    private function politique(Connection $db, string $etablissementId, ?string $moment): string
    {
        $id = Uuid::v4()->toBinary();
        if (null === $moment) {
            $db->executeStatement(
                'INSERT INTO recouvrement_politique (id, nb_representations_max, calendrier_representation_jours, etablissement_id) VALUES (?, 1, ?, ?)',
                [$id, '[5]', $etablissementId],
            );
        } else {
            $db->executeStatement(
                'INSERT INTO recouvrement_politique (id, nb_representations_max, calendrier_representation_jours, moment_refus_acces, etablissement_id) VALUES (?, 1, ?, ?, ?)',
                [$id, '[5]', $moment, $etablissementId],
            );
        }

        return $id;
    }

    private function jouer(string $sens, Connection $db): void
    {
        $migration = new Version20261216094000($db, new NullLogger());
        $migration->{$sens}(new Schema());
        foreach ($migration->getSql() as $requete) {
            $db->executeStatement($requete->getStatement(), $requete->getParameters(), $requete->getTypes());
        }
    }
}
