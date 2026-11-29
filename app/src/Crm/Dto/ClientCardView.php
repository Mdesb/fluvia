<?php

declare(strict_types=1);

namespace App\Crm\Dto;

/**
 * Une carte ou un titre d'accès rattaché à une fiche client, tel que la fiche l'affiche (CQ-0, G-5).
 *
 * Ne porte AUCUNE donnée du client : c'est le client qui désigne la carte, jamais l'inverse.
 * `state` : `active` | `expired` | `blocked`.
 */
final readonly class ClientCardView
{
    public function __construct(
        public ?string $supportNumber,
        public ?string $productLabel,
        public string $establishmentId,
        public string $establishmentName,
        public ?\DateTimeImmutable $windowStart,
        public ?\DateTimeImmutable $windowEnd,
        public ?int $creditRemaining,
        public string $state,
        public string $rightId,
    ) {
    }
}
