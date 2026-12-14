<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RETRAIT DÉFINITIF DES MODULES PROJECT, LODGING ET DINING : PURGE DES DONNÉES, PUIS DES TABLES.
 *
 * Décision de Maxime du 14/12/2026 (le numéro de décision est consigné dans `COORDINATION/DECISIONS.md`,
 * pas ici : une migration commitée ne se réédite pas). Les trois modules ne seront jamais vendus ; leur
 * code, leurs tables, leurs permissions et leurs activités disparaissent. Les données ne sont PAS
 * archivées : la seule trace est la sauvegarde habituelle.
 *
 * @drop-voulu : `project_project`, `project_task`, `dining_order` et `dining_order_line` appartiennent à
 * trois modules retirés du produit (spec retrait-project-lodging-dining, G-5). Aucune table d'un autre
 * module n'y pointe (aucune clé étrangère entrante hors de ces quatre tables) ; les lignes de données
 * qui les citaient sont purgées dans la même migration, avant le DROP.
 *
 * ── POURQUOI LA PURGE PASSE AVANT LE CODE ET AVANT LE DROP ─────────────────────────────────────
 *
 * Retirer un cas d'enum tant qu'une ligne le cite casse l'exécution, et pas toujours bruyamment :
 *
 *  - `website_trade_activity.activity` est mappée en enum : une ligne `lodging` ou `dining` lèverait
 *    une `ValueError` au chargement d'un métier (éditeur, site public) ;
 *  - `fonctionnalite_etablissement`, `subscription_item` et `subscription_plan.included_capabilities`
 *    alimentent `ProvisioningService` : `Fonctionnalites::definir()` lève pour un code inconnu, donc
 *    le provisionnement d'un abonnement qui porterait l'un des trois codes échouerait ;
 *  - `subscription_plan_option` et `subscription_item` : une option dont le code n'existe plus au
 *    catalogue n'est plus reconnue « non vendable » (`trouve()` rend null, et `null === false` est
 *    faux) : elle redeviendrait vendable et facturable.
 *
 * ── ORDRE ET REJEU ─────────────────────────────────────────────────────────────────────────────
 *
 * Données d'abord, tables à la fin. Le DDL de MariaDB n'est pas transactionnel : si une instruction
 * échoue, celles qui précèdent sont déjà appliquées. Chacune est donc rejouable sans effet (`DELETE`
 * sur zéro ligne, réécriture JSON qui ne retouche que les plans encore concernés, `DROP TABLE IF
 * EXISTS`) : relancer `migrate` après correction termine le travail.
 *
 * Aucune classe de l'application n'est importée : SQL et connexion seulement, pour que la migration
 * tienne quel que soit l'état du code au moment où elle tourne.
 *
 * Toute valeur passe en paramètre ; les seuls fragments assemblés sont des listes de `?` dont la
 * longueur vient des constantes ci-dessous.
 */
final class Version20261214100000 extends AbstractMigration
{
    /** Capacités retirées du catalogue. */
    private const REMOVED_CAPABILITIES = ['project', 'lodging', 'dining'];

    /** Activités d'établissement retirées (`EstablishmentActivity`). */
    private const REMOVED_ACTIVITIES = ['lodging', 'dining'];

    /** Modules de permission retirés (`project` n'en avait aucune : il s'appuie sur le cœur). */
    private const REMOVED_PERMISSION_MODULES = ['lodging', 'dining'];

    public function getDescription(): string
    {
        return 'Retrait de Project, Lodging et Dining : purge des activations, options, items, plans, activités et permissions, puis DROP des quatre tables.';
    }

    public function up(Schema $schema): void
    {
        $capabilities = self::REMOVED_CAPABILITIES;
        $in = $this->placeholders($capabilities);

        // 1. Activations par établissement.
        $this->addSql('DELETE FROM fonctionnalite_etablissement WHERE capacite_code IN (' . $in . ')', $capabilities);

        // 2. Options vendables, 3. lignes d'abonnement (prix figés : perdus, voulu).
        $this->addSql('DELETE FROM subscription_plan_option WHERE capability IN (' . $in . ')', $capabilities);
        $this->addSql('DELETE FROM subscription_item WHERE capability IN (' . $in . ')', $capabilities);

        // 4. Capacités incluses dans les formules : réécriture en PHP, un UPDATE par plan touché.
        // Un plan non concerné n'est pas écrit (octet pour octet inchangé), un plan vidé garde `[]`
        // (colonne NOT NULL). Le doublon éventuel d'un code conservé n'est pas touché.
        foreach ($this->connection->fetchAllAssociative('SELECT LOWER(HEX(id)) AS id, included_capabilities FROM subscription_plan') as $plan) {
            $codes = json_decode((string) $plan['included_capabilities'], true);
            if (!\is_array($codes)) {
                continue;
            }
            $rest = array_values(array_filter(
                $codes,
                // Même tolérance que la collation des DELETE : casse et espaces de bord ignorés.
                static fn (mixed $code): bool => !\is_string($code) || !\in_array(strtolower(trim($code)), self::REMOVED_CAPABILITIES, true),
            ));
            if (\count($rest) === \count($codes)) {
                continue;
            }
            $this->addSql(
                'UPDATE subscription_plan SET included_capabilities = ? WHERE id = UNHEX(?)',
                [json_encode($rest, JSON_THROW_ON_ERROR), $plan['id']],
            );
        }

        // 5. Activités des métiers (un métier peut rester sans activité : accepté).
        $this->addSql(
            'DELETE FROM website_trade_activity WHERE activity IN (' . $this->placeholders(self::REMOVED_ACTIVITIES) . ')',
            self::REMOVED_ACTIVITIES,
        );

        // 6. Permissions : attributions aux rôles d'abord, puis les permissions.
        $modules = self::REMOVED_PERMISSION_MODULES;
        $this->addSql(
            'DELETE rp FROM sec_role_permission rp '
            . 'INNER JOIN sec_permission p ON p.id = rp.permission_id '
            . 'WHERE p.module IN (' . $this->placeholders($modules) . ')',
            $modules,
        );
        $this->addSql('DELETE FROM sec_permission WHERE module IN (' . $this->placeholders($modules) . ')', $modules);

        // 7. Tables : les enfants avant les parents (clés étrangères).
        $this->addSql('DROP TABLE IF EXISTS project_task');
        $this->addSql('DROP TABLE IF EXISTS project_project');
        $this->addSql('DROP TABLE IF EXISTS dining_order_line');
        $this->addSql('DROP TABLE IF EXISTS dining_order');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Les données de Project, Lodging et Dining ont été supprimées sans archive (décision du 14/12/2026) : elles ne se reconstruisent pas. Restaurer la sauvegarde d\'avant le déploiement.',
        );
    }

    /**
     * @param list<string> $values
     */
    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, \count($values), '?'));
    }
}
