<?php

declare(strict_types=1);

namespace App\Sepa\Enum;

/**
 * Statut d'une ligne de remise SEPA : `preparee` -> `transmise` -> `confirmee` | `rejetee`
 * (+ `annulee` quand la remise est annulée avant son dépôt). Seule une ligne `annulee` libère
 * son échéance d'origine ; toute autre, `rejetee` comprise (pas de représentation automatique : Réservation et
 * CardFallback ne portent aucun état de rejet), la retient (plan sepa-raccordement-bancaire P1/P2).
 */
enum SepaLineStatus: string
{
    case Preparee = 'preparee';
    case Transmise = 'transmise';
    case Confirmee = 'confirmee';
    case Rejetee = 'rejetee';
    case Annulee = 'annulee';
}
