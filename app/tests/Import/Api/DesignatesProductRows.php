<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\Import\Service\ProductReferenceChecker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Insère, par DBAL, une ligne qui désigne un produit par l'une des colonnes « nues » de
 * `ProductReferenceChecker::REFERENCES` (ventes, droits d'accès… trop lourds à construire par l'ORM).
 * Partagé par `ProductReferenceCheckerTest` et `ProductRevertTest`.
 */
trait DesignatesProductRows
{
    abstract protected function rowsEm(): EntityManagerInterface;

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
        $connection = $this->rowsEm()->getConnection();
        $metadata = $this->rowsEm()->getClassMetadata($class);
        $table = $metadata->getTableName();
        $target = $metadata->hasField($field) ? $metadata->getColumnName($field) : $metadata->getSingleAssociationJoinColumnName($field);

        $columns = $connection->fetchAllAssociative(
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

        $quoted = array_map(fn (string $c): string => $connection->quoteSingleIdentifier($c), array_keys($values));
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $connection->quoteSingleIdentifier($table),
            implode(', ', $quoted),
            implode(', ', array_fill(0, \count($values), '?')),
        );

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $connection->executeStatement($sql, array_values($values), $types);
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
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
