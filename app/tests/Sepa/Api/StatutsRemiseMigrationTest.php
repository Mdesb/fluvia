<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Tests\Sepa\SepaApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261216090000;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261216090000.php';

/**
 * M1 du raccordement bancaire : la reprise des remises `transmise` (P15), jouée sur des lignes réelles.
 *
 * Le harnais monte le schéma depuis le mapping : un test vert ne dit rien de la migration. On joue
 * donc `down()` (les colonnes disparaissent), on pose l'état d'AVANT le raccordement — une remise
 * `transmise` sérieuse, une `SIMULATION-`, deux lignes dont une rejetée, et une remise `generee`
 * témoin — puis `up()`. Seules les remises `transmise` doivent bouger.
 */
final class StatutsRemiseMigrationTest extends SepaApiTestCase
{
    public function testReprendLesRemisesTransmisesEtLaisseLeResteEnPlace(): void
    {
        self::bootKernel();
        /** @var Connection $db */
        $db = static::getContainer()->get('doctrine')->getConnection();

        // Le harnais ne remet pas la STRUCTURE à plat entre deux tests (schéma construit une fois par
        // processus, puis TRUNCATE) : si une assertion tombe entre `down()` et `up()`, les colonnes
        // resteraient absentes pour tous les tests suivants. D'où le `finally`.
        $this->jouer('down', $db);
        try {
            self::assertFalse($db->fetchAssociative("SHOW COLUMNS FROM sepa_remise LIKE 'reprise_historique'"), 'down() retire les colonnes.');
            self::assertFalse($db->fetchAssociative("SHOW COLUMNS FROM sepa_ligne_remise LIKE 'statut'"));

            $etab = $db->fetchOne('SELECT etablissement_id FROM sepa_remise LIMIT 1');
            $mandat = $db->fetchOne('SELECT id FROM sepa_mandat LIMIT 1');
            self::assertNotFalse($etab, 'Il faut une remise de fixtures pour connaître un établissement.');
            self::assertNotFalse($mandat);

            $reelle = $this->remise($db, $etab, 'transmise', 'REEL-0001', 'MSG-REEL');
            $simulee = $this->remise($db, $etab, 'transmise', 'SIMULATION-0001', 'MSG-SIM');
            $temoin = $this->remise($db, $etab, 'generee', null, 'MSG-TEMOIN');
            $acceptee = $this->ligne($db, $reelle, $mandat, 'E2E-OK');
            $rejetee = $this->ligne($db, $reelle, $mandat, 'E2E-KO');
            $simulee1 = $this->ligne($db, $simulee, $mandat, 'E2E-SIM');
            $ligneTemoin = $this->ligne($db, $temoin, $mandat, 'E2E-TEMOIN');
            $db->executeStatement(
                'INSERT INTO sepa_rejet (id, end_to_end_id, mndt_id, code_motif, libelle_motif, date_rejet, date_saisie, ligne_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [Uuid::v4()->toBinary(), 'E2E-KO', 'RUM', 'AM04', 'Fonds insuffisants', '2026-01-20', '2026-01-21 10:00:00', $rejetee],
            );
            $db->executeStatement(
                'INSERT INTO sepa_rejet (id, end_to_end_id, mndt_id, code_motif, libelle_motif, date_rejet, date_saisie, ligne_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [Uuid::v4()->toBinary(), 'E2E-KO', 'RUM', 'AM04', 'Fonds insuffisants', '2026-01-15', '2026-01-21 10:00:00', $rejetee],
            );
            $this->echeance($db, 'prelevee');
            $this->echeance($db, 'a_venir');
            $total = (int) $db->fetchOne('SELECT COUNT(*) FROM sepa_ligne_remise');
            $echeances = $db->fetchAllAssociative('SELECT id, statut FROM sport_echeance_sepa ORDER BY id');
            self::assertCount(2, $echeances, 'Témoin positif : des échéances existent avant up().');

            $this->jouer('up', $db);
            $this->verifierEtat($db, $reelle, $simulee, $temoin, $acceptee, $rejetee, $simulee1, $ligneTemoin, $total);
            self::assertSame($echeances, $db->fetchAllAssociative('SELECT id, statut FROM sport_echeance_sepa ORDER BY id'), 'Aucune échéance ne bouge.');

            // down() : les statuts reviennent à ce que l'ancien code sait lire.
            $db->executeStatement("UPDATE sepa_remise SET statut = 'validee' WHERE id = ?", [$temoin]);
            $annulee = $this->remise($db, $etab, 'annulee', null, 'MSG-ANNULEE');
            $echec = $this->remise($db, $etab, 'echec_envoi', null, 'MSG-ECHEC');
            $this->jouer('down', $db);
            self::assertSame('transmise', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$reelle]), 'confirmee -> transmise');
            self::assertSame('generee', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$temoin]), 'validee -> generee');
            self::assertSame('generee', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$echec]), 'echec_envoi -> generee');
            self::assertSame('brouillon', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [$annulee]), 'annulee -> brouillon');
            $db->executeStatement("UPDATE sepa_remise SET statut = 'generee' WHERE id = ?", [$temoin]);
            $db->executeStatement('DELETE FROM sepa_remise WHERE id IN (?, ?)', [$annulee, $echec]);

            $this->jouer('up', $db);
            $this->verifierEtat($db, $reelle, $simulee, $temoin, $acceptee, $rejetee, $simulee1, $ligneTemoin, $total);

            $colonne = $db->fetchAssociative("SHOW COLUMNS FROM sepa_remise LIKE 'statut'");
            self::assertIsArray($colonne);
            self::assertSame('varchar(20)', strtolower((string) $colonne['Type']));
            self::assertSame('brouillon', $colonne['Default']);
        } finally {
            if (false === $db->fetchAssociative("SHOW COLUMNS FROM sepa_remise LIKE 'reprise_historique'")) {
                $this->jouer('up', $db);
            }
        }
    }

    private function echeance(Connection $db, string $statut): void
    {
        $db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $db->executeStatement(
                'INSERT INTO sport_echeance_sepa (id, date_programmee, montant_centimes, statut, abonnement_id) VALUES (?, ?, 1000, ?, ?)',
                [Uuid::v4()->toBinary(), '2026-01-15', $statut, Uuid::v4()->toBinary()],
            );
        } finally {
            $db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function verifierEtat(Connection $db, string $reelle, string $simulee, string $temoin, string $acceptee, string $rejetee, string $simulee1, string $ligneTemoin, int $total): void
    {
        foreach ([$reelle, $simulee] as $id) {
            $r = $db->fetchAssociative('SELECT statut, reprise_historique FROM sepa_remise WHERE id = ?', [$id]);
            self::assertSame(['statut' => 'confirmee', 'reprise_historique' => 1], ['statut' => $r['statut'], 'reprise_historique' => (int) $r['reprise_historique']]);
        }
        $t = $db->fetchAssociative('SELECT statut, reprise_historique FROM sepa_remise WHERE id = ?', [$temoin]);
        self::assertSame(['generee', 0], [$t['statut'], (int) $t['reprise_historique']], 'Une remise non transmise ne bouge pas.');

        self::assertSame('confirmee', $db->fetchOne('SELECT statut FROM sepa_ligne_remise WHERE id = ?', [$acceptee]));
        self::assertNotNull($db->fetchOne('SELECT confirmee_le FROM sepa_ligne_remise WHERE id = ?', [$acceptee]));
        self::assertSame('rejetee', $db->fetchOne('SELECT statut FROM sepa_ligne_remise WHERE id = ?', [$rejetee]));
        self::assertStringStartsWith('2026-01-15', (string) $db->fetchOne('SELECT rejetee_le FROM sepa_ligne_remise WHERE id = ?', [$rejetee]), 'La plus ancienne date de rejet.');
        self::assertNull($db->fetchOne('SELECT confirmee_le FROM sepa_ligne_remise WHERE id = ?', [$rejetee]), 'Une ligne rejetée n\'est plus confirmée.');
        self::assertSame('confirmee', $db->fetchOne('SELECT statut FROM sepa_ligne_remise WHERE id = ?', [$simulee1]));
        self::assertSame('preparee', $db->fetchOne('SELECT statut FROM sepa_ligne_remise WHERE id = ?', [$ligneTemoin]));
        self::assertNull($db->fetchOne('SELECT confirmee_le FROM sepa_ligne_remise WHERE id = ?', [$ligneTemoin]));
        self::assertSame($total, (int) $db->fetchOne('SELECT COUNT(*) FROM sepa_ligne_remise'), 'Aucune ligne créée ni perdue.');
    }

    private function remise(Connection $db, string $etab, string $statut, ?string $reference, string $messageId): string
    {
        $id = Uuid::v4()->toBinary();
        $db->executeStatement(
            'INSERT INTO sepa_remise (id, message_id, date_creation, date_collecte, nb_txs, ctrl_sum_centimes, statut, reference_transmission, nb_exclues, etablissement_id) VALUES (?, ?, ?, ?, 2, 2000, ?, ?, 0, ?)',
            [$id, $messageId, '2026-01-10 08:00:00', '2026-01-15', $statut, $reference, $etab],
        );

        return $id;
    }

    private function ligne(Connection $db, string $remise, string $mandat, string $endToEnd): string
    {
        $id = Uuid::v4()->toBinary();
        $db->executeStatement(
            'INSERT INTO sepa_ligne_remise (id, remise_id, mandat_id, seq_tp, montant_centimes, end_to_end_id, libelle, reference_origine) VALUES (?, ?, ?, ?, 1000, ?, ?, ?)',
            [$id, $remise, $mandat, 'RCUR', $endToEnd, 'Test', 'orig-' . $endToEnd],
        );

        return $id;
    }

    private function jouer(string $sens, Connection $db): void
    {
        $migration = new Version20261216090000($db, new NullLogger());
        $migration->{$sens}(new Schema());
        foreach ($migration->getSql() as $requete) {
            $db->executeStatement($requete->getStatement(), $requete->getParameters(), $requete->getTypes());
        }
    }
}
