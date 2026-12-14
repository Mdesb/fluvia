<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Import\Entity\ImportedEntityRef;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use Doctrine\DBAL\ParameterType;

/** Rejeu d'un fichier de produits : brouillons mis à jour, le reste intact ou sauté (G-6). */
final class ProductReplayTest extends ProductImportTestCase
{
    /** @return list<array{string, string, string, string}> */
    private function catalogue(): array
    {
        $rows = [];
        foreach ($this->em()->getRepository(Produit::class)->findAll() as $product) {
            $this->em()->refresh($product);
            $rows[] = [$product->getCode(), (string) $product->getLibelle()['fr'], (string) $product->getTypeCode(), $product->getStatut()->value];
        }
        sort($rows);

        return $rows;
    }

    public function testReplayUpdatesDraftsWithoutTouchingTypeCodeOrBatchRef(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot1 = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $before = $this->product('Location casier');
        $code = $before->getCode();
        $origin = (string) $before->getImportBatchRef();
        self::assertSame($lot1['id'], $origin);

        // Libellé changé, type et code « changés » dans le fichier : ils sont ignorés.
        $this->depositAndApply($client, $header, $this->csv([
            'P-1;Entrée adulte;entree_unitaire;;;guichet|en_ligne;;;;;',
            'P-2;Abonnement mensuel;abonnement;;;en_ligne;;;;;annuel',
            'P-3;Carte 10 entrées;carte;;;guichet;;10;11;365;',
            'P-4;Casier renommé;carte;AUTRE-CODE;;borne;;;;;',
        ]), 'rejeu.csv');

        self::assertSame(4, $this->countProducts(), '0 doublon.');
        $after = $this->product('Casier renommé');
        self::assertSame($code, $after->getCode());
        self::assertSame('prestation', $after->getTypeCode());
        self::assertSame($origin, (string) $after->getImportBatchRef());
        self::assertNull($after->getCarte());
        self::assertSame('annuel', $this->product('Abonnement mensuel')->getFormule()?->getPeriodicite()?->value);
    }

    public function testReplayingTheSameFileTwiceGivesTheSameCatalogue(): void
    {
        [$client, $header] = $this->adminSurA();
        $csv = $this->csv($this->fourValidLines());
        $this->depositAndApply($client, $header, $csv);
        $first = $this->catalogue();

        // Même contenu, un octet de plus (une ligne vide) : le hash diffère, le lot est rejoué.
        $this->depositAndApply($client, $header, $csv . "\n", 'rejeu.csv');

        self::assertSame($first, $this->catalogue());
        self::assertSame(4, $this->countTable('import_entity_ref'));
    }

    public function testPublishedProductIsSkippedWithoutErrorAndStaysUnchanged(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $this->em()->getConnection()->executeStatement(
            'UPDATE off_produit SET statut = ? WHERE id = ?',
            ['publie', $this->product('Location casier')->getId()->toBinary()],
            [ParameterType::STRING, ParameterType::BINARY],
        );

        $lines = $this->fourValidLines();
        $lines[3] = 'P-4;Libellé du fichier;prestation;;;borne;;;;;';
        $lot = $this->depositAndApply($client, $header, $this->csv($lines), 'rejeu.csv');

        self::assertSame('Location casier', $this->product('Location casier')->getLibelle()['fr']);
        self::assertSame('applied', $this->batchEntity($lot['id'])->getStatus()->value);
    }

    public function testProductAttachedElsewhereIsSkipped(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $product = $this->product('Location casier');
        $product->addEtablissement($this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_B_NOM]));
        $this->em()->flush();

        $lines = $this->fourValidLines();
        $lines[3] = 'P-4;Libellé du fichier;prestation;;;borne;;;;;';
        $this->depositAndApply($client, $header, $this->csv($lines), 'rejeu.csv');

        self::assertSame('Location casier', $this->product('Location casier')->getLibelle()['fr']);
        self::assertSame(4, $this->countProducts());
    }

    public function testReferenceWhoseProductVanishedRecreatesTheProductAndUpdatesTheReference(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $gone = $this->product('Location casier');
        $goneId = $gone->getId();
        $this->em()->remove($gone);
        $this->em()->flush();
        $this->em()->clear();
        self::assertSame(3, $this->countProducts());

        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()) . "\n", 'rejeu.csv');

        self::assertSame(4, $this->countProducts());
        self::assertSame(4, $this->countTable('import_entity_ref'));
        $new = $this->product('Location casier');
        self::assertFalse($new->getId()->equals($goneId));
        self::assertSame($lot['id'], (string) $new->getImportBatchRef());
        $ref = $this->entite(ImportedEntityRef::class, ['externalRef' => 'P-4']);
        self::assertTrue($ref->getTargetId()->equals($new->getId()));
    }

    public function testRevertingTheReplayLotKeepsTheUpdatesAndOnlyDeletesWhatItCreated(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));

        $lines = $this->fourValidLines();
        $lines[3] = 'P-4;Casier renommé;prestation;;;borne;;;;;';
        $lines[] = 'P-5;Nouveau;prestation;;;borne;;;;;';
        $replay = $this->depositAndApply($client, $header, $this->csv($lines), 'rejeu.csv');
        self::assertSame(5, $this->countProducts());

        $client->request('POST', '/api/imports/' . $replay['id'] . '/annuler', $header);
        self::assertResponseIsSuccessful();

        self::assertSame(4, $this->countProducts());
        self::assertSame('Casier renommé', $this->product('Casier renommé')->getLibelle()['fr'], 'Les mises à jour ne sont pas défaites.');
        self::assertSame(4, $this->countTable('import_entity_ref'));
    }

    public function testEmptyCreditedColumnKeepsTheExistingValueOnReplay(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv(['P-3;Carte;carte;;;;;10;15;30;']));

        $this->depositAndApply($client, $header, $this->csv(['P-3;Carte;carte;;;;;12;;;']), 'rejeu.csv');
        self::assertSame(12, $this->product('Carte')->getCarte()?->getNbPaye());
        self::assertSame(15, $this->product('Carte')->getCarte()?->getNbCredite(), 'Créditées vide : valeur existante conservée.');
        self::assertSame(30, $this->product('Carte')->getCarte()?->getValiditeDuree()?->d);

        // Si la valeur existante passerait sous les payées, elle est relevée (cohérence).
        $this->depositAndApply($client, $header, $this->csv(['P-3;Carte;carte;;;;;20;;;']), 'rejeu2.csv');
        self::assertSame(20, $this->product('Carte')->getCarte()?->getNbCredite());
    }
}
