<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * sepa-raccordement-bancaire, M3 — permissions du cycle de remise (plan étape 6) :
 * `sepa.valider_remise` (valider, annuler, déclarer le dépôt), `sepa.confirmer_encaissement` et
 * `sepa.importer_retours` (étapes 7 et 13, posées ici pour qu'une seule migration touche aux droits).
 *
 * Insertion sans doublon (patron `Version20261108160000`). Attribution comme `Version20261007190000` : les rôles
 * sont LUS en base, pas nommés. Décision de Maxime du 15/12/2026 : `valider_remise` va aux rôles qui portent
 * `sepa.generer_remise` (même métier : l'exploitant qui prépare la remise la valide) ; `importer_retours` aux rôles
 * qui portent `sepa.declarer_rejet` (même métier : appliquer un retour bancaire) ; `confirmer_encaissement`
 * (attester que l'argent est arrivé) n'est rattachée à AUCUN rôle : l'administrateur de l'établissement la donne
 * à qui il veut, pour séparer qui prépare de qui atteste l'encaissement. Les rôles à joker (`sepa.*`, `*.*`) les
 * ont déjà par le joker. Idempotente. Aucune table, aucune colonne.
 */
final class Version20261216092000 extends AbstractMigration
{
    /** @var array<string, ?string> permission posée => permission dont les porteurs la reçoivent (null : aucun rôle) */
    private const PERMISSIONS = [
        'valider_remise' => 'generer_remise',
        'confirmer_encaissement' => null,
        'importer_retours' => 'declarer_rejet',
    ];

    public function getDescription(): string
    {
        return 'sepa-raccordement-bancaire M3 : permissions sepa.valider_remise, sepa.confirmer_encaissement, sepa.importer_retours.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::PERMISSIONS as $action => $comme) {
            $this->addSql(<<<'SQL'
                INSERT INTO sec_permission (id, module, action)
                SELECT UNHEX(REPLACE(UUID(), '-', '')), 'sepa', :action FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM sec_permission WHERE module = 'sepa' AND action = :action)
                SQL, ['action' => $action]);
            if ($comme === null) {
                continue;
            }
            $this->addSql(<<<'SQL'
                INSERT INTO sec_role_permission (role_id, permission_id)
                SELECT rp.role_id, nouvelle.id
                  FROM sec_role_permission rp
                  JOIN sec_permission modele ON modele.id = rp.permission_id AND modele.module = 'sepa' AND modele.action = :comme
                  JOIN sec_permission nouvelle ON nouvelle.module = 'sepa' AND nouvelle.action = :action
                 WHERE NOT EXISTS (SELECT 1 FROM sec_role_permission x WHERE x.role_id = rp.role_id AND x.permission_id = nouvelle.id)
                SQL, ['action' => $action, 'comme' => $comme]);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::PERMISSIONS) as $action) {
            $this->addSql(<<<'SQL'
                DELETE rp FROM sec_role_permission rp
                  JOIN sec_permission p ON p.id = rp.permission_id
                 WHERE p.module = 'sepa' AND p.action = :action
                SQL, ['action' => $action]);
            $this->addSql("DELETE FROM sec_permission WHERE module = 'sepa' AND action = :action", ['action' => $action]);
        }
    }
}
