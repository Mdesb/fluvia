<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * sepa-raccordement-bancaire, M5 — nouveau défaut du moment de refus d'accès (étape 10, plan P5).
 *
 * Écrite à la main d'après `doctrine:schema:update --dump-sql` : une seule instruction, le DEFAULT de
 * `recouvrement_politique.moment_refus_acces` passe de `apres_representation_echouee` à `apres_1er_echec`.
 *
 * ⚠ LE DÉFAUT DE COLONNE NE VAUT QUE POUR UNE LIGNE FUTURE. Aucune ligne existante n'est réécrite : un
 * établissement qui a déjà un réglage (explicite ou hérité de l'ancien défaut) le GARDE. Il n'y a volontairement
 * aucun `UPDATE` : réécrire le réglage d'un exploitant à sa place changerait qui perd l'accès, et quand, sans qu'il l'ait
 * décidé. Un établissement sans ligne (le repli de `MoteurRecouvrementHandler` instancie l'entité) prend le nouveau défaut.
 */
final class Version20261216094000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'sepa-raccordement-bancaire M5 : défaut de recouvrement_politique.moment_refus_acces = apres_1er_echec (aucune ligne existante modifiée).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE recouvrement_politique CHANGE moment_refus_acces moment_refus_acces VARCHAR(32) DEFAULT 'apres_1er_echec' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE recouvrement_politique CHANGE moment_refus_acces moment_refus_acces VARCHAR(32) DEFAULT 'apres_representation_echouee' NOT NULL");
    }
}
