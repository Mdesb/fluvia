<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Import\Service\ProductReferenceChecker;
use App\Import\Service\ReverseReferenceChecker;
use App\Offre\Entity\GrilleTarifaire;
use App\Offre\Entity\Produit;
use App\Tests\SchemaDuHarnais;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Le contrôle d'annulation d'un lot coûte (associations + colonnes nues) × ⌈N/200⌉ requêtes, pas N × associations.
 * Les requêtes sont comptées par un middleware DBAL sur une seconde connexion, même base.
 */
final class BatchReferenceCostTest extends KernelTestCase
{
    use DesignatesProductRows;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $this->em = $em;
        SchemaDuHarnais::reinitialiser($em);
        static::getContainer()->get(SocleFixtures::class)->load($em);
    }

    protected function rowsEm(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testThreeHundredProductsCostAFewDozenQueriesNotThousands(): void
    {
        $counter = new class extends AbstractLogger {
            public int $count = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (str_starts_with((string) $message, 'Executing')) {
                    ++$this->count;
                }
            }
        };
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware($counter)]);
        $connection = DriverManager::getConnection($this->em->getConnection()->getParams(), $dbal);
        $em = new EntityManager($connection, $this->em->getConfiguration());

        $ids = [];
        for ($i = 0; $i < 300; ++$i) {
            $ids[] = Uuid::v4();
        }
        // Témoin positif : une ligne qui désigne le dernier produit (hors de la première tranche) est vue.
        $reverse = new ReverseReferenceChecker($em);
        $bare = new ProductReferenceChecker($em);

        $associations = 0;
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->getAssociationMappings() as $mapping) {
                if (\in_array($mapping['type'], [\Doctrine\ORM\Mapping\ClassMetadata::MANY_TO_ONE, \Doctrine\ORM\Mapping\ClassMetadata::ONE_TO_ONE], true)
                    && ($mapping['isOwningSide'] ?? true) === true && $mapping['targetEntity'] === Produit::class) {
                    ++$associations;
                }
            }
        }
        self::assertGreaterThan(5, $associations);

        self::assertFalse($reverse->isAnyReferenced(Produit::class, $ids));
        self::assertFalse($bare->isAnyReferenced($ids));

        $chunks = (int) ceil(300 / 200);
        $bound = ($associations + \count(ProductReferenceChecker::REFERENCES)) * $chunks;
        self::assertGreaterThan(0, $counter->count);
        self::assertLessThanOrEqual($bound, $counter->count, 'Au plus (associations + colonnes nues) × tranches.');

        $this->insertRowDesignating(GrilleTarifaire::class, 'produit', ProductReferenceChecker::KIND_UUID, $ids[299]);
        self::assertTrue($reverse->isAnyReferenced(Produit::class, $ids), 'Une association vers le dernier produit est vue.');
        self::assertTrue($reverse->isReferenced(Produit::class, $ids[299]));
        self::assertFalse($reverse->isReferenced(Produit::class, $ids[0]));
    }
}
