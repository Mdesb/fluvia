<?php

declare(strict_types=1);

namespace App\Import\Service;

use App\Import\Dto\CategoryLookupResult;
use App\Import\Dto\KnownProduct;
use App\Import\Dto\ProductRowData;
use App\Import\Entity\ImportBatch;
use App\Import\Entity\ImportedEntityRef;
use App\Import\Enum\CategoryLookupStatus;
use App\Import\Enum\ImportType;
use App\Import\Port\RowImporterInterface;
use App\Import\Port\RowPermissionsInterface;
use App\Import\Port\RowWarningsInterface;
use App\Offre\Entity\Categorie;
use App\Offre\Entity\Produit;
use App\Offre\Entity\TypeProduit;
use App\Offre\Enum\StatutProduit;
use App\Offre\Service\GenerateurCodeProduit;
use App\Organisation\Entity\Etablissement;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Reprise du type `products` (lot A du #348, plan-reprise-produits.md P-2 / P-8) : le catalogue, **toujours
 * en brouillon**, rattaché au **seul** établissement du lot.
 *
 * **Écriture cross-module directe assumée** vers `App\Offre\Entity\Produit`, même dette que
 * `CustomerRowImporter` (D2) : la reprise doit savoir, dans la même transaction, combien de lignes sont
 * créées ; `ProduitProcessor` est un processor d'API (il exige une `Operation`, l'établissement actif et la
 * désérialisation HTTP). On réutilise ce qui est public et pur (`GenerateurCodeProduit`,
 * `SearchLabelProjector`), on reproduit le reste dans `ProductAssembler`.
 *
 * Garde-fous propres à ce type :
 * - jamais de publication (`PublicationGuard` reste le seul chemin) ; aucune catégorie par défaut du type ;
 * - aucune colonne « établissement » n'est lue (D41) ; le cloisonnement d'une référence connue est contrôlé
 *   par `ProductImportLookup` (rattaché à cet établissement et à lui seul, sinon la ligne est sautée) ;
 * - plafond de {@see self::MAX_ROWS} lignes par fichier (arbitrage du 02/12/2026 : borne le sondage des codes) ;
 * - `code` et `externalRef` se comparent **sans casse** dans le fichier (la collation de la base les confond) ;
 * - annulation : contrôle et suppression sous verrou, voir {@see self::revert()}.
 */
final class ProductRowImporter implements RowImporterInterface, RowPermissionsInterface, RowWarningsInterface
{
    public const MAX_ROWS = 5000;

    private const CONFLICT_MESSAGE = 'Des lignes de ce lot ont été utilisées depuis (spec §5) : annulation refusée.';

