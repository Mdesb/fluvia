<?php

declare(strict_types=1);

namespace App\Sepa\Dto;

/**
 * Le redevable d'une échéance rejetée, tel que la verticale d'origine le désigne au moteur de
 * recouvrement : un type de contrat (ex. `sport.abonnement_fitness`, `crm.client`) et la référence
 * opaque de ce contrat. Refuse un type ou une référence vide : un redevable sans identité ouvrirait
 * un impayé sur personne.
 */
final class DebtorRef
{
    public function __construct(
        public readonly string $type,
        public readonly string $reference,
    ) {
        if (trim($type) === '' || trim($reference) === '') {
            throw new \InvalidArgumentException('Un redevable porte un type et une référence non vides.');
        }
    }
}
