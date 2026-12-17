<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\SeqTpSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * « J'ai déposé le fichier » : `validee` -> `transmise` (connecteur fichiers seulement). Revérifie les lignes
 * une dernière fois (§8), passe les lignes `transmise`, marque les échéances d'origine transmises (monotone,
 * bornée à l'établissement) et pose la `sequenceCourante` des mandats : PRÉSENTER, c'est ici, pas préparer.
 * Le compteur de collectes réussies ne bouge pas (confirmation, étape 7). Idempotent sur une remise déjà transmise.
 */
final class DeclareBatchDepositHandler
{
    public function __construct(
        private readonly BatchActionRunner $runner,
        private readonly BatchRevalidator $revalidator,
        private readonly CompositeEcheanceSepaSource $source,
        private readonly ConnectorResolver $connectorResolver,
    ) {
    }

    public function declareDeposit(RemiseSepa $remise): RemiseSepa
    {
        return $this->runner->run($remise, 'sepa.remise_deposee', function (RemiseSepa $r): bool {
            if (StatutRemiseSepa::Transmise === $r->getStatut()) {
                return false;
            }
            $etablissement = $r->getEtablissement();
            if (null === $etablissement || !$this->connectorResolver->kindFor($etablissement)->isManualDeposit()) {
                throw new ConflictHttpException('« J\'ai déposé le fichier » ne vaut que pour le connecteur fichiers : ce raccordement transmet lui-même.');
            }
            if (StatutRemiseSepa::Validee !== $r->getStatut()) {
                throw new ConflictHttpException(sprintf('Seule une remise validée se dépose (validez-la d\'abord) ; celle-ci est « %s ».', $r->getStatut()->value));
            }
            $this->revalidator->assertCurrent($r);

            $references = [];
            /** @var array<string, array{0: \App\Sepa\Entity\MandatSepa, 1: SeqTpSepa}> $sequences */
            $sequences = [];
            foreach ($r->getLignes() as $ligne) {
                if (SepaLineStatus::Preparee !== $ligne->getStatut()) {
                    continue;
                }
                $ligne->setStatut(SepaLineStatus::Transmise);
                if (null !== $ligne->getReferenceOrigine()) {
                    $references[] = $ligne->getReferenceOrigine();
                }
                // ⚠ `sequenceCourante` dit où en est la série du mandat : un prélèvement isolé (OOFF) n'en fait pas
                // partie, et l'ordre des lignes d'une collection n'est pas défini. Plusieurs lignes d'un même mandat :
                // la plus avancée (FNAL > RCUR > FRST), quel que soit l'ordre.
                $mandat = $ligne->getMandat();
                if (null !== $mandat && SeqTpSepa::Ooff !== $ligne->getSeqTp()) {
                    $cle = (string) $mandat->getId();
                    if (!isset($sequences[$cle]) || self::rank($ligne->getSeqTp()) > self::rank($sequences[$cle][1])) {
                        $sequences[$cle] = [$mandat, $ligne->getSeqTp()];
                    }
                }
            }
            foreach ($sequences as [$mandat, $seqTp]) {
                $mandat->setSequenceCourante($seqTp);
            }
            $this->source->marquerTransmises($etablissement, $r, $references);
            $r->setStatut(StatutRemiseSepa::Transmise)->setTransmiseLe(new \DateTimeImmutable());

            return true;
        });
    }

    private static function rank(SeqTpSepa $seqTp): int
    {
        return match ($seqTp) {
            SeqTpSepa::Fnal => 3,
            SeqTpSepa::Rcur => 2,
            default => 1,
        };
    }
}
