<?php

declare(strict_types=1);

namespace App\Import\Enum;

/** Issue de la recherche d'une catégorie comptable par libellé. */
enum CategoryLookupStatus: string
{
    case Found = 'found';
    case NotFound = 'not_found';
    case Ambiguous = 'ambiguous';
}
