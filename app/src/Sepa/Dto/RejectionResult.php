<?php

declare(strict_types=1);

namespace App\Sepa\Dto;

/**
 * Réponse d'une verticale à `EcheanceSepaSource::marquerRejetee()`. Trois cas qu'un simple `null`
 * confondait :
 *  - `notMine()`      : la référence n'est pas celle de cette verticale, pour cet établissement ;
 *  - `withoutDebtor()`: la référence est la sienne, mais il n'y a (plus) personne à recouvrer
 *                       (échéance déjà rejetée, annulée, gelée, client absent) ;
 *  - `withDebtor()`   : la référence est la sienne et le redevable est rendu.
 */
final class RejectionResult
{
    private function __construct(
        public readonly bool $recognized,
        public readonly ?DebtorRef $debtor,
    ) {
    }

    public static function notMine(): self
    {
        return new self(false, null);
    }

    public static function withoutDebtor(): self
    {
        return new self(true, null);
    }

    public static function withDebtor(DebtorRef $debtor): self
    {
        return new self(true, $debtor);
    }
}
