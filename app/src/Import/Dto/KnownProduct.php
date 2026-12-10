<?php

declare(strict_types=1);

namespace App\Import\Dto;

use App\Offre\Entity\Produit;
use Symfony\Component\Uid\Uuid;

/**
 * Référence d'import connue d'un établissement. `$product` n'est rendu que s'il est rattaché à cet
 * établissement **et à lui seul** ; il est nul si le produit a disparu (`$outsideEstablishment` faux)
 * ou s'il existe mais n'est plus exactement à l'établissement du lot (`$outsideEstablishment` vrai :
 * échec fermé, l'importeur l'ignore avec un avertissement sans rien révéler de plus).
 */
final class KnownProduct
{
    public function __construct(
        public readonly Uuid $refId,
        public readonly ?Produit $product,
        public readonly bool $outsideEstablishment = false,
    ) {
    }
}
