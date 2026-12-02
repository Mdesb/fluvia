<?php

declare(strict_types=1);

namespace App\Import\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Component\Uid\Uuid;

/**
 * Utilitaire **générique et partagé** (plan-import-i1.md §0.8) : « cette entité a-t-elle servi
 * ailleurs ? », par scan des métadonnées Doctrine — pas une liste figée par type, qui serait exacte
 * aujourd'hui et fausse dès qu'un nouveau module ajoute une relation vers la cible sans que quiconque
 * pense à mettre à jour cette liste (même classe de risque que D41).
 *
 * Implémentation : parcourt `EntityManager::getMetadataFactory()->getAllMetadata()`, retient les
 * associations `ManyToOne`/`OneToOne` **côté propriétaire** (seul côté qui porte une colonne FK
 * interrogeable directement) vers `$entityClass`, exécute une requête `LIMIT 1` par association et par tranche d'identifiants.
 *
 * Coût non négligeable (scan de métadonnées + N requêtes), jugé acceptable : appelé uniquement par
 * `RevertImportBatchProcessor`, une action rare, déclenchée à la main, jamais un chemin chaud.
 *
 * **Limite assumée (§7 point 3 du plan)** : ne voit que les associations Doctrine déclarées ; une
 * référence portée par une colonne libre (json, id stocké en clair) lui échapperait silencieusement.
 * Aucun cas connu pour `Client` aujourd'hui — à revérifier avant chaque type I2+, en particulier
 * `card_credits`.
 */
final class ReverseReferenceChecker
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    private const CHUNK = 200;

    /** @var array<class-string, list<array{class: class-string, field: string}>> associations vers la cible, calculées une fois */
    private array $associationsByTarget = [];

    /**
     * @param class-string $entityClass
     */
    public function isReferenced(string $entityClass, Uuid $id): bool
    {
        return $this->isAnyReferenced($entityClass, [$id]);
    }

    /**
     * Une des entités a-t-elle servi ? Une requête `LIMIT 1` par association et par tranche de 200
     * identifiants (au lieu d'un balayage des métadonnées et d'une requête par entité).
     *
     * @param class-string $entityClass
     * @param list<Uuid>   $ids
     */
    public function isAnyReferenced(string $entityClass, array $ids): bool
    {
        if ($ids === []) {
            return false;
        }

        foreach ($this->associationsTo($entityClass) as ['class' => $class, 'field' => $field]) {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $found = $this->em->createQueryBuilder()
                    ->select('e.id')
                    ->from($class, 'e')
                    ->andWhere(sprintf('IDENTITY(e.%s) IN (:app_import_rrc_targets)', $field))
                    ->setParameter(
                        'app_import_rrc_targets',
                        array_map(static fn (Uuid $id): string => $id->toBinary(), $chunk),
                        ArrayParameterType::BINARY,
                    )
                    ->setMaxResults(1)
                    ->getQuery()
                    ->getScalarResult();

                if ($found !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<array{class: class-string, field: string}> */
    private function associationsTo(string $entityClass): array
    {
        if (isset($this->associationsByTarget[$entityClass])) {
            return $this->associationsByTarget[$entityClass];
        }

        $found = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->getAssociationMappings() as $fieldName => $mapping) {
                $type = $mapping['type'] ?? null;
                if ($type !== ClassMetadata::MANY_TO_ONE && $type !== ClassMetadata::ONE_TO_ONE) {
                    continue;
                }
                if (($mapping['isOwningSide'] ?? true) !== true) {
                    // Le côté inverse n'a pas de colonne FK à interroger ; le côté propriétaire couvre le graphe.
                    continue;
                }
                if (($mapping['targetEntity'] ?? null) !== $entityClass) {
                    continue;
                }
                $found[] = ['class' => $metadata->getName(), 'field' => (string) $fieldName];
            }
        }

        return $this->associationsByTarget[$entityClass] = $found;
    }
}
