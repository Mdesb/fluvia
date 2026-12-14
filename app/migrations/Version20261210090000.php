<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reprise de produits : `import_batch.report` (rapport après application, JSON nullable, même type que
 * `errors` et `warnings`).
 *
 * Écrite à la main, horodatée après Version20261202090000. Le SQL est celui de
 * `doctrine:schema:update --dump-sql` pour ce champ ; la ligne `finance_treasury_cash_alert` qu'il affiche
 * aussi est une dérive antérieure, étrangère à ce lot, non reprise ici.
 */
final class Version20261210090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reprise produits : import_batch.report (code final par ligne, JSON nullable).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_batch ADD report JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_batch DROP report');
    }
}
