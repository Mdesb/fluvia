<?php

declare(strict_types=1);

namespace App\Sepa\Dto;

use Symfony\Component\Uid\Uuid;

/**
 * État COURANT d'une échéance d'origine, lu par la verticale au moment de « Valider » et de « J'ai
 * déposé le fichier » (plan sepa-raccordement-bancaire §8). Sert à revérifier une ligne préparée
 * plusieurs jours plus tôt : l'échéance est-elle toujours due, au même montant, sur le même mandat ?
 */
final class DueState
{
    public function __construct(
        public readonly string $referenceOrigine,
        /** Mandat que la verticale prélèverait AUJOURD'HUI pour cette échéance (`null` : aucun). */
        public readonly ?Uuid $mandatId,
        public readonly int $montantCentimes,
        /** Vrai quand l'échéance serait encore proposée à une remise pour cette date. */
        public readonly bool $stillDue,
        /** Pourquoi elle ne l'est plus (renseigné quand `stillDue` est faux). */
        public readonly ?string $reason = null,
    ) {
    }
}
