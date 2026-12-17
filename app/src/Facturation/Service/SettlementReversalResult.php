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
    /**
     * La ligne rejetée n'a produit aucun règlement sous SA référence, mais la facture porte un prélèvement non compensé d'une
     * AUTRE remise (ligne confirmée alors que la facture était déjà soldée, motif `facture_non_soldable_payee`). Rien à
     * compenser pour cette ligne : le rejet s'applique, la trace dit pourquoi et l'exploitant règle l'autre à la main.
     */
    public const OTHER_REFERENCE_UNCOMPENSATED = 'autre_reference_non_compensee';

    private function __construct(
        public readonly ?ReglementFacture $negative,
        public readonly ?string $skipReason,
        public readonly bool $reusedExistingReversal,
        /** Montant du règlement compensé (centimes) ; nul si rien n'a été compensé. */
        public readonly ?int $settlementCents = null,
        /** Identifiant du règlement compensé. */
        public readonly ?string $settlementId = null,
    ) {
    }

    public static function reversed(ReglementFacture $negative, bool $reusedExistingReversal, ?int $settlementCents = null, ?string $settlementId = null): self
    {
        return new self($negative, null, $reusedExistingReversal, $settlementCents, $settlementId);
    }

    public static function skipped(string $reason): self
    {
        return new self(null, $reason, false);
    }
}
