<?php

declare(strict_types=1);

namespace App\Import\Service;

use App\Import\Dto\CategoryLookupResult;
use App\Import\Dto\KnownProduct;
use App\Offre\Entity\Categorie;
use App\Offre\Entity\Produit;
use App\Offre\Entity\TypeProduit;
use App\Offre\Enum\AxeCategorie;
use App\Organisation\Entity\Etablissement;
use App\Platform\Scoping\ReferenceScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Lectures de référence de la reprise `products` — **aucune écriture**, requêtes paramétrées.
 *
 * Le cloisonnement tient ici : une catégorie n'est retenue que si elle est du socle ou locale à
 * l'établissement **du lot** (règle de `DefaultCategoryResolver::trouver`, D51/D58 : un identifiant à la
 * fois, jamais `IN`) ; une référence d'import n'est lue que pour cet établissement (D100) ; l'existence
 * d'un code, elle, est volontairement globale (l'index `uniq_produit_code` l'est) mais ne rend qu'un booléen.
 */
final class ProductImportLookup
{
    /** Valeur de `ImportType::Products` (le cas est ajouté à l'étape 6 ; la lecture ne doit pas hydrater l'enum). */
    private const REF_TYPE = 'products';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function findType(string $code): ?TypeProduit
    {
        $type = $this->em->getRepository(TypeProduit::class)->findOneBy(['code' => $code]);

        return $type instanceof TypeProduit ? $type : null;
    }

    /** @return list<string> codes des types existants, triés (message d'erreur « type inconnu ») */
    public function listTypeCodes(): array
    {
        /** @var list<array{code: string}> $rows */
        $rows = $this->em->createQuery('SELECT t.code AS code FROM ' . TypeProduit::class . ' t ORDER BY t.code ASC')->getResult();

        return array_map(static fn (array $row): string => $row['code'], $rows);
    }

    public function findAccountingCategory(string $label, Etablissement $establishment): CategoryLookupResult
    {
        $qb = $this->em->getRepository(Categorie::class)->createQueryBuilder('c')
            ->andWhere('c.axe = :axe')
            ->andWhere('c.libelle = :label')
            ->andWhere('(c.portee = :base OR IDENTITY(c.etablissement) = :establishment)')
            ->setParameter('axe', AxeCategorie::Comptable->value)
            ->setParameter('label', $label)
            ->setParameter('base', ReferenceScope::Base->value)
            ->setParameter('establishment', $establishment->getId(), 'uuid')
            ->setMaxResults(2);

        /** @var list<Categorie> $matches */
        $matches = $qb->getQuery()->getResult();

        return match (\count($matches)) {
            0 => CategoryLookupResult::notFound(),
            1 => CategoryLookupResult::found($matches[0]),
            default => CategoryLookupResult::ambiguous(),
        };
    }

    /** Vrai si le code existe pour n'importe quel produit, de n'importe quel groupe (l'index est global). */
    public function isCodeTaken(string $code): bool
    {
        $count = $this->em->createQuery('SELECT COUNT(p.id) FROM ' . Produit::class . ' p WHERE p.code = :code')
            ->setParameter('code', $code)
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /** La référence d'import `(établissement, products, externalRef)` ; `null` si elle est inconnue. */
    public function findKnownProduct(Etablissement $establishment, string $externalRef): ?KnownProduct
    {
        // Lecture scalaire : l'entité `ImportedEntityRef` ne s'hydrate qu'avec un cas d'enum existant.
        /** @var list<array{id: Uuid, targetId: Uuid}> $rows */
        $rows = $this->em->createQuery(
            'SELECT r.id AS id, r.targetId AS targetId FROM App\Import\Entity\ImportedEntityRef r'
            . ' WHERE IDENTITY(r.establishment) = :establishment AND r.type = :type AND r.externalRef = :externalRef',
        )
            ->setParameter('establishment', $establishment->getId(), 'uuid')
            ->setParameter('type', self::REF_TYPE)
            ->setParameter('externalRef', $externalRef)
            ->setMaxResults(1)
            ->getResult();

        if ($rows === []) {
            return null;
        }

        $product = $this->em->getRepository(Produit::class)->find($rows[0]['targetId']);
        if (!$product instanceof Produit) {
            return new KnownProduct($rows[0]['id'], null);
        }

        // Cloisonnement, échec fermé : rattaché à cet établissement et à lui seul (comparaison Uuid un à un, D58).
        $attached = $product->getEtablissements();
        if ($attached->count() !== 1 || !$attached->first()->getId()->equals($establishment->getId())) {
            return new KnownProduct($rows[0]['id'], null, true);
        }

        return new KnownProduct($rows[0]['id'], $product);
    }
}
