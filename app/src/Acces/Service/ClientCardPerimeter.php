<?php

declare(strict_types=1);

namespace App\Acces\Service;

use App\Organisation\Entity\Etablissement;
use App\Organisation\Entity\Groupe;
use App\Organisation\Entity\Region;
use App\Securite\Entity\Utilisateur;
use App\Securite\Service\CalculateurDroits;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Quels établissements du groupe d'un client l'appelant peut-il lire côté Accès (CQ-0, D-4) ?
 *
 * Le client est partagé par tout le groupe ; une carte, elle, appartient à UN établissement. La
 * permission se juge donc établissement par établissement, comme `VerifierChaineProcessor` : les
 * codes sont recalculés contre l'établissement visé (`codesEffectifs`), jamais lus dans l'en-tête
 * `X-Etablissement`.
 *
 * Coût : 1 requête pour lister les établissements du groupe, puis ~3 par établissement
 * (`codesEffectifs`). Linéaire en N, assumé : un groupe compte quelques dizaines de sites.
 */
final class ClientCardPerimeter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CalculateurDroits $calculator,
    ) {
    }

    /**
     * @return list<Etablissement> les établissements du groupe où l'appelant porte `acces.<action>`
     */
    public function establishments(Utilisateur $user, Groupe $group, string $action = 'lire'): array
    {
        /** @var list<Etablissement> $all */
        $all = $this->em->createQuery(
            'SELECT e FROM ' . Etablissement::class . ' e INNER JOIN ' . Region::class . ' reg WITH reg = e.region '
            . 'WHERE IDENTITY(reg.groupe) = :groupe',
        )
            ->setParameter('groupe', $group->getId(), 'uuid')
            ->getResult();

        $allowed = [];
        foreach ($all as $establishment) {
            $codes = $this->calculator->codesEffectifs($user, $establishment->getId());
            if ($this->calculator->autorise($codes, 'acces', $action)) {
                $allowed[] = $establishment;
            }
        }

        return $allowed;
    }
}
