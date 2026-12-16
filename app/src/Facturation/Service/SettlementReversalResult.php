<?php

declare(strict_types=1);

namespace App\Facturation\Service;

use App\Facturation\Entity\ReglementFacture;

/**
 * Issue de {@see SettlementReversalHandler::reverse()} : ce qui a été posé, ou la raison pour laquelle rien ne l'a été.
 * Un rejet qui ne compense rien doit TOUJOURS se dire (jamais un `null` muet).
 */
final class SettlementReversalResult
{
    public const ALREADY_COMPENSATED = 'deja_compense';
    public const NO_SETTLEMENT = 'aucun_reglement_a_compenser';

    private function __construct(
        public readonly ?ReglementFacture $negative,
        public readonly ?string $skipReason,
        public readonly bool $reusedExistingReversal,
    ) {
    }

    public static function reversed(ReglementFacture $negative, bool $reusedExistingReversal): self
    {
        return new self($negative, null, $reusedExistingReversal);
    }

    public static function skipped(string $reason): self
    {
        return new self(null, $reason, false);
    }
}
