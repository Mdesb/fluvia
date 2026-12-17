<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutMandatSepa;
use App\Sepa\Exception\StaleBatchException;

/**
 * Revérifie chaque ligne d'une remise contre son échéance, à « Valider » et à « J'ai déposé le fichier »
 * (plan sepa-raccordement-bancaire §8, décision de Maxime du 15/12/2026). Une remise est préparée plusieurs
 * jours avant son dépôt ; résiliation, pause, réduction ou annulation d'échéance restent libres entre-temps,
 * mais ne doivent jamais partir à la banque. LECTURE SEULE : si une ligne a changé, `StaleBatchException`
 * (409) nomme chaque ligne et son motif, et rien n'est modifié.
 */
final class BatchRevalidator
{
    public function __construct(private readonly CompositeEcheanceSepaSource $source)
    {
    }

    public function assertCurrent(RemiseSepa $remise): void
    {
        $etablissement = $remise->getEtablissement();
        if ($etablissement === null) {
            throw new StaleBatchException([['ligne' => (string) $remise->getId(), 'reference' => null, 'motif' => 'remise sans établissement']]);
        }

        /** @var list<LigneRemiseSepa> $lignes */
        $lignes = array_values(array_filter(
            $remise->getLignes()->toArray(),
            static fn (LigneRemiseSepa $l): bool => SepaLineStatus::Preparee === $l->getStatut(),
        ));
        $references = array_values(array_unique(array_filter(
            array_map(static fn (LigneRemiseSepa $l): ?string => $l->getReferenceOrigine(), $lignes),
            static fn (?string $r): bool => null !== $r,
        )));
        // Une remise sans aucune ligne à envoyer (toutes annulées, rejetées ou déjà parties) n'est pas « à jour » : elle est vide.
        if ([] === $lignes) {
            throw new StaleBatchException([['ligne' => (string) $remise->getId(), 'reference' => null, 'motif' => 'aucune ligne à envoyer dans cette remise']]);
        }
        $states = $this->source->currentState($etablissement, $remise->getDateCollecte(), $references);

        $stale = [];
        foreach ($lignes as $ligne) {
            $motif = $this->reasonStale($ligne, $states);
            if (null !== $motif) {
                $stale[] = ['ligne' => (string) $ligne->getId(), 'reference' => $ligne->getReferenceOrigine(), 'motif' => $motif];
            }
        }

        if ([] !== $stale) {
            throw new StaleBatchException($stale);
        }
    }

    /** @param list<\App\Sepa\Dto\DueState> $states */
    private function reasonStale(LigneRemiseSepa $ligne, array $states): ?string
    {
        $mandat = $ligne->getMandat();
        if (null === $mandat || StatutMandatSepa::Actif !== $mandat->getStatut()) {
            return sprintf('mandat non actif (%s)', $mandat?->getStatut()->value ?? 'absent');
        }

        $candidates = array_values(array_filter(
            $states,
            static fn ($s): bool => $s->referenceOrigine === $ligne->getReferenceOrigine(),
        ));
        if ([] === $candidates) {
            return 'échéance d\'origine introuvable';
        }
        // Le même mandat d'abord (deux mandats d'un établissement peuvent partager une référence).
        $state = $candidates[0];
        foreach ($candidates as $candidate) {
            if (null !== $candidate->mandatId && $candidate->mandatId->equals($mandat->getId())) {
                $state = $candidate;
                break;
            }
        }

        if (!$state->stillDue) {
            return $state->reason ?? 'l\'échéance n\'est plus due';
        }
        if (null === $state->mandatId || !$state->mandatId->equals($mandat->getId())) {
            return 'le mandat de l\'échéance a changé';
        }
        if ($state->montantCentimes !== $ligne->getMontantCentimes()) {
            return sprintf('montant modifié (%s € préparés, %s € aujourd\'hui)', number_format($ligne->getMontantCentimes() / 100, 2, ',', ''), number_format($state->montantCentimes / 100, 2, ',', ''));
        }

        return null;
    }
}
