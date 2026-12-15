<?php

declare(strict_types=1);

namespace App\Sepa\Enum;

/**
 * Cycle de vie d'une remise pain.008 (générique, reprend `App\Sport\Enum\StatutRemiseSepa`).
 *
 * `brouillon` (transitoire) -> `generee` (préparée : XML prêt) -> `validee` (l'exploitant a validé)
 * -> `transmise` (le fichier est parti) -> `confirmee` (l'encaissement est confirmé). `annulee` sort
 * du cycle avant la transmission ; `echec_envoi` est réservé aux connecteurs automatiques (lots 2-3,
 * non utilisé avec le connecteur fichiers).
 *
 * ⚠ `transmise` n'est PLUS « encaissée » : l'encaissement n'est écrit qu'à la confirmation. Une remise
 * `confirmee` reprise de l'historique porte `repriseHistorique` (plan sepa-raccordement-bancaire P1/P15).
 */
enum StatutRemiseSepa: string
{
    case Brouillon = 'brouillon';
    case Generee = 'generee';
    case Validee = 'validee';
    case Transmise = 'transmise';
    case Confirmee = 'confirmee';
    case Annulee = 'annulee';
    case EchecEnvoi = 'echec_envoi';
}
