<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit;

use App\Import\Dto\ParsedImportRow;
use App\Import\Dto\ProductRowData;
use App\Import\Service\ProductRowReader;
use App\Offre\Enum\Canal;
use App\Offre\Enum\PeriodiciteFormule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductRowReaderTest extends TestCase
{
    /** @param array<string,string> $columns */
    private function read(array $columns, int $line = 7): ProductRowData|string
    {
        $base = ['externalref' => 'P1', 'libelle' => 'Entrée', 'type' => 'entree_unitaire'];

        return (new ProductRowReader())->read(new ParsedImportRow($line, $columns + $base));
    }

    public function testHealthyFullRow(): void
    {
        $data = $this->read([
            'code' => ' C-1 ', 'categoriecomptable' => 'Billetterie', 'canaux' => 'guichet|en_ligne|guichet',
            'description' => 'Texte', 'entreespayees' => '10', 'entreescreditees' => '11', 'validitejours' => '365',
            'periodicite' => 'mensuel',
        ]);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertSame(7, $data->lineNumber);
        self::assertSame('P1', $data->externalRef);
        self::assertSame('C-1', $data->code);
        self::assertSame('Billetterie', $data->accountingCategoryLabel);
        self::assertSame([Canal::Guichet, Canal::EnLigne], $data->channels);
        self::assertSame(10, $data->paidEntries);
        self::assertSame(11, $data->creditedEntries);
        self::assertSame(365, $data->validityDays);
        self::assertSame(PeriodiciteFormule::Mensuel, $data->periodicity);
        self::assertTrue($data->hasCardData());
    }

    public function testMinimalRowHasNullsAndNoChannels(): void
    {
        $data = $this->read([]);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertNull($data->code);
        self::assertNull($data->accountingCategoryLabel);
        self::assertSame([], $data->channels);
        self::assertNull($data->paidEntries);
        self::assertNull($data->periodicity);
        self::assertFalse($data->hasCardData());
    }

    public function testEmptyCreditedStaysNullForTheAssemblerToDecide(): void
    {
        $data = $this->read(['entreespayees' => '5']);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertNull($data->creditedEntries);
        self::assertNull($data->validityDays);
    }

    public function testBorneAndAnnuelAccepted(): void
    {
        $data = $this->read(['canaux' => 'borne', 'periodicite' => 'annuel']);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertSame([Canal::Borne], $data->channels);
        self::assertSame(PeriodiciteFormule::Annuel, $data->periodicity);
    }

    /** @return iterable<string, array{array<string,string>, ?string}> */
    public static function invalidRows(): iterable
    {
        yield 'externalRef vide' => [['externalref' => ''], 'externalRef est obligatoire'];
        yield 'libelle vide' => [['libelle' => '  '], 'libelle est obligatoire'];
        yield 'type vide' => [['type' => ''], 'type est obligatoire'];
        yield 'canal hors liste' => [['canaux' => 'guichet|web'], 'canaux : « web »'];
        yield 'canal appli refusé' => [['canaux' => 'appli'], 'canaux : « appli »'];
        yield 'canal vide dans la liste' => [['canaux' => 'guichet|'], 'canaux : «  »'];
        yield 'entier décimal' => [['entreespayees' => '1.5'], 'entreesPayees doit être un nombre entier'];
        yield 'zéro' => [['entreespayees' => '0'], 'entreesPayees doit être'];
        yield 'négatif' => [['entreespayees' => '-3'], 'entreesPayees doit être'];
        yield 'signe plus' => [['entreespayees' => '+3'], 'entreesPayees doit être'];
        yield 'texte' => [['entreespayees' => 'dix'], 'entreesPayees doit être'];
        yield 'notation scientifique' => [['entreespayees' => '1e3'], 'entreesPayees doit être'];
        yield 'validité au-delà de 36500' => [['entreespayees' => '5', 'validitejours' => '36501'], 'validiteJours ne peut pas dépasser 36500'];
        yield 'payées au-delà de 100000' => [['entreespayees' => '100001'], 'entreesPayees ne peut pas dépasser 100000'];
        yield 'créditées au-delà de 100000' => [['entreespayees' => '5', 'entreescreditees' => '100001'], 'entreesCreditees ne peut pas dépasser 100000'];
        yield 'externalRef 191' => [['externalref' => str_repeat('a', 191)], 'externalRef est trop long (190'];
        yield 'code 65' => [['code' => str_repeat('a', 65)], 'code est trop long (64'];
        yield 'catégorie 121' => [['categoriecomptable' => str_repeat('a', 121)], 'categorieComptable est trop long (120'];
        yield 'type 49' => [['type' => str_repeat('a', 49)], 'type est trop long (48'];
        yield 'libellé 256' => [['libelle' => str_repeat('a', 256)], 'libelle est trop long (255'];
        yield 'description 2001' => [['description' => str_repeat('a', 2001)], 'description est trop long (2000'];
        yield 'code avec espace' => [['code' => 'A B'], 'code produit invalide (lettres, chiffres, point, tiret, souligné)'];
        yield 'code accentué' => [['code' => 'Côte'], 'code produit invalide'];
        yield 'libellé =' => [['libelle' => '=1+1'], 'libellé ne peut commencer par = + @'];
        yield 'libellé +' => [['libelle' => '+33'], 'libellé ne peut commencer par = + @'];
        yield 'libellé @' => [['libelle' => '@x'], 'libellé ne peut commencer par = + @'];
        yield 'libellé tabulation' => [['libelle' => "\t=x"], 'libellé ne peut commencer par = + @'];
        yield 'description =' => [['description' => '=SUM(A1)'], 'description ne peut commencer par = + @'];
        yield 'description retour chariot' => [['description' => "\rx"], 'description ne peut commencer par = + @'];
        yield 'canal long tronqué' => [['canaux' => str_repeat('z', 300)], '…'];
        yield 'énorme' => [['entreespayees' => '99999999999999999999'], 'entreesPayees doit être'];
        yield 'validité non entière' => [['entreespayees' => '5', 'validitejours' => '2,5'], 'validiteJours doit être'];
        yield 'créditées non entières' => [['entreespayees' => '5', 'entreescreditees' => 'x'], 'entreesCreditees doit être'];
        yield 'créditées inférieures' => [['entreespayees' => '10', 'entreescreditees' => '9'], 'entreesCreditees ne peut pas'];
        yield 'créditées sans payées' => [['entreescreditees' => '10'], 'sans entreesPayees'];
        yield 'validité seule' => [['validitejours' => '30'], 'validiteJours est renseignée sans entreesPayees'];
        yield 'périodicité hors liste' => [['periodicite' => 'hebdo'], 'periodicite doit valoir'];
        yield 'périodicité personnalisée refusée' => [['periodicite' => 'personnalise'], 'periodicite doit valoir'];
    }

    /** @param array<string,string> $columns */
    #[DataProvider('invalidRows')]
    public function testInvalidRowNamesTheLine(array $columns, ?string $fragment): void
    {
        $result = $this->read($columns, 12);

        self::assertIsString($result);
        self::assertStringStartsWith('ligne 12 : ', $result);
        if ($fragment !== null) {
            self::assertStringContainsString($fragment, $result);
        }
        self::assertLessThan(400, mb_strlen($result), 'Une valeur brute n\'est jamais recopiée en entier.');
    }

    public function testLimitsAreInclusive(): void
    {
        $data = $this->read([
            'externalref' => str_repeat('a', 190), 'code' => str_repeat('b', 64), 'categoriecomptable' => str_repeat('c', 120),
            'type' => str_repeat('d', 48), 'libelle' => str_repeat('e', 255), 'description' => str_repeat('f', 2000),
            'entreespayees' => '100000', 'entreescreditees' => '100000', 'validitejours' => '36500',
        ]);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertSame(36500, $data->validityDays);
    }

    public function testCreditedEqualToPaidAccepted(): void
    {
        $data = $this->read(['entreespayees' => '10', 'entreescreditees' => '10']);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertSame(10, $data->creditedEntries);
    }

    public function testLeadingZeroIsAnInteger(): void
    {
        $data = $this->read(['entreespayees' => '07']);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertSame(7, $data->paidEntries);
    }

    public function testCaseInsensitiveChannelsAndPeriodicity(): void
    {
        $data = $this->read(['canaux' => 'GUICHET|En_Ligne', 'periodicite' => 'Mensuel']);

        self::assertInstanceOf(ProductRowData::class, $data);
        self::assertSame([Canal::Guichet, Canal::EnLigne], $data->channels);
        self::assertSame(PeriodiciteFormule::Mensuel, $data->periodicity);
    }

    public function testMinusAndInnerFormulaCharsAreAllowed(): void
    {
        $data = $this->read(['libelle' => '-5 % Été = bien', 'description' => 'a=b', 'externalref' => 'ref=1']);

        self::assertInstanceOf(ProductRowData::class, $data);
    }

    public function testNewlinePrefixAndFormulaPrefixedExternalRefAreRefused(): void
    {
        self::assertIsString($this->read(['libelle' => "\nPiège"]));
        foreach (['=1+1', '+33', '@cmd', "\tX"] as $ref) {
            self::assertIsString($this->read(['externalref' => $ref]), $ref);
        }
        self::assertInstanceOf(ProductRowData::class, $this->read(['externalref' => '-12']));
    }
}
