<?php

declare(strict_types=1);

namespace App\Acces\Adapter;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\Support;
use App\Acces\Service\ClientCardPerimeter;
use App\Securite\Entity\Utilisateur;
use App\Vente\Adapter\RechercheSupportParSupport;
use App\Vente\Port\RechercheSupportInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\Uuid;

/**
 * Recherche d'un client par n° de carte (CQ-0, G-7, D-9) : d'abord le porteur du droit appairé au
 * support (support → appairage ACTIF → `DroitAcces.holder`), puis, à défaut, la vente d'origine.
 *
 * Un appairage révoqué ne désigne plus personne ; une carte d'un établissement non lisible non plus. Le résultat n'est qu'un identifiant : les appelants
 * le recontrôlent contre le groupe de l'appelant (`CustomerScope`, `RattacherSupportProcessor`).
 */
final class CardHolderSupportSearch implements RechercheSupportInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RechercheSupportParSupport $fallback,
        private readonly ClientCardPerimeter $perimeter,
        private readonly Security $security,
    ) {
    }

    public function clientPourSupport(string $identifiant): ?Uuid
    {
        $identifiant = trim($identifiant);
        if ($identifiant === '') {
            return null;
        }

        $support = $this->em->getRepository(Support::class)->findOneBy(['identifiant' => $identifiant]);
        if ($support instanceof Support) {
            $pairing = $this->em->getRepository(Appairage::class)->findOneBy(['support' => $support, 'actif' => true]);
            $right = $pairing?->getDroit();
            $holder = $right?->getHolder();
            if ($holder !== null && $this->canRead($right->getEtablissement()?->getId(), $holder->getGroupe())) {
                return $holder->getId();
            }
        }

        return $this->fallback->clientPourSupport($identifiant);
    }

    /**
     * Le porteur ne se révèle que si l'appelant lit les cartes de l'établissement du droit (`acces.lire`),
     * comme `GET /clients/{id}/cartes`. Sans utilisateur ou hors périmètre : on retombe sur la vente,
     * sans rien dire de la carte.
     */
    private function canRead(?Uuid $establishmentId, ?\App\Organisation\Entity\Groupe $group): bool
    {
        $user = $this->security->getUser();
        if (!$user instanceof Utilisateur || $establishmentId === null || $group === null) {
            return false;
        }
        foreach ($this->perimeter->establishments($user, $group, 'lire') as $establishment) {
            if ((string) $establishment->getId() === (string) $establishmentId) {
                return true;
            }
        }

        return false;
    }
}
