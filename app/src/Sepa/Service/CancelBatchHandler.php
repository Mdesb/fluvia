<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Annule une remise `generee` ou `validee` et TOUTES ses lignes (`annulee`) : seule une ligne annulée libère
 * son échéance pour la génération suivante (plan P2, §8). Une remise déjà déposée ne s'annule plus (409).
 * Idempotent sur une remise déjà annulée.
 */
final class CancelBatchHandler
{
    public function __construct(private readonly BatchActionRunner $runner)
    {
    }

    public function cancel(RemiseSepa $remise): RemiseSepa
    {
        return $this->runner->run($remise, 'sepa.remise_annulee', static function (RemiseSepa $r): bool {
            if (StatutRemiseSepa::Annulee === $r->getStatut()) {
                return false;
            }
            if (!\in_array($r->getStatut(), [StatutRemiseSepa::Generee, StatutRemiseSepa::Validee], true)) {
                throw new ConflictHttpException(sprintf('Seule une remise générée ou validée s\'annule ; celle-ci est « %s » (déjà déposée).', $r->getStatut()->value));
            }
            foreach ($r->getLignes() as $ligne) {
                $ligne->setStatut(SepaLineStatus::Annulee);
            }
            $r->setStatut(StatutRemiseSepa::Annulee);

            return true;
        });
    }
}
