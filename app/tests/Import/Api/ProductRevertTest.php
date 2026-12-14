<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\Import\Entity\ImportBatch;
use App\Import\Enum\ImportType;
use App\Import\Port\RowImporterInterface;
use App\Import\Service\ProductReferenceChecker;
use App\Import\Service\RowImporterRegistry;
use App\Offre\Entity\GrilleTarifaire;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use App\DataFixtures\SocleFixtures;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Uid\Uuid;

/** Annulation d'un lot `products` : supprime exactement le lot, refuse dès qu'un produit a servi (G-7). */
final class ProductRevertTest extends ProductImportTestCase
{
    use DesignatesProductRows;

    protected function rowsEm(): EntityManagerInterface
    {
        return $this->em();
    }

    public function testRevertWithoutUseRemovesTheLotAndOnlyTheLot(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->category('Billetterie', null);
        $lines = $this->fourValidLines();
        $lines[0] = 'P-1;Entrée adulte;entree_unitaire;;Billetterie;guichet;;;;;';
        $lot = $this->depositAndApply($client, $header, $this->csv($lines));
        $other = $this->depositAndApply($client, $header, $this->csv(['Q-1;Autre lot;carte;;;guichet;;3;;30;']), 'autre.csv');
        self::assertSame(5, $this->countProducts());

        $response = $client->request('POST', '/api/imports/' . $lot['id'] . '/annuler', $header);

        self::assertSame('reverted', $response->toArray()['status']);
        self::assertSame(1, $this->countProducts());
        self::assertSame('Autre lot', $this->product('Autre lot')->getLibelle()['fr']);
        self::assertSame(1, $this->countTable('off_carte_multi_entrees'), 'Seule la carte de l\'autre lot reste.');
        self::assertSame(0, $this->countTable('off_formule'));
        self::assertSame(1, $this->countTable('import_entity_ref'));
        self::assertSame(1, $this->countTable('off_produit_etablissement'));
        self::assertSame(0, $this->countTable('off_produit_categorie'));
        self::assertNotNull($other['id']);
    }

    /**
     * @return iterable<string, array{0: class-string, 1: string, 2: string}>
     */
    public static function bareColumnsProvider(): iterable
    {
        foreach (ProductReferenceChecker::REFERENCES as [$class, $field, $kind]) {
            yield $class . '::' . $field => [$class, $field, $kind];
        }
        yield 'GrilleTarifaire' => [GrilleTarifaire::class, 'produit', ProductReferenceChecker::KIND_UUID];
        yield 'LignePanierEnLigne' => [\App\Boutique\Entity\LignePanierEnLigne::class, 'produit', ProductReferenceChecker::KIND_UUID];
    }

    /** @param class-string $class */
    #[DataProvider('bareColumnsProvider')]
    public function testRevertIsRefusedWhenAnyColumnDesignatesAProduct(string $class, string $field, string $kind): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $product = $this->product('Location casier');
        $this->insertRowDesignating($class, $field, $kind, $product->getId());

        $response = $client->request('POST', '/api/imports/' . $lot['id'] . '/annuler', $header);

