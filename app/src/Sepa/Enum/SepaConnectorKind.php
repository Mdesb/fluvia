<?php

declare(strict_types=1);

namespace App\Sepa\Enum;

/**
 * Raccordement bancaire d'un établissement (plan sepa-raccordement-bancaire P8). Lot 1 : `Files`
 * seul (l'exploitant dépose le pain.008 et rapporte les retours à la main). Stripe (lot 2) et EBICS
 * (lot 3) s'ajouteront ici et par colonnes nullables sur `sepa_connector_config`, sans migration
 * destructive.
 */
enum SepaConnectorKind: string
{
    case Files = 'files';

    /** Vrai quand un humain dépose le fichier lui-même : « validée » ne vaut alors pas « transmise ». */
    public function isManualDeposit(): bool
    {
        return match ($this) {
            self::Files => true,
        };
    }
}
