<?php

declare(strict_types=1);

namespace App\Import\Dto;

use App\Offre\Enum\Canal;
use App\Offre\Enum\PeriodiciteFormule;

/**
 * Valeurs typées d'une ligne `products`, produites par `ProductRowReader` (contrôle syntaxique seul :
 * ni type, ni catégorie, ni code ne sont confrontés à la base ici).
 */
final class ProductRowData
{
    /** @param list<Canal> $channels */
    public function __construct(
        public readonly int $lineNumber,
        public readonly string $externalRef,
        public readonly string $label,
        public readonly string $typeCode,
        public readonly ?string $code,
        public readonly ?string $accountingCategoryLabel,
        public readonly array $channels,
        public readonly ?string $description,
        public readonly ?int $paidEntries,
        public readonly ?int $creditedEntries,
        public readonly ?int $validityDays,
        public readonly ?PeriodiciteFormule $periodicity,
    ) {
    }

    /** Une colonne de carte est renseignée (la carte n'est créée que si le type a la facette). */
    public function hasCardData(): bool
    {
        return $this->paidEntries !== null;
    }
}