    /** @var array<string, TypeProduit|null> */
    private array $types = [];
    /** @var list<string>|null */
    private ?array $typeCodes = null;
    /** @var array<string, CategoryLookupResult> */
    private array $categories = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductRowReader $reader,
        private readonly ProductImportLookup $lookup,
        private readonly ProductAssembler $assembler,
        private readonly GenerateurCodeProduit $codeGenerator,
        private readonly ReverseReferenceChecker $reverseChecker,
        private readonly ProductReferenceChecker $referenceChecker,
    ) {
    }

    public function type(): ImportType
    {
        return ImportType::Products;
    }

    public function requiredPermissions(): array
    {
        return ['offre.creer'];
    }

    /**
     * Une ligne sautée à l'application (même condition : {@see self::isSkipped()}) est signalée. Un produit
     * hors établissement et un produit disparu-puis-recréé ne se distinguent pas ; le produit hors
     * établissement reçoit un message neutre qui ne dit pas qu'il existe ailleurs.
     */
    public function warnings(array $rows, Etablissement $establishment): array
    {
        if (\count($rows) > self::MAX_ROWS) {
            return []; // le lot est refusé par validate() : aucune requête par ligne au-delà du plafond.
        }
        $warnings = [];
        foreach ($rows as $row) {
            $read = $this->reader->read($row);
            if (!$read instanceof ProductRowData) {
                continue;
            }
            $known = $this->lookup->findKnownProduct($establishment, $read->externalRef);
            if ($known === null || !$this->isSkipped($known)) {
                continue;
            }
            $line = $read->lineNumber;
            if ($known->outsideEstablishment) {
                $warnings[$line] = sprintf('ligne %d : produit introuvable sur cet établissement, ligne ignorée.', $line);
            } elseif ($known->product?->getStatut() === StatutProduit::Archive) {
                $warnings[$line] = sprintf('ligne %d : produit archivé, ligne ignorée.', $line);
            } else {
                $warnings[$line] = sprintf('ligne %d : produit déjà publié, ligne ignorée.', $line);
            }
        }

        return $warnings;
    }

    public function validate(array $rows, Etablissement $establishment, ?ImportBatch $batch = null): array
    {
        if (\count($rows) > self::MAX_ROWS) {
            // Rien d'autre n'est contrôlé : aucune requête par ligne au-delà du plafond. Ligne 0 = lot entier (convention du cadre).
            return [0 => sprintf('Le fichier compte %d lignes : %d au plus par fichier de produits. Découpez-le en plusieurs fichiers.', \count($rows), self::MAX_ROWS)];
        }
        $this->resetCaches();

        $errors = [];
        $reads = [];
        foreach ($rows as $row) {
            $read = $this->reader->read($row);
            if (\is_string($read)) {
                $errors[$row->lineNumber] = $read;
            } else {
                $reads[] = $read;
            }
        }

        $refCounts = [];
        $codeCounts = [];
        foreach ($reads as $data) {
            $key = ProductCodeReservation::key($data->externalRef);
            $refCounts[$key] = ($refCounts[$key] ?? 0) + 1;
            if ($data->code !== null) {
                $key = ProductCodeReservation::key($data->code);
                $codeCounts[$key] = ($codeCounts[$key] ?? 0) + 1;
            }
        }

        foreach ($reads as $data) {
            $line = $data->lineNumber;
            if ($refCounts[ProductCodeReservation::key($data->externalRef)] > 1) {
                $errors[$line] = sprintf('ligne %d : externalRef « %s » est dupliqué dans ce fichier.', $line, $data->externalRef);
            } elseif ($data->code !== null && $codeCounts[ProductCodeReservation::key($data->code)] > 1) {
                $errors[$line] = sprintf('ligne %d : code « %s » est dupliqué dans ce fichier.', $line, $data->code);
            } else {
                $message = $this->checkRow($data, $establishment);
                if ($message !== null) {
                    $errors[$line] = $message;
                }
            }
        }

        return $errors;
    }

    public function apply(array $rows, ImportBatch $batch): int
    {
        $establishment = $batch->getEstablishment();
        \assert($establishment instanceof Etablissement);
        $this->resetCaches();

        $reads = [];
        $fileCodes = [];
        foreach ($rows as $row) {
            $read = $this->reader->read($row);
            if (!$read instanceof ProductRowData) {
                throw new UnprocessableEntityHttpException($read);
            }
            $reads[] = $read;
            if ($read->code !== null) {
                $fileCodes[] = $read->code;
            }
        }
        $reservation = new ProductCodeReservation($fileCodes);

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $report = [];
        $now = new \DateTimeImmutable();
        foreach ($reads as $data) {
            $known = $this->lookup->findKnownProduct($establishment, $data->externalRef);
            if ($known !== null && $this->isSkipped($known)) {
                ++$skipped;
                $report[$data->lineNumber] = sprintf('ligne %d : ignorée (produit déjà publié, archivé ou hors établissement).', $data->lineNumber);

                continue;
            }

            $category = $this->resolveCategory($data, $establishment);

            if ($known?->product !== null) {
                // Rejeu d'un brouillon : ni type, ni code, ni importBatchRef.
                $this->assembler->update($known->product, $data, $category);
                $ref = $this->em->getRepository(ImportedEntityRef::class)->find($known->refId);
                if ($ref instanceof ImportedEntityRef) {
                    $ref->setImportBatchRef($batch->getId());
                    $ref->setUpdatedAt($now);
                }
                ++$updated;
                $report[$data->lineNumber] = sprintf('ligne %d : produit mis à jour, code %s.', $data->lineNumber, $known->product->getCode());

                continue;
            }

            if ($known !== null) {
                // Le produit derrière la référence a disparu : on supprime la référence (l'unicité porte sur
                // établissement + type + externalRef) puis on recrée les deux. Flush : la suppression doit
                // précéder l'insertion de la nouvelle référence.
                $stale = $this->em->getRepository(ImportedEntityRef::class)->find($known->refId);
                if ($stale instanceof ImportedEntityRef) {
                    $this->em->remove($stale);
                    $this->em->flush();
                }
            }

            $type = $this->findType($data->typeCode)
                ?? throw new UnprocessableEntityHttpException(sprintf('ligne %d : type inconnu.', $data->lineNumber));

            if ($data->code !== null) {
                // Entre la validation et l'application, un autre produit a pu prendre ce code.
                if ($this->lookup->isCodeTaken($data->code)) {
                    throw new UnprocessableEntityHttpException(sprintf('ligne %d : le code « %s » est indisponible.', $data->lineNumber, $data->code));
                }
                $code = $data->code;
            } else {
                // Le générateur ne voit pas les produits non encore écrits de ce lot : la réserve garde les codes
                // déjà tirés et ceux que le fichier fournit.
                $code = $reservation->allocate(fn (): string => $this->codeGenerator->generer());
            }

            $product = $this->assembler->create($data, $type, $code, $category, $establishment, $batch->getId());
            $this->em->persist($product);
            $this->em->persist(new ImportedEntityRef($establishment, ImportType::Products, $data->externalRef, $product->getId(), $batch->getId()));
            ++$created;
            $report[$data->lineNumber] = sprintf('ligne %d : produit créé, code %s.', $data->lineNumber, $code);
        }

        $report[0] = sprintf('%d produit(s) créé(s), %d mis à jour, %d ignoré(s).', $created, $updated, $skipped);
        ksort($report);
        $batch->setReport($report);

        return $created;
    }

    public function countCreated(Uuid $batchId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Produit::class, 'p')
            ->andWhere('p.importBatchRef = :batchId')
            ->setParameter('batchId', $batchId, 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function isReferenced(Uuid $batchId): bool
    {
        return $this->batchIsReferenced($batchId, false);
    }

    /**
     * `RevertImportBatchProcessor` appelle `isReferenced()` HORS transaction, puis `revert()` DANS une autre :
     * entre les deux, un produit peut être publié ou vendu. On refait donc le contrôle ici, dans la
     * transaction de suppression, après un `SELECT … FOR UPDATE` sur les produits du lot : un `UPDATE`
     * concurrent (publication) ou l'insertion d'une ligne à clé étrangère (tarif…) attend la fin de cette
     * transaction. Les colonnes « nues » (ligne de vente…) n'ont pas de clé étrangère : le verrou ne les
     * arrête pas, la fenêtre se réduit à la durée de cette transaction.
     *
     * @throws ConflictHttpException si un produit du lot a servi
     */
    public function revert(Uuid $batchId): void
    {
        // Le 409 est levé APRÈS la transaction : une exception levée dans la closure de `wrapInTransaction`
        // ferme l'EntityManager.
        $referenced = $this->em->wrapInTransaction(function () use ($batchId): bool {
            // Le verrou est la toute première lecture de la transaction (voir `batchIsReferenced`).
            if ($this->batchIsReferenced($batchId, true)) {
                return true;
            }

            // Cascade remove : carte et formule ; les jointures M2M (établissements, catégories) partent avec le produit.
            foreach ($this->em->getRepository(Produit::class)->findBy(['importBatchRef' => $batchId]) as $product) {
                foreach ($this->em->getRepository(ImportedEntityRef::class)->findBy(['type' => ImportType::Products, 'targetId' => $product->getId()]) as $ref) {
                    $this->em->remove($ref);
                }
                $this->em->remove($product);
            }

            return false;
        });

        if ($referenced) {
            throw new ConflictHttpException(self::CONFLICT_MESSAGE);
        }
    }

    /**
     * Une ligne sautée dans `apply()` : produit publié ou archivé, ou n'étant plus à cet établissement seul.
     * Seule méthode à décider (l'étape 8 en tire ses avertissements).
     */
    private function isSkipped(KnownProduct $known): bool
    {
        if ($known->outsideEstablishment) {
            return true;
        }

        return $known->product !== null && $known->product->getStatut() !== StatutProduit::Brouillon;
    }

    private function checkRow(ProductRowData $data, Etablissement $establishment): ?string
    {
        $line = $data->lineNumber;
        $known = $this->lookup->findKnownProduct($establishment, $data->externalRef);
        if ($known !== null && $this->isSkipped($known)) {
            return null;
        }

        if ($known?->product !== null) {
            // Rejeu : type et code du fichier sont ignorés, on juge les facettes sur le type réel du produit.
            $type = $known->product->getType();
            $checkCode = false;
        } else {
            $type = $this->findType($data->typeCode);
            $checkCode = true;
            if ($type === null) {
                $this->typeCodes ??= $this->lookup->listTypeCodes();

                return sprintf('ligne %d : type « %s » inconnu (types existants : %s).', $line, $data->typeCode, implode(', ', $this->typeCodes));
            }
        }

        if ($type !== null) {
            // On travaille sur la valeur en base (`getCode()`), jamais sur la saisie.
            $typeCode = $type->getCode();
            if ($data->hasCardData() && !$type->aFacette(TypeProduit::FACETTE_CARNET)) {
                return sprintf('ligne %d : entreesPayees, entreesCreditees et validiteJours ne s\'appliquent pas au type « %s » (pas de carte).', $line, $typeCode);
            }
            if ($data->periodicity !== null && !$type->aFacette(TypeProduit::FACETTE_FORMULE)) {
                return sprintf('ligne %d : periodicite ne s\'applique pas au type « %s » (pas de formule).', $line, $typeCode);
            }
        }

        if ($data->accountingCategoryLabel !== null) {
            $result = $this->lookupCategory($data->accountingCategoryLabel, $establishment);
            if ($result->status === CategoryLookupStatus::NotFound) {
                return sprintf('ligne %d : categorieComptable « %s » est introuvable.', $line, $data->accountingCategoryLabel);
            }
            if ($result->status === CategoryLookupStatus::Ambiguous) {
                return sprintf('ligne %d : categorieComptable « %s » est ambiguë.', $line, $data->accountingCategoryLabel);
            }
        }

        if ($checkCode && $data->code !== null && $this->lookup->isCodeTaken($data->code)) {
            return sprintf('ligne %d : le code « %s » est indisponible.', $line, $data->code);
        }

        return null;
    }

    private function resolveCategory(ProductRowData $data, Etablissement $establishment): ?Categorie
    {
        if ($data->accountingCategoryLabel === null) {
            return null;
        }
        $result = $this->lookupCategory($data->accountingCategoryLabel, $establishment);
        if ($result->status !== CategoryLookupStatus::Found) {
            throw new UnprocessableEntityHttpException(sprintf('ligne %d : categorieComptable « %s » est introuvable ou ambiguë.', $data->lineNumber, $data->accountingCategoryLabel));
        }

        return $result->category;
    }

    private function lookupCategory(string $label, Etablissement $establishment): CategoryLookupResult
    {
        return $this->categories[$label] ??= $this->lookup->findAccountingCategory($label, $establishment);
    }

    private function findType(string $code): ?TypeProduit
    {
        if (!\array_key_exists($code, $this->types)) {
            $this->types[$code] = $this->lookup->findType($code);
        }

        return $this->types[$code];
    }

    private function resetCaches(): void
    {
        $this->types = [];
        $this->typeCodes = null;
        $this->categories = [];
    }

    /**
     * Un produit du lot a-t-il servi ? Vrai si l'un d'eux : n'est plus en brouillon ; n'est plus rattaché à
     * l'établissement du lot et à lui seul ; est vu par `ReverseReferenceChecker` (associations Doctrine) ;
     * ou par `ProductReferenceChecker` (colonnes nues). Lectures scalaires, donc fraîches : jamais l'état
     * d'une entité déjà en mémoire. Lot ou établissement introuvable alors qu'il y a des produits : vrai (échec fermé).
     */
    private function batchIsReferenced(Uuid $batchId, bool $lock): bool
    {
        // Première requête, avant toute autre lecture : avec `$lock`, le verrou précède le contrôle.
        $metadata = $this->em->getClassMetadata(Produit::class);
        $connection = $this->em->getConnection();
        $sql = sprintf(
            'SELECT %s AS id, %s AS statut FROM %s WHERE %s = ?%s',
            $connection->quoteSingleIdentifier($metadata->getColumnName('id')),
            $connection->quoteSingleIdentifier($metadata->getColumnName('statut')),
            $connection->quoteSingleIdentifier($metadata->getTableName()),
            $connection->quoteSingleIdentifier($metadata->getColumnName('importBatchRef')),
            $lock ? ' FOR UPDATE' : '',
        );
        /** @var list<array{id: string, statut: string}> $rows */
        $rows = $connection->fetchAllAssociative($sql, [$batchId->toBinary()], [ParameterType::BINARY]);
        if ($rows === []) {
            return false;
        }

        $batch = $this->em->getRepository(ImportBatch::class)->find($batchId);
        $establishmentId = $batch?->getEstablishment()?->getId();
        if ($establishmentId === null) {
            return true;
        }

        $ids = [];
        foreach ($rows as $row) {
            if ($row['statut'] !== StatutProduit::Brouillon->value) {
                return true;
            }
            $ids[$row['id']] = Uuid::fromBinary($row['id']);
        }

        /** @var list<array{pid: Uuid, eid: Uuid}> $links */
        $links = $this->em->createQuery(
            'SELECT p.id AS pid, e.id AS eid FROM ' . Produit::class . ' p JOIN p.etablissements e WHERE p.importBatchRef = :batch',
        )->setParameter('batch', $batchId, 'uuid')->getResult();
        $attached = [];
        foreach ($links as $link) {
            $attached[$link['pid']->toBinary()][] = $link['eid'];
        }
        foreach (array_keys($ids) as $binary) {
            $list = $attached[$binary] ?? [];
            if (\count($list) !== 1 || !$list[0]->equals($establishmentId)) {
                return true;
            }
        }

        $list = array_values($ids);

        return $this->reverseChecker->isAnyReferenced(Produit::class, $list)
            || $this->referenceChecker->isAnyReferenced($list);
    }
}
