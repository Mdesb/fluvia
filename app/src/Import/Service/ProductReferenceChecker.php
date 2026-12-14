<?php

declare(strict_types=1);

namespace App\Import\Service;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * « Ce produit a-t-il servi quelque part que Doctrine ne voit pas ? » — le complément de
 * `ReverseReferenceChecker` pour l'annulation d'une reprise de produits (G-7).
 *
 * `ReverseReferenceChecker` ne suit que les associations `ManyToOne`/`OneToOne` déclarées. Or de
 * nombreux modules désignent un produit par une colonne nue (`Uuid` sans association, D2 : pas de
 * couplage entre modules) ou par une liste JSON d'identifiants. Supprimer un produit ainsi désigné
 * laisserait une vente, un droit d'accès ou une zone qui pointent dans le vide.
 *
 * LA LISTE EST ÉCRITE ICI, COUPLE CLASSE/CHAMP, ET NE SE DEVINE PAS. Le nom de table et de colonne, eux,
 * sont lus dans les métadonnées Doctrine (jamais écrits à la main). Une colonne ajoutée plus tard par un
 * autre module n'est pas vue d'elle-même : le test de complétude (`ProductReferenceCheckerTest`) échoue
 * quand une colonne `Uuid` ou JSON au nom évocateur n'est ni ici ni dans ses exclusions commentées.
 *
 * - `uuid` : `WHERE colonne IN (…)` ;
 * - `json` : `WHERE LOWER(colonne) LIKE :needle` (insensible à la casse), l'identifiant au format RFC 4122 entre guillemets (tel que
 *   `json_encode` l'écrit pour une chaîne). Le paramètre est lié, jamais concaténé dans le SQL.
 *   Le `LIKE` couvre aussi un objet JSON qui porte la liste dans une clé (`{"produits":[…]}`).
 *
 * Aucun message n'est produit ici : l'appelant répond 409 sans citer la table ni le produit.
 */
final class ProductReferenceChecker
{
    public const KIND_UUID = 'uuid';
    public const KIND_JSON = 'json';

    /**
     * Colonnes qui désignent un produit sans association Doctrine : `[classe, champ, forme]`.
     *
     * @var list<array{0: class-string, 1: string, 2: string}>
     */
    public const REFERENCES = [
        [\App\Vente\Entity\LigneVente::class, 'produit', self::KIND_UUID],
        [\App\Acces\Entity\DroitAcces::class, 'produitRef', self::KIND_UUID],
        [\App\Acces\Entity\ProductAccessZone::class, 'productRef', self::KIND_UUID],
        [\App\Compta\Entity\EtalementPca::class, 'produit', self::KIND_UUID],
        [\App\Reporting\Entity\Mesure::class, 'produit', self::KIND_UUID],
        [\App\Padel\Entity\ParametragePadel::class, 'produitTerrainRef', self::KIND_UUID],
        [\App\Padel\Entity\LocationMateriel::class, 'article', self::KIND_UUID],
        [\App\Patinoire\Entity\ParcPatins::class, 'produitLocationRef', self::KIND_UUID],
        [\App\Kiosk\Entity\Kiosk::class, 'productIds', self::KIND_JSON],
        [\App\Acces\Entity\SousReseau::class, 'droitsEligiblesRef', self::KIND_JSON],
        [\App\Patinoire\Entity\SaisonEphemere::class, 'catalogueAssocie', self::KIND_JSON],
        [\App\Caisse\Entity\PointDeVente::class, 'favoris', self::KIND_JSON],
        [\App\Offre\Entity\Promotion::class, 'eligibilite', self::KIND_JSON],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Tranche de paramètres par requête : borne la taille du SQL sur un gros lot. */
    private const CHUNK = 200;

    public function isReferenced(Uuid $productId): bool
    {
        return $this->isAnyReferenced([$productId]);
    }

    /**
     * Un des produits a-t-il servi ? Une requête par colonne et par tranche, pas une par produit : un
     * lot de N produits coûte ⌈N/200⌉ × 13 requêtes, au lieu de N × 13 balayages de la table des ventes.
     *
     * @param list<Uuid> $productIds
     */
    public function isAnyReferenced(array $productIds): bool
    {
        if ($productIds === []) {
            return false;
        }

        $connection = $this->em->getConnection();

        foreach (self::REFERENCES as [$class, $field, $kind]) {
            $metadata = $this->em->getClassMetadata($class);
            $table = $connection->quoteSingleIdentifier($metadata->getTableName());
            $column = $connection->quoteSingleIdentifier($metadata->getColumnName($field));

            foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
                if ($kind === self::KIND_UUID) {
                    $sql = sprintf(
                        'SELECT 1 FROM %s WHERE %s IN (%s) LIMIT 1',
                        $table,
                        $column,
                        implode(', ', array_fill(0, \count($chunk), '?')),
                    );
                    $params = array_map(static fn (Uuid $id): string => $id->toBinary(), $chunk);
                    $types = array_fill(0, \count($chunk), ParameterType::BINARY);
                } else {
                    // Colonnes JSON en collation binaire (utf8mb4_bin) : un identifiant écrit en
                    // majuscules (« ABCDEF01-… », accepté par Uuid::isValid et relu par
                    // Uuid::fromString) échapperait à un LIKE sensible à la casse. On compare donc
                    // en minuscules des deux côtés.
                    $sql = sprintf(
                        'SELECT 1 FROM %s WHERE %s LIMIT 1',
                        $table,
                        implode(' OR ', array_fill(0, \count($chunk), sprintf('LOWER(%s) LIKE ?', $column))),
                    );
                    $params = array_map(static fn (Uuid $id): string => '%"' . strtolower($id->toRfc4122()) . '"%', $chunk);
                    $types = array_fill(0, \count($chunk), ParameterType::STRING);
                }

                if ($connection->fetchOne($sql, $params, $types) !== false) {
                    return true;
                }
            }
        }

        return false;
    }
}
