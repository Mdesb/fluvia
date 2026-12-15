<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * sepa-raccordement-bancaire, M1 — états de remise, de ligne et d'échéance (plan P1, P15).
 *
 * Écrite à la main d'après `doctrine:schema:update --dump-sql` (les seules instructions sur
 * `sepa_remise` et `sepa_ligne_remise` ; les noms de FK et d'index sont ceux que Doctrine attend,
 * pour ne laisser aucune dérive). `sport_echeance_sepa.statut` ne change pas :
 * `VARCHAR(10)` contient `transmise` (9).
 *
 * REPRISE (P15). Avant le raccordement, `transmise` voulait dire « encaissée » : les échéances de
 * ces remises sont déjà `prelevee` et leur encaissement déjà écrit. On les range `confirmee`
 * avec `reprise_historique = 1` (affichées « reprise — non confirmée par la banque »), sans rien
 * rejouer et sans toucher aux compteurs FRST/RCUR. Les remises `SIMULATION-…` en font partie.
 * Les lignes d'une remise reprise sont `confirmee`. Toute ligne qui a un `sepa_rejet` devient
 * `rejetee`, reprise ou non (voulu : le rejet existe) ; `rejetee_le` = la plus ancienne `date_rejet`
 * de la ligne, `confirmee_le` est remis à NULL (une ligne n'est pas à la fois confirmée et rejetée).
 * Aucune valeur utilisateur dans ces requêtes : rien à paramétrer.
 *
 * `down()` rend la base lisible par le code d'avant : les nouveaux statuts de remise reviennent aux
 * anciens (`confirmee` -> `transmise`, `validee` et `echec_envoi` -> `generee`, `annulee` ->
 * `brouillon`), puis il retire colonnes, index et FK ajoutés. Il ne ré-élargit pas `statut` en sens
 * inverse : rétrécir à `VARCHAR(10)` tronquerait `confirmee`/`echec_envoi` (la colonne reste
 * `VARCHAR(20)`, inoffensif). `down()` puis `up()` est rejouable ; effet assumé : une remise
 * réellement confirmée avant le `down()` est reprise comme historique au `up()` suivant.
 *
 * ⚠ `down()` n'est sûr qu'AVANT l'étape 5 du plan (la génération qui cesse de transmettre). Ensuite,
 * une échéance Sport `transmise` peut exister, et l'ancien code lèverait une `ValueError` à sa
 * lecture. Pas de remappage : `a_venir` risquerait un double prélèvement, `prelevee` affirmerait un
 * encaissement que personne n'a vu.
 */
final class Version20261216090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'sepa-raccordement-bancaire M1 : états remise/ligne, colonnes de validation, reprise des remises transmises.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE sepa_ligne_remise ADD statut VARCHAR(12) DEFAULT 'preparee' NOT NULL, ADD confirmee_le DATETIME DEFAULT NULL, ADD rejetee_le DATETIME DEFAULT NULL");
        $this->addSql('CREATE INDEX idx_sepa_ligne_origine_statut ON sepa_ligne_remise (reference_origine, statut)');
        $this->addSql("ALTER TABLE sepa_remise ADD validee_le DATETIME DEFAULT NULL, ADD transmise_le DATETIME DEFAULT NULL, ADD echeance_limite_le DATE DEFAULT NULL, ADD alerte_envoyee_le DATETIME DEFAULT NULL, ADD reprise_historique TINYINT DEFAULT 0 NOT NULL, ADD validee_par_id BINARY(16) DEFAULT NULL, CHANGE statut statut VARCHAR(20) DEFAULT 'brouillon' NOT NULL");
        $this->addSql('ALTER TABLE sepa_remise ADD CONSTRAINT FK_A24E84E0629A7BB2 FOREIGN KEY (validee_par_id) REFERENCES sec_utilisateur (id)');
        $this->addSql('CREATE INDEX IDX_A24E84E0629A7BB2 ON sepa_remise (validee_par_id)');

        // Reprise (P15) : l'ordre compte, les lignes lisent `reprise_historique` posé juste avant.
        $this->addSql("UPDATE sepa_remise SET statut = 'confirmee', reprise_historique = 1 WHERE statut = 'transmise'");
        $this->addSql("UPDATE sepa_ligne_remise l JOIN sepa_remise r ON r.id = l.remise_id SET l.statut = 'confirmee', l.confirmee_le = r.date_creation WHERE r.reprise_historique = 1");
        $this->addSql("UPDATE sepa_ligne_remise l SET l.statut = 'rejetee', l.confirmee_le = NULL, l.rejetee_le = (SELECT MIN(j.date_rejet) FROM sepa_rejet j WHERE j.ligne_id = l.id) WHERE EXISTS (SELECT 1 FROM sepa_rejet j WHERE j.ligne_id = l.id)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE sepa_remise SET statut = 'transmise' WHERE statut = 'confirmee'");
        $this->addSql("UPDATE sepa_remise SET statut = 'generee' WHERE statut IN ('validee', 'echec_envoi')");
        $this->addSql("UPDATE sepa_remise SET statut = 'brouillon' WHERE statut = 'annulee'");
        $this->addSql('ALTER TABLE sepa_remise DROP FOREIGN KEY FK_A24E84E0629A7BB2');
        $this->addSql('DROP INDEX IDX_A24E84E0629A7BB2 ON sepa_remise');
        $this->addSql('ALTER TABLE sepa_remise DROP validee_le, DROP transmise_le, DROP echeance_limite_le, DROP alerte_envoyee_le, DROP reprise_historique, DROP validee_par_id');
        $this->addSql('DROP INDEX idx_sepa_ligne_origine_statut ON sepa_ligne_remise');
        $this->addSql('ALTER TABLE sepa_ligne_remise DROP statut, DROP confirmee_le, DROP rejetee_le');
    }
}
