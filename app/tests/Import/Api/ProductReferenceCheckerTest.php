<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Import\Service\ProductReferenceChecker;
use App\Offre\Entity\Produit;
use App\Tests\SchemaDuHarnais;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * `ProductReferenceChecker` (reprise produits, G-7) : une ligne qui désigne le produit par chacune des
 * colonnes que Doctrine ne voit pas → `true` ; un produit neuf, ou une ligne qui en désigne un autre →
 * `false` ; et un témoin de complétude qui échoue si une nouvelle colonne nue apparaît sans être listée.
 *
 * Les entités désignantes sont lourdes (ventes, droits d'accès…) : la ligne est insérée par DBAL, sans
 * clés étrangères, avec des valeurs neutres pour toutes les colonnes obligatoires sauf la colonne visée.
 */
final class ProductReferenceCheckerTest extends KernelTestCase
{
    /**
     * Colonnes Uuid / JSON au nom évocateur d'un produit qui ne désignent PAS un produit. Toute entrée
     * doit dire pourquoi : une exclusion sans raison est exactement la omission que le témoin traque.
     */
    private const EXCLUSIONS = [
        // Libellé du produit figé sur la ligne de vente (texte par langue), pas une référence.
        'App\Vente\Entity\LigneVente::libelleProduit' => 'libellé copié, pas un identifiant',
    ];

    private EntityManagerInterface $em;
    private Connection $connection;
    private ProductReferenceChecker $checker;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine')->getManager();
        $this->em = $em;
        $this->connection = $em->getConnection();
        SchemaDuHarnais::reinitialiser($em);
        $container->get(SocleFixtures::class)->load($em);

        // Pas via le conteneur : tant que rien ne l'injecte, le service est retiré à la compilation.
        $this->checker = new ProductReferenceChecker($em);
    }

    public function testFreshProductIsNotReferenced(): void
    {
        self::assertFalse($this->checker->isReferenced(Uuid::v4()));
    }

    /**
     * @return iterable<string, array{0: class-string, 1: string, 2: string}>
     */
    public static function referencesProvider(): iterable
    {
        foreach (ProductReferenceChecker::REFERENCES as [$class, $field, $kind]) {
            yield $class . '::' . $field => [$class, $field, $kind];
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('referencesProvider')]
    public function testEachBareColumnMakesTheProductReferenced(string $class, string $field, string $kind): void
    {
        $productId = Uuid::v4();
        $otherId = Uuid::v4();

        // Témoin négatif non trivial : la table contient une ligne, qui désigne un AUTRE produit.
        $this->insertRowDesignating($class, $field, $kind, $otherId);
        self::assertFalse($this->checker->isReferenced($productId), 'Une ligne qui désigne un autre produit ne doit rien changer.');

        // Témoin positif : une ligne qui désigne ce produit.
        $this->insertRowDesignating($class, $field, $kind, $productId);
        self::assertTrue($this->checker->isReferenced($productId), sprintf('%s::%s ne rend pas le produit « référencé ».', $class, $field));
    }

    /**
     * Les colonnes JSON sont en collation binaire : un identifiant écrit en majuscules (le kiosque
     * l'accepte, Uuid::isValid ne regarde pas la casse) doit quand même bloquer l'annulation.
     */
    public function testUpperCaseIdentifierInJsonIsSeen(): void
    {
        $productId = Uuid::v4();
        $this->insertRowDesignating(\App\Kiosk\Entity\Kiosk::class, 'productIds', ProductReferenceChecker::KIND_JSON, $productId, true);

        self::assertTrue($this->checker->isReferenced($productId));
    }

    /**
     * Le contrôle par lot regarde toutes les tranches : le seul produit utilisé est placé au-delà de
     * la première tranche de 200, sur une colonne uuid comme sur une colonne JSON.
     */
    public function testBatchCheckSeesAReferenceBeyondTheFirstChunk(): void
    {
        $ids = [];
        for ($i = 0; $i < 450; ++$i) {
            $ids[] = Uuid::v4();
        }
        self::assertFalse($this->checker->isAnyReferenced($ids));
        self::assertFalse($this->checker->isAnyReferenced([]));

        $this->insertRowDesignating(\App\Vente\Entity\LigneVente::class, 'produit', ProductReferenceChecker::KIND_UUID, $ids[420]);
        self::assertTrue($this->checker->isAnyReferenced($ids));

        $jsonIds = [];
        for ($i = 0; $i < 450; ++$i) {
            $jsonIds[] = Uuid::v4();
        }
        $this->insertRowDesignating(\App\Caisse\Entity\PointDeVente::class, 'favoris', ProductReferenceChecker::KIND_JSON, $jsonIds[333]);
        self::assertTrue($this->checker->isAnyReferenced($jsonIds));
    }

    /**
     * Si ce test casse : une colonne Uuid ou JSON dont le nom évoque un produit a été ajoutée. Soit elle
     * désigne un produit, et il faut l'ajouter à `ProductReferenceChecker::REFERENCES` avec son test ; soit
     * elle n'en désigne pas, et il faut l'ajouter à `EXCLUSIONS` ci-dessus avec la raison.
     */
    public function testNoUnlistedColumnLooksLikeAProductReference(): void
    {
        $listed = [];
        foreach (ProductReferenceChecker::REFERENCES as [$class, $field]) {
            $listed[$class . '::' . $field] = true;
        }

        $unlisted = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->getName() === Produit::class) {
                continue;
            }
            foreach ($metadata->fieldMappings as $field => $mapping) {
                $type = \is_array($mapping) ? $mapping['type'] : $mapping->type;
                if (!\in_array($type, ['uuid', 'json'], true) || $metadata->isIdentifier($field)) {
                    continue;
                }
                if (preg_match('/produit|product|favori|catalogue|article|offre|eligib/i', $field) !== 1) {
                    continue;
                }
                $key = $metadata->getName() . '::' . $field;
                if (!isset($listed[$key]) && !isset(self::EXCLUSIONS[$key])) {
                    $unlisted[] = $key;
                }
            }
        }

        self::assertSame([], $unlisted, 'Colonnes qui ressemblent à une référence produit, ni listées ni exclues.');
    }

    /**
     * Les exclusions et les références doivent désigner des champs qui existent : sinon une renommée les
     * rendrait muettes (le témoin ne verrait plus rien à comparer).
     */
    public function testListedAndExcludedColumnsExist(): void
    {
        $pairs = array_map(static fn (array $r): string => $r[0] . '::' . $r[1], ProductReferenceChecker::REFERENCES);
        $pairs = array_merge($pairs, array_keys(self::EXCLUSIONS));
        foreach ($pairs as $pair) {
            [$class, $field] = explode('::', $pair);
            self::assertTrue($this->em->getClassMetadata($class)->hasField($field), $pair . ' n\'existe plus.');
        }
    }

    /**
     * Insère une ligne dans la table de `$class`, la colonne visée désignant `$productId`. Les autres
     * colonnes obligatoires reçoivent une valeur neutre lue dans `information_schema` ; les clés
     * étrangères sont suspendues le temps de l'insertion (la ligne n'a pas à être cohérente, seulement
     * à exister).
     *
     * @param class-string $class
     */
    private function insertRowDesignating(string $class, string $field, string $kind, Uuid $productId, bool $upperCase = false): void
    {
        $metadata = $this->em->getClassMetadata($class);
        $table = $metadata->getTableName();
        $target = $metadata->getColumnName($field);

        $columns = $this->connection->fetchAllAssociative(
            'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        );
        self::assertNotSame([], $columns, 'Table introuvable : ' . $table);

        $values = [];
        $types = [];
        foreach ($columns as $column) {
            $name = (string) $column['COLUMN_NAME'];
            if (str_contains(strtoupper((string) $column['EXTRA']), 'GENERATED')) {
                continue;
            }
            if ($name === $target) {
                $values[$name] = $kind === ProductReferenceChecker::KIND_UUID
                    ? $productId->toBinary()
                    : $this->jsonDesignating($class, $field, $productId, $upperCase);
                continue;
            }
            if ($column['IS_NULLABLE'] === 'YES' || $column['COLUMN_DEFAULT'] !== null) {
                continue;
            }
            $values[$name] = $this->neutralValue((string) $column['DATA_TYPE']);
        }

        $quoted = array_map(fn (string $c): string => $this->connection->quoteSingleIdentifier($c), array_keys($values));
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->connection->quoteSingleIdentifier($table),
            implode(', ', $quoted),
            implode(', ', array_fill(0, \count($values), '?')),
        );

        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->connection->executeStatement($sql, array_values($values), $types);
        } finally {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function jsonDesignating(string $class, string $field, Uuid $productId, bool $upperCase = false): string
    {
        $id = $upperCase ? strtoupper($productId->toRfc4122()) : $productId->toRfc4122();

        // La promotion range ses produits éligibles dans un objet {"produits": [...]}, pas une liste nue.
        if ($field === 'eligibilite') {
            return json_encode(['produits' => [$id]], JSON_THROW_ON_ERROR);
        }

        return json_encode([$id], JSON_THROW_ON_ERROR);
    }

    private function neutralValue(string $dataType): string|int
    {
        return match (strtolower($dataType)) {
            'binary', 'varbinary' => random_bytes(16),
            'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'bit', 'year' => 0,
            'decimal', 'float', 'double' => '0',
            'datetime', 'timestamp' => '2026-01-01 00:00:00',
            'date' => '2026-01-01',
            'time' => '00:00:00',
            'json', 'longtext', 'text', 'mediumtext' => '[]',
            default => bin2hex(random_bytes(4)),
        };
    }
}
