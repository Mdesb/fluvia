<?php

declare(strict_types=1);

namespace App\Sepa\Enum;

/**
 * Statut d'une ligne de remise SEPA : `preparee` -> `transmise` -> `confirmee` | `rejetee`
 * (+ `annulee` quand la remise est annulée avant son dépôt). Une ligne `rejetee` ou `annulee` libère
 * son échéance d'origine ; toute autre la retient (plan sepa-raccordement-bancaire P1/P2).
 */
enum SepaLineStatus: string
{
    case Preparee = 'preparee';
    case Transmise = 'transmise';
    case Confirmee = 'confirmee';
    case Rejetee = 'rejetee';
    case Annulee = 'annulee';
}
