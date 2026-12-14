<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit;

use ApiPlatform\Metadata\Post;
use App\Import\Dto\ParsedImportBatch;
use App\Import\Dto\ParsedImportRow;
use App\Import\Entity\ImportBatch;
use App\Import\Enum\ImportBatchStatus;
use App\Import\Enum\ImportType;
use App\Import\Port\ImportFileParserInterface;
use App\Import\Port\RowImporterInterface;
use App\Import\Port\RowWarningsInterface;
use App\Import\Service\ImportPermissionGuard;
use App\Import\Service\RowImporterRegistry;
use App\Import\State\ValidateImportBatchProcessor;
use App\Organisation\Entity\Etablissement;
use App\Securite\Service\ContexteEtablissement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

/**
 * #364 (G-2) — la plomberie des avertissements à la validation : stockés sur le lot, jamais bloquants.
 * (Le recalcul à l'application est vérifié de bout en bout par `AccessRightHolderImportTest`.)
 */
final class RowWarningsPlumbingTest extends TestCase
{
    public function testWarningsAreStoredAndDoNotChangeTheStatus(): void
    {
        $batch = $this->validate($this->importer(true, [3 => 'ligne 3 : client X introuvable ou ambigu dans le groupe, carte reprise au porteur']));

        self::assertSame(ImportBatchStatus::Validated, $batch->getStatus(), 'un avertissement ne rejette jamais un lot');
        self::assertNull($batch->getErrors());
        self::assertSame([3 => 'ligne 3 : client X introuvable ou ambigu dans le groupe, carte reprise au porteur'], $batch->getWarnings());
    }

    public function testNoWarningLeavesNull(): void
    {
        self::assertNull($this->validate($this->importer(true, []))->getWarnings());
    }

    public function testAnImporterWithoutTheCapabilityIsUntouched(): void
    {
        $batch = $this->validate($this->importer(false, []));

        self::assertSame(ImportBatchStatus::Validated, $batch->getStatus());
        self::assertNull($batch->getWarnings());
    }

    /** @param array<int,string> $warnings */
    private function importer(bool $withWarnings, array $warnings): RowImporterInterface
    {
        $base = new class($warnings) implements RowImporterInterface {
            /** @param array<int,string> $warnings */
            public function __construct(public array $warnings)
            {
            }

            public function type(): ImportType
            {
                return ImportType::Customers;
            }

            public function validate(array $rows, Etablissement $establishment, ?ImportBatch $batch = null): array
            {
                return [];
            }

            public function apply(array $rows, ImportBatch $batch): int
            {
                return 0;
            }

            public function countCreated(Uuid $batchId): int
            {
                return 0;
            }

            public function isReferenced(Uuid $batchId): bool
            {
                return false;
            }

            public function revert(Uuid $batchId): void
            {
            }
        };
        if (!$withWarnings) {
            return $base;
        }

        return new class($warnings) implements RowImporterInterface, RowWarningsInterface {
            /** @param array<int,string> $warnings */
            public function __construct(private array $warnings)
            {
            }

            public function type(): ImportType
            {
                return ImportType::Customers;
            }

            public function validate(array $rows, Etablissement $establishment, ?ImportBatch $batch = null): array
            {
                return [];
            }

            public function warnings(array $rows, Etablissement $establishment): array
            {
                return $this->warnings;
            }

            public function apply(array $rows, ImportBatch $batch): int
            {
                return 0;
            }

            public function countCreated(Uuid $batchId): int
            {
                return 0;
            }

            public function isReferenced(Uuid $batchId): bool
            {
                return false;
            }

            public function revert(Uuid $batchId): void
            {
            }
        };
    }

    private function validate(RowImporterInterface $importer): ImportBatch
    {
        $establishment = new Etablissement();
        $requests = new RequestStack();
        $requests->push(Request::create('/api/imports', 'POST', [], [], [], ['HTTP_X_ETABLISSEMENT' => (string) Uuid::v7()]));
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($establishment);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $contexte = new ContexteEtablissement($requests, $em);

        $parser = $this->createStub(ImportFileParserInterface::class);
        $parser->method('supports')->willReturn(true);
        $parser->method('parse')->willReturn(new ParsedImportBatch([new ParsedImportRow(2, ['externalref' => 'A'])]));

        $processor = new ValidateImportBatchProcessor($em, $contexte, $parser, new RowImporterRegistry([$importer]), $this->createStub(Security::class), new ImportPermissionGuard([$importer], $this->createStub(Security::class)));

        $batch = (new ImportBatch())->setType(ImportType::Customers)->setFileName('a.csv')->setMimeType('text/csv')->setContent(base64_encode("externalRef\nA\n"));

        return $processor->process($batch, new Post());
    }
}
