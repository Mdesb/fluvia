<?php

declare(strict_types=1);

namespace App\Offre\Service;

/**
 * Projection du libellé de recherche d'un produit (`libelleRecherche`) : les valeurs de toutes les
 * langues, jointes par un espace, tronquées à 512 caractères ; `null` quand il n'y a aucun libellé.
 *
 * Service pur, partagé par `ProduitProcessor` (écran, API) et `ProductRowImporter` (reprise) pour
 * qu'aucun des deux ne dérive de l'autre.
 */
final class SearchLabelProjector
{
    private const MAX_LENGTH = 512;

    /**
     * @param array<string, mixed> $libelle libellés indexés par langue
     */
    public function project(array $libelle): ?string
    {
        $valeurs = array_values($libelle);
        if ($valeurs === []) {
            return null;
        }

        return mb_substr(implode(' ', array_map('strval', $valeurs)), 0, self::MAX_LENGTH);
    }
}
