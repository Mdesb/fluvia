<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #364 (CQ-0) — avertissements d'un lot d'import : `import_batch.warnings`, même type que `errors`.
 *
 * Écrite à la main d'après `doctrine:schema:update --dump-sql` (cette seule instruction). Colonne
 * nullable : les lots existants n'ont aucun avertissement.
 *
 * `down()` retire la colonne : les avertissements déjà stockés sont perdus, aucun lot ne change.
 */
final class Version20261129091000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#364 : import_batch.warnings (avertissements de ligne, JSON nullable).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_batch ADD warnings JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_batch DROP warnings');
    }
}
