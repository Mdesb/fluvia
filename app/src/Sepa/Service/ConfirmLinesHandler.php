<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Event\EcheancesCollecteesEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * « Confirmer l'encaissement » (plan sepa-raccordement-bancaire P3, étape 7) : l'exploitant atteste avoir vu l'argent
 * sur son relevé. C'est LE SEUL ENDROIT où l'encaissement s'écrit (G-1) : lignes `transmise` -> `confirmee`, compteur
 * de collectes réussies du mandat +1 (par ligne : `SeqTpResolver` en déduit RCUR pour la remise suivante), échéances
 * d'origine `prelevee` (port, borné à l'établissement), puis `EcheancesCollecteesEvent` — Facturation solde la facture et
 * écrit 512/411. La remise passe `confirmee` quand plus aucune de ses lignes n'est `transmise`.
 *
 * Toutes les lignes `transmise` de la remise, ou une sélection (`$lineIds`). Idempotent : une ligne déjà `confirmee` est
 * sautée, rien n'est rejoué (ni compteur, ni événement) et aucun audit n'est écrit. Sous le verrou d'établissement
 * (`BatchActionRunner`) : deux confirmations simultanées se suivent, la seconde relit l'état de la première.
 * Aucune revérification des lignes ici : le prélèvement est parti, ce qui change n'a plus d'effet sur lui.
 */
final class ConfirmLinesHandler
{
    public function __construct(
        private readonly BatchActionRunner $runner,
        private readonly CompositeEcheanceSepaSource $source,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /** @param list<string>|null $lineIds identifiants de lignes de CETTE remise ; null = toutes les lignes `transmise` */
    public function confirm(RemiseSepa $remise, ?array $lineIds = null): RemiseSepa
    {
        return $this->runner->run($remise, 'sepa.encaissement_confirme', function (RemiseSepa $r) use ($lineIds): bool|array {
            if (!\in_array($r->getStatut(), [StatutRemiseSepa::Transmise, StatutRemiseSepa::Confirmee], true)) {
                throw new ConflictHttpException(sprintf('Seule une remise transmise se confirme ; celle-ci est « %s ».', $r->getStatut()->value));
            }
            $etablissement = $r->getEtablissement();
            if (null === $etablissement) {
                throw new UnprocessableEntityHttpException('Remise sans établissement.');
            }

            /** @var list<LigneRemiseSepa> $aConfirmer */
            $aConfirmer = [];
            if (null !== $lineIds && \count($lineIds) > $r->getLignes()->count()) {
                throw new BadRequestHttpException('Plus de lignes demandées que la remise n\'en porte.');
            }
            if (null === $lineIds) {
                foreach ($r->getLignes() as $ligne) {
                    if (SepaLineStatus::Transmise === $ligne->getStatut()) {
                        $aConfirmer[] = $ligne;
                    }
                }
            } else {
                $parId = [];
                foreach ($r->getLignes() as $ligne) {
                    $parId[$ligne->getId()->toRfc4122()] = $ligne;
                }
                $inconnues = [];
                $refusees = [];
                foreach (array_unique(array_map(static fn (string $id): string => Uuid::fromString($id)->toRfc4122(), $lineIds)) as $id) {
                    $ligne = $parId[$id] ?? null;
                    if (null === $ligne) {
                        $inconnues[] = $id;
                    } elseif (SepaLineStatus::Transmise === $ligne->getStatut()) {
                        $aConfirmer[] = $ligne;
                    } elseif (SepaLineStatus::Confirmee !== $ligne->getStatut()) {
                        $refusees[] = sprintf('%s (« %s »)', $id, $ligne->getStatut()->value);
                    }
                }
                if ([] !== $inconnues) {
                    throw new UnprocessableEntityHttpException('Ligne(s) étrangère(s) à cette remise : ' . implode(', ', $inconnues) . '.');
                }
                if ([] !== $refusees) {
                    throw new ConflictHttpException('Seule une ligne transmise se confirme : ' . implode(', ', $refusees) . '.');
                }
            }
            if ([] === $aConfirmer) {
                return false;
            }

            $maintenant = new \DateTimeImmutable();
            $references = [];
            foreach ($aConfirmer as $ligne) {
                $ligne->setStatut(SepaLineStatus::Confirmee)->setConfirmeeLe($maintenant);
                $ligne->getMandat()?->incrementerCollectesReussies();
                if (null !== $ligne->getReferenceOrigine()) {
                    $references[] = $ligne->getReferenceOrigine();
                }
            }
            $this->source->marquerCollectees($etablissement, $r, $references);

            $reste = false;
            foreach ($r->getLignes() as $ligne) {
                if (SepaLineStatus::Transmise === $ligne->getStatut()) {
                    $reste = true;
                    break;
                }
            }
            if (!$reste) {
                $r->setStatut(StatutRemiseSepa::Confirmee);
            }

            if ([] !== $references) {
                $this->dispatcher->dispatch(new EcheancesCollecteesEvent($references, $r->getReferenceTransmission() ?? $r->getMessageId(), $etablissement->getId()));
            }

            return [
                'lignesConfirmees' => \count($aConfirmer),
                'lignesDeLaRemise' => $r->getLignes()->count(),
                'portee' => $reste ? 'partielle' : 'totale',
            ];
        });
    }
}
