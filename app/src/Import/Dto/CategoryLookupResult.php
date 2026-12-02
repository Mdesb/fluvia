<?php

declare(strict_types=1);

namespace App\Import\Dto;

use App\Import\Enum\CategoryLookupStatus;
use App\Offre\Entity\Categorie;

final class CategoryLookupResult
{
    private function __construct(
        public readonly CategoryLookupStatus $status,
        public readonly ?Categorie $category,
    ) {
    }

    public static function found(Categorie $category): self
    {
        return new self(CategoryLookupStatus::Found, $category);
    }

    public static function notFound(): self
    {
        return new self(CategoryLookupStatus::NotFound, null);
    }

    public static function ambiguous(): self
    {
        return new self(CategoryLookupStatus::Ambiguous, null);
    }
}
