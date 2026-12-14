<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Import\Enum\ImportType;
use App\Import\Service\ProductRowImporter;
use App\Import\Service\RowImporterRegistry;
use App\Offre\Entity\Produit;
use App\Offre\Entity\TypeProduit;
use App\Offre\Enum\StatutProduit;
use App\Organisation\Entity\Etablissement;
use App\Organisation\Entity\Groupe;
use App\Organisation\Entity\Region;

/** `products` : valider sans écrire, appliquer, cloisonnement, code, catégorie (G-1 à G-5). */
final class ProductImportTest extends ProductImportTestCase
{
    public function testTypeValueIsFixedAndRegistryResolvesTheImporter(): void
    {
        self::assertSame('products', ImportType::Products->value);

        $registry = static::getContainer()->get(RowImporterRegistry::class);
        self::assertInstanceOf(ProductRowImporter::class, $registry->forType(ImportType::Products));
    }

    public function testFourRowsCreateFourDraftsWithCardAndFormula(): void
    {
        [$client, $header] = $this->adminSurA();

        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));

        self::assertSame(4, $this->countProducts());
        self::assertSame(1, $this->countTable('off_carte_multi_entrees'));
        self::assertSame(1, $this->countTable('off_formule'));
        foreach ($this->em()->getRepository(Produit::class)->findAll() as $product) {
            self::assertSame(StatutProduit::Brouillon, $product->getStatut());
            self::assertNotNull($product->getImportBatchRef());
            self::assertStringStartsWith('PRD-', $product->getCode());
        }

        $card = $this->product('Carte 10 entrées')->getCarte();
        self::assertSame(10, $card?->getNbPaye());
        self::assertSame(11, $card?->getNbCredite());
        self::assertSame(365, $card?->getValiditeDuree()?->d);
        self::assertSame('mensuel', $this->product('Abonnement mensuel')->getFormule()?->getPeriodicite()?->value);
        self::assertNull($this->product('Entrée adulte')->getCarte());
        self::assertSame(['guichet', 'en_ligne'], $this->product('Entrée adulte')->getCanaux());
    }

    public function testOneInvalidRowRejectsEverythingAndWritesNothing(): void
    {
        [$client, $header] = $this->adminSurA();
        $lines = $this->fourValidLines();
        $lines[2] = 'P-3;Carte;carte;;;guichet;;0;;;';

        $batch = $this->deposit($client, $header, $this->csv($lines));

        self::assertSame('rejected', $batch['status']);
        self::assertArrayHasKey('4', $batch['errors']);
        self::assertCount(1, $batch['errors']);
        self::assertSame(0, $this->countProducts());
        self::assertSame(0, $this->countTable('import_entity_ref'));
    }

    public function testUnknownTypeBadPeriodicityAndCardColumnsOnWrongTypeNameEachLine(): void
    {
        [$client, $header] = $this->adminSurA();
        $batch = $this->deposit($client, $header, $this->csv([
            'P-1;A;inconnu;;;;;;;;',
            'P-2;B;abonnement;;;;;;;;trimestriel',
            'P-3;C;ENTREE_UNITAIRE;;;;;5;;;',
            'P-4;D;prestation;;;;;;;;annuel',
        ]));

        self::assertSame('rejected', $batch['status']);
        self::assertSame(['2', '3', '4', '5'], array_map('strval', array_keys($batch['errors'])));
        self::assertStringContainsString('prestation', $batch['errors'][2]);
        self::assertStringContainsString('periodicite', $batch['errors'][3]);
        // Le message cite le type en base, pas la saisie en majuscules.
        self::assertStringContainsString('« entree_unitaire »', $batch['errors'][4]);
        self::assertStringContainsString('formule', $batch['errors'][5]);
        self::assertSame(0, $this->countProducts());
    }

    public function testEstablishmentColumnOfTheFileIsIgnoredAndProductIsAttachedToTheLotOnly(): void
    {
        [$client, $header, $idA] = $this->adminSurA();
        $idB = $this->idEtablissement(SocleFixtures::ETAB_B_NOM);

        $this->depositAndApply($client, $header, $this->csv(
            ["P-1;Entrée;entree_unitaire;;;guichet;;;;;;{$idB};B"],
            self::HEADER . ';etablissement;etablissementId',
        ));

        $product = $this->product('Entrée');
        self::assertCount(1, $product->getEtablissements());
        self::assertSame($idA, (string) $product->getEtablissements()->first()->getId());
        self::assertSame(StatutProduit::Brouillon, $product->getStatut());

        // Témoin positif : l'établissement du lot voit son produit ; la même requête depuis B n'en voit aucun.
        $fromA = $client->request('GET', '/api/produits', $header + ['query' => ['itemsPerPage' => 200]])->toArray();
        self::assertArrayHasKey('member', $fromA);
        self::assertCount(1, $fromA['member']);

        [$clientB, $headerB] = $this->adminSurB();
        $fromB = $clientB->request('GET', '/api/produits', $headerB + ['query' => ['itemsPerPage' => 200]])->toArray();
        self::assertArrayHasKey('member', $fromB);
        self::assertCount(0, $fromB['member']);
    }

    public function testProductOfAnotherGroupIsNeverAttachedToTheLot(): void
    {
        [$client, $header, $idA] = $this->adminSurA();
        // L'autre groupe existe AVANT l'application : le test peut échouer si le produit fuit vers lui.
        $group = (new Groupe())->setNom('Autre groupe');
        $region = (new Region())->setNom('Autre région')->setGroupe($group);
        $other = (new Etablissement())->setNom('Site autre groupe')->setRegion($region)->setActif(true);
        $this->em()->persist($group);
        $this->em()->persist($region);
        $this->em()->persist($other);
        $this->em()->flush();

        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));

        $binaryA = \Symfony\Component\Uid\Uuid::fromString($idA)->toBinary();
        $connection = $this->em()->getConnection();
        $own = $connection->fetchOne('SELECT COUNT(*) FROM off_produit_etablissement WHERE etablissement_id = ?', [$binaryA], [\Doctrine\DBAL\ParameterType::BINARY]);
        $elsewhere = $connection->fetchOne('SELECT COUNT(*) FROM off_produit_etablissement WHERE etablissement_id <> ?', [$binaryA], [\Doctrine\DBAL\ParameterType::BINARY]);
        self::assertSame(4, (int) $own, 'Témoin positif : les 4 produits sont rattachés à A.');
        self::assertSame(0, (int) $elsewhere);
    }

    public function testAccountingCategoryRules(): void
    {
        [$client, $header] = $this->adminSurA();
        $base = $this->category('Billetterie', null);
        $this->category('Locale A', SocleFixtures::ETAB_A_NOM);
        $this->category('Locale B', SocleFixtures::ETAB_B_NOM);
        $this->category('Doublon', null);
        $this->category('Doublon', SocleFixtures::ETAB_A_NOM);

        $rejected = $this->deposit($client, $header, $this->csv([
            'P-1;A;prestation;;Introuvable;;;;;;',
            'P-2;B;prestation;;Locale B;;;;;;',
            'P-3;C;prestation;;Doublon;;;;;;',
        ]));
        self::assertSame('rejected', $rejected['status']);
        self::assertSame(['2', '3', '4'], array_map('strval', array_keys($rejected['errors'])));
        self::assertStringContainsString('« Locale B »', $rejected['errors'][3]);
        // Message neutre : la ligne et le libellé, rien du socle ni d'un autre site.
        self::assertSame('ligne 4 : categorieComptable « Doublon » est ambiguë.', $rejected['errors'][4]);
        self::assertSame(0, $this->countProducts());

        $this->depositAndApply($client, $header, $this->csv([
            'P-1;A;prestation;;Billetterie;;;;;;',
            'P-2;B;prestation;;Locale A;;;;;;',
            'P-3;C;prestation;;;;;;;;',
        ]), 'ok.csv');
        self::assertSame($base->getId()->toRfc4122(), $this->product('A')->getCategorieParAxe(\App\Offre\Enum\AxeCategorie::Comptable)?->getId()->toRfc4122());
        self::assertNotNull($this->product('B')->getCategorieParAxe(\App\Offre\Enum\AxeCategorie::Comptable));
        self::assertNull($this->product('C')->getCategorieParAxe(\App\Offre\Enum\AxeCategorie::Comptable), 'Pas de catégorie par défaut du type (G-3).');
    }

    public function testCodeTakenByAnotherGroupIsUnavailableWithoutLeak(): void
    {
        [$client, $header] = $this->adminSurA();
        $group = (new Groupe())->setNom('Groupe Secret');
        $region = (new Region())->setNom('Région')->setGroupe($group);
        $site = (new Etablissement())->setNom('Site Secret')->setRegion($region)->setActif(true);
        $type = $this->entite(TypeProduit::class, ['code' => 'prestation']);
        $foreign = (new Produit())->setCode('PRIS-1')->setLibelle(['fr' => 'Produit Secret'])->setType($type);
        $foreign->addEtablissement($site);
        foreach ([$group, $region, $site, $foreign] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $batch = $this->deposit($client, $header, $this->csv(['P-1;A;prestation;pris-1;;;;;;;']));

        self::assertSame('rejected', $batch['status']);
        $message = $batch['errors'][2];
        self::assertStringContainsString('indisponible', $message);
        foreach (['Secret', 'Région', 'groupe'] as $leak) {
            self::assertStringNotContainsStringIgnoringCase($leak, $message);
        }
    }

    public function testProvidedCodeIsKeptAndDuplicatesAreRefusedIgnoringCase(): void
    {
        [$client, $header] = $this->adminSurA();

        $dupCode = $this->deposit($client, $header, $this->csv(['P-1;A;prestation;ABC;;;;;;;', 'P-2;B;prestation;abc;;;;;;;']));
        self::assertSame('rejected', $dupCode['status']);
        self::assertCount(2, $dupCode['errors']);

        $dupRef = $this->deposit($client, $header, $this->csv(['EXT-1;A;prestation;;;;;;;;', 'ext-1;B;prestation;;;;;;;;']), 'b.csv');
        self::assertSame('rejected', $dupRef['status']);
        self::assertCount(2, $dupRef['errors']);

        $this->depositAndApply($client, $header, $this->csv(['P-1;A;prestation;MON-CODE;;;;;;;']), 'c.csv');
        self::assertSame('MON-CODE', $this->product('A')->getCode());
    }

    public function testGeneratedCodesNeverCollideAcrossTwoLots(): void
    {
        [$client, $header] = $this->adminSurA();
        foreach (['a', 'b'] as $prefix) {
            $lines = [];
            for ($i = 1; $i <= 200; ++$i) {
                $lines[] = sprintf('%s-%d;Produit %s %d;prestation;;;;;;;;', $prefix, $i, $prefix, $i);
            }
            $this->depositAndApply($client, $header, $this->csv($lines), $prefix . '.csv');
        }

        self::assertSame(400, $this->countProducts());
        self::assertSame(400, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(DISTINCT code) FROM off_produit'));
    }

    public function testMoreThanFiveThousandRowsAreRefusedWithOneBatchError(): void
    {
        [$client, $header] = $this->adminSurA();
        $lines = [];
        for ($i = 1; $i <= 5001; ++$i) {
            $lines[] = "R-{$i};P{$i};prestation;;;;;;;;";
        }

        $batch = $this->deposit($client, $header, $this->csv($lines));

        self::assertSame('rejected', $batch['status']);
        self::assertSame(['0'], array_map('strval', array_keys($batch['errors'])));
        self::assertStringContainsString('5000', $batch['errors'][0]);
    }

    public function testDuplicateExternalRefOrCodeIgnoringAccentsIsRefused(): void
    {
        [$client, $header] = $this->adminSurA();

        $refs = $this->deposit($client, $header, $this->csv(['Cafe;A;prestation;;;;;;;;', 'Café;B;prestation;;;;;;;;']));
        self::assertSame('rejected', $refs['status']);
        self::assertCount(2, $refs['errors']);
    }

    public function testCardColumnsOnARealNonCardTypeAreRefusedWhateverTheFileSays(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv(['P-1;Casier;prestation;;;;;;;;']));

        // Le fichier prétend « carte » avec des entrées ; le produit réel est une prestation.
        $batch = $this->deposit($client, $header, $this->csv(['P-1;Casier;carte;;;;;10;;;']), 'rejeu.csv');

        self::assertSame('rejected', $batch['status']);
        self::assertStringContainsString('« prestation »', $batch['errors'][2]);
    }

    public function testCardColumnsOnARealCardTypeAreAcceptedWhateverTheFileSays(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv(['P-1;Carte;carte;;;;;10;;30;']));

        $this->depositAndApply($client, $header, $this->csv(['P-1;Carte;prestation;;;;;20;25;;']), 'rejeu.csv');

        $card = $this->product('Carte')->getCarte();
        self::assertSame(20, $card?->getNbPaye());
        self::assertSame(25, $card?->getNbCredite());
        self::assertSame('carte', $this->product('Carte')->getTypeCode());
    }
}
