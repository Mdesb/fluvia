<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * sepa-raccordement-bancaire, M6 — drapeau de rapprochement sur l'impayé et sur le rejet (étape 10, corrections I-1 et MOYEN-2).
 *
 * Écrite à la main d'après `doctrine:schema:update --dump-sql` : une colonne nullable, aucune reprise, aucune valeur à
 * paramétrer. Posée par la voie de rejet unique quand l'extourne de l'encaissement n'a pas été faite comme prévu.
 */
final class Version20261216095000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'sepa-raccordement-bancaire M6 : recouvrement_incident_impaye.sepa_warning et sepa_rejet.avertissement (drapeaux de rapprochement du rejet).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recouvrement_incident_impaye ADD sepa_warning VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE sepa_rejet ADD avertissement VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sepa_rejet DROP avertissement');
        $this->addSql('ALTER TABLE recouvrement_incident_impaye DROP sepa_warning');
    }
}
