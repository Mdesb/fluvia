<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #364 (CQ-0) — porteur facultatif d'un droit d'accès : `acces_droit_acces.holder_id` → `crm_client`.
 *
 * Écrite à la main d'après `doctrine:schema:update --dump-sql` (les trois instructions du porteur,
 * rien d'autre : la dérive d'autres tables n'est pas à ramasser ici), horodatée après la dernière
 * migration de `main` (Version20261108190000).
 *
 * Colonne nullable, AUCUNE reprise : les droits existants restent au porteur, comme avant.
 *
 * `down()` retire la clé étrangère, l'index puis la colonne : les liens posés entre-temps sont perdus
 * (les cartes redeviennent « au porteur »), aucune carte n'est supprimée.
 */
final class Version20261129090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#364 : porteur (holder_id, clé étrangère vers crm_client, index) sur acces_droit_acces.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE acces_droit_acces ADD holder_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE acces_droit_acces ADD CONSTRAINT FK_922F8881DEEE62D0 FOREIGN KEY (holder_id) REFERENCES crm_client (id)');
        $this->addSql('CREATE INDEX idx_droit_acces_holder ON acces_droit_acces (holder_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE acces_droit_acces DROP FOREIGN KEY FK_922F8881DEEE62D0');
        $this->addSql('DROP INDEX idx_droit_acces_holder ON acces_droit_acces');
        $this->addSql('ALTER TABLE acces_droit_acces DROP holder_id');
    }
}
