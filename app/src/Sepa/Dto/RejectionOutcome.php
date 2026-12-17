<?php

declare(strict_types=1);

namespace App\Sepa\Dto;

use App\Recouvrement\Entity\IncidentImpaye;
use App\Sepa\Entity\RejetSepa;

/**
 * Ce que `RejectionApplier::apply()` a fait d'un rejet, dit par celui qui vient d'agir (jamais deviné après coup) :
 *  - `impaye_ouvert`        : un impayé est ouvert (et ses effets : accès, représentation) ;
 *  - `impaye_deja_ouvert`   : un impayé non soldé existait déjà pour cette échéance et ce redevable ;
 *  - `redevable_non_resolu` : le rejet est enregistré, mais personne à recouvrer (échéance abandonnée, client absent…) ;
 *  - `deja_applique`        : la ligne était déjà rejetée, ce rejeu n'a rien écrit.
 */
final class RejectionOutcome
{
    public const INCIDENT_OPENED = 'impaye_ouvert';
    public const INCIDENT_ALREADY_OPEN = 'impaye_deja_ouvert';
    public const NO_DEBTOR = 'redevable_non_resolu';
    public const ALREADY_APPLIED = 'deja_applique';

    /** @param self::* $followUp */
    public function __construct(
        public readonly RejetSepa $rejection,
        public readonly string $followUp,
        public readonly ?IncidentImpaye $incident,
        /** Ce que l'extourne n'a pas fait comme prévu, à montrer à l'exploitant (nul : rien à signaler). */
        public readonly ?string $warning = null,
    ) {
    }

    public function alreadyApplied(): bool
    {
        return self::ALREADY_APPLIED === $this->followUp;
    }
}
