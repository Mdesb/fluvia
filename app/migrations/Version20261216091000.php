<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * sepa-raccordement-bancaire, M2 — raccordement bancaire par établissement (plan P8, P10).
 *
 * Écrite à la main d'après `doctrine:schema:create --dump-sql` (nom de FK tel que Doctrine
 * l'émet, pour ne laisser aucune dérive). Pas de reprise : l'absence de ligne vaut `files`. Aucune
 * colonne de secret au lot 1 (Stripe, EBICS viendront par colonnes nullables). Aucune valeur
 * utilisateur : rien à paramétrer. `down()` supprime la table (rien d'autre ne la référence).
 */
final class Version20261216091000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'sepa-raccordement-bancaire M2 : table sepa_connector_config (connecteur et calendrier de remise par établissement).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE sepa_connector_config (id BINARY(16) NOT NULL, connector VARCHAR(16) DEFAULT 'files' NOT NULL, collection_day SMALLINT DEFAULT NULL, preparation_lead_days SMALLINT DEFAULT 7 NOT NULL, presentation_deadline_days SMALLINT DEFAULT 2 NOT NULL, updated_at DATETIME NOT NULL, etablissement_id BINARY(16) NOT NULL, UNIQUE INDEX uniq_sepa_connector_etablissement (etablissement_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4");
        $this->addSql('ALTER TABLE sepa_connector_config ADD CONSTRAINT FK_4E8BFE2FF631228 FOREIGN KEY (etablissement_id) REFERENCES org_etablissement (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sepa_connector_config');
    }
}
