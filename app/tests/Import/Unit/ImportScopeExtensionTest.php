<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use App\Import\Doctrine\ImportScopeExtension;
use App\Import\Entity\ImportBatch;
use App\Import\Port\RowImporterInterface;
use App\Import\Port\RowPermissionsInterface;
use App\Import\Enum\ImportType;
use App\Import\Service\ImportPermissionGuard;
use App\Securite\Entity\Utilisateur;
use App\Securite\Service\ContexteEtablissement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

/** Échec fermé : le filtre de type ne s'efface que pour un POST explicite (une opération nulle filtre). */
final class ImportScopeExtensionTest extends TestCase
{
    public function testTypeFilterAppliesToGetAndToANullOperationButNotToAnExplicitPost(): void
    {
        self::assertStringContainsString('NOT IN', $this->dql(new Get()), 'TÉMOIN : un GET filtre');
        self::assertStringContainsString('NOT IN', $this->dql(null), 'une opération nulle filtre');
        self::assertStringNotContainsString('NOT IN', $this->dql(new Post()), 'un POST explicite est jugé par son processor');
    }

    private function dql(?\ApiPlatform\Metadata\Operation $operation): string
    {
        $requests = new RequestStack();
        $requests->push(Request::create('/api/imports', 'GET', [], [], [], ['HTTP_X_ETABLISSEMENT' => (string) Uuid::v7()]));
        $em = $this->createStub(EntityManagerInterface::class);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new Utilisateur());
        $security->method('isGranted')->willReturn(false);

        $importer = new class implements RowImporterInterface, RowPermissionsInterface {
            public function requiredPermissions(): array
            {
                return ['offre.creer'];
            }

            public function type(): ImportType
            {
                return ImportType::Products;
            }

            public function validate(array $rows, \App\Organisation\Entity\Etablissement $establishment, ?ImportBatch $batch = null): array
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

        $extension = new ImportScopeExtension($security, new ContexteEtablissement($requests, $em), new ImportPermissionGuard([$importer], $security));
        $builder = (new QueryBuilder($em))->select('o')->from(ImportBatch::class, 'o');
        $extension->applyToCollection($builder, new QueryNameGenerator(), ImportBatch::class, $operation);

        return $builder->getDQL();
    }
}
