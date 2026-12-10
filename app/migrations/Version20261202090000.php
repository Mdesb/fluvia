<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reprise initiale, type « produits » : `off_produit.import_batch_ref`.
 *
 * Écrite à la main (jamais un diff brut), horodatée en UTC après la dernière migration prévue par #383
 * (Version20261129091000). Le SQL est celui que `doctrine:schema:update --dump-sql` demandait pour ce
 * champ ; la ligne `finance_treasury_cash_alert` qu'il affiche aussi est une dérive antérieure, étrangère
 * à ce lot, et n'est pas reprise ici.
 *
 * Colonne nue (D2), nullable, sans reprise : les produits existants ne viennent d'aucun lot. L'index sert
 * à retrouver les produits d'un lot à l'annulation. `down()` retire index puis colonne : les lots déjà
 * appliqués perdent le lien et ne pourront plus retirer leurs produits (ils restent des brouillons).
 */
final class Version20261202090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reprise produits : off_produit.import_batch_ref (lot qui a créé le produit) + index.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE off_produit ADD import_batch_ref BINARY(16) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_produit_import_batch_ref ON off_produit (import_batch_ref)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_produit_import_batch_ref ON off_produit');
        $this->addSql('ALTER TABLE off_produit DROP import_batch_ref');
    }
}
