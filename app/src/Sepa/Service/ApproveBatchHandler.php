<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Securite\Entity\Utilisateur;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * « Valider l'envoi » : `generee` -> `validee` (plan sepa-raccordement-bancaire P9, étape 6). Revérifie chaque
 * ligne avant (§8). Rien ne passe `transmise` sans cette validation. Idempotent : valider une remise déjà validée rend la remise.
 */
final class ApproveBatchHandler
{
    public function __construct(
        private readonly BatchActionRunner $runner,
        private readonly BatchRevalidator $revalidator,
        private readonly Security $security,
    ) {
    }

    public function approve(RemiseSepa $remise): RemiseSepa
    {
        return $this->runner->run($remise, 'sepa.remise_validee', function (RemiseSepa $r): bool {
            if (StatutRemiseSepa::Validee === $r->getStatut()) {
                return false;
            }
            if (StatutRemiseSepa::Generee !== $r->getStatut()) {
                throw new ConflictHttpException(sprintf('Seule une remise générée se valide ; celle-ci est « %s ».', $r->getStatut()->value));
            }
            $this->revalidator->assertCurrent($r);

            $user = $this->security->getUser();
            $r->setStatut(StatutRemiseSepa::Validee)
                ->setValideeLe(new \DateTimeImmutable())
                ->setValideePar($user instanceof Utilisateur ? $user : null);

            return true;
        });
    }
}
