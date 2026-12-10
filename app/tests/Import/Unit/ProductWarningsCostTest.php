<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit;

use App\Import\Dto\ParsedImportRow;
use App\Import\Service\ProductAssembler;
use App\Import\Service\ProductImportLookup;
use App\Import\Service\ProductReferenceChecker;
use App\Import\Service\ProductRowImporter;
use App\Import\Service\ProductRowReader;
use App\Import\Service\ReverseReferenceChecker;
use App\Offre\Service\GenerateurCodeProduit;
use App\Organisation\Entity\Etablissement;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** `warnings()` ne sonde la base qu'en deçà du plafond : au-delà, le lot est refusé et rien n'est lu. */
final class ProductWarningsCostTest extends TestCase
{
    public function testBeyondTheCeilingNoQueryIsMadeAndWithinItTheLookupIsProbed(): void
    {
        $probes = 0;
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('createQuery')->willReturnCallback(static function () use (&$probes): never {
            ++$probes;
            throw new \RuntimeException('sondage');
        });
        $importer = new ProductRowImporter(
            $em,
            new ProductRowReader(),
            new ProductImportLookup($em),
            (new \ReflectionClass(ProductAssembler::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(GenerateurCodeProduit::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ReverseReferenceChecker::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ProductReferenceChecker::class))->newInstanceWithoutConstructor(),
        );
        $establishment = new Etablissement();

        // TÉMOIN positif : à 5000 lignes valides, la première ligne sonde la base.
        try {
            $importer->warnings($this->rows(ProductRowImporter::MAX_ROWS), $establishment);
            self::fail('Le sondage devait avoir lieu.');
        } catch (\RuntimeException) {
            self::assertSame(1, $probes);
        }

        $probes = 0;
        self::assertSame([], $importer->warnings($this->rows(ProductRowImporter::MAX_ROWS + 1), $establishment));
        self::assertSame(0, $probes);
    }

    /** @return list<ParsedImportRow> */
    private function rows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; ++$i) {
            $rows[] = new ParsedImportRow($i + 2, ['externalref' => 'P' . $i, 'libelle' => 'L', 'type' => 'entree_unitaire']);
        }

        return $rows;
    }
}