        self::assertSame(409, $response->getStatusCode());
        // Témoin positif : le corps porte bien le refus neutre, sinon l'absence du nom ne prouverait rien.
        self::assertStringContainsString('annulation refusée', $response->getContent(false));
        self::assertStringNotContainsString('Location casier', $response->getContent(false));
        self::assertSame(4, $this->countProducts());
        self::assertSame('applied', $this->batchEntity($lot['id'])->getStatus()->value);
    }

    public function testRevertIsRefusedOnceAProductIsPublished(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $this->publish($this->product('Location casier'));

        $response = $client->request('POST', '/api/imports/' . $lot['id'] . '/annuler', $header);

        self::assertSame(409, $response->getStatusCode());
        // Témoin positif : le corps porte bien le refus neutre, sinon l'absence du nom ne prouverait rien.
        self::assertStringContainsString('annulation refusée', $response->getContent(false));
        self::assertStringNotContainsString('Location casier', $response->getContent(false));
        self::assertSame(4, $this->countProducts());
    }

    public function testRevertIsRefusedWhenAProductIsAttachedToASecondEstablishment(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $this->attachToSecondEstablishment($this->product('Location casier'));

        $response = $client->request('POST', '/api/imports/' . $lot['id'] . '/annuler', $header);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(4, $this->countProducts());
    }

    /**
     * `RevertImportBatchProcessor` contrôle HORS transaction puis supprime DANS une autre : un produit
     * publié entre les deux doit être vu par `revert()` lui-même, qui refuse sans rien supprimer.
     */
    public function testRevertRechecksUnderLockWhenTheProductChangedAfterTheFirstCheck(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $batchId = Uuid::fromString($lot['id']);
        $importer = static::getContainer()->get(RowImporterRegistry::class)->forType(ImportType::Products);

        self::assertFalse($importer->isReferenced($batchId), 'Premier contrôle : rien n\'a servi.');
        $this->publish($this->product('Location casier'));

        try {
            $importer->revert($batchId);
            self::fail('Le second contrôle, sous verrou, doit refuser.');
        } catch (ConflictHttpException) {
        }
        self::assertSame(4, $this->countProducts());
    }

    /**
     * Chemin HTTP : le produit est publié entre le contrôle préalable du processeur (qui rend « libre »)
     * et le contrôle sous verrou de `revert()`. La réponse est un 409 propre et rien n'est supprimé.
     * L'importeur du registre est remplacé par un espion qui publie après son premier `isReferenced`.
     */
    public function testHttpRevertPublishedBetweenTheFirstCheckAndTheLockIs409(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $target = $this->product('Location casier')->getId();
        $registry = static::getContainer()->get(RowImporterRegistry::class);
        $real = $registry->forType(ImportType::Products);
        $connection = $this->em()->getConnection();

        $spy = new class($real, $connection, $target) implements RowImporterInterface {
            public function __construct(private RowImporterInterface $inner, private \Doctrine\DBAL\Connection $connection, private Uuid $target)
            {
            }

            public function type(): ImportType
            {
                return $this->inner->type();
            }

            public function validate(array $rows, Etablissement $establishment, ?ImportBatch $batch = null): array
            {
                return $this->inner->validate($rows, $establishment, $batch);
            }

            public function apply(array $rows, ImportBatch $batch): int
            {
                return $this->inner->apply($rows, $batch);
            }

            public function countCreated(Uuid $batchId): int
            {
                return $this->inner->countCreated($batchId);
            }

            public function isReferenced(Uuid $batchId): bool
            {
                $answer = $this->inner->isReferenced($batchId);
                // Entre le contrôle préalable et le verrou : la publication arrive.
                $this->connection->executeStatement('UPDATE off_produit SET statut = ? WHERE id = ?', ['publie', $this->target->toBinary()], [ParameterType::STRING, ParameterType::BINARY]);

                return $answer;
            }

            public function revert(Uuid $batchId): void
            {
                $this->inner->revert($batchId);
            }
        };

        $client->disableReboot();
        // Le service est déjà instancié (et partagé avec le processeur) : on remplace l'importeur dans l'instance.
        $property = new \ReflectionProperty(RowImporterRegistry::class, 'importers');
        $importers = $property->getValue($registry);
        $importers[ImportType::Products->value] = $spy;
        $property->setValue($registry, $importers);
        $response = $client->request('POST', '/api/imports/' . $lot['id'] . '/annuler', $header);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(4, $this->countProducts());
        self::assertSame('applied', $this->batchEntity($lot['id'])->getStatus()->value);
    }

    private function publish(Produit $product): void
    {
        $this->em()->getConnection()->executeStatement(
            'UPDATE off_produit SET statut = ? WHERE id = ?',
            ['publie', $product->getId()->toBinary()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    private function attachToSecondEstablishment(Produit $product): void
    {
        $second = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_B_NOM]);
        $product->addEtablissement($second);
        $this->em()->flush();
    }
}
