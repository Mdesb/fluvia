<?php

declare(strict_types=1);

namespace App\Acces\Adapter;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Enum\StatutProjectionDroit;
use App\Acces\Enum\TypeDroitAcces;
use App\Acces\Enum\StatutSupport;
use App\Acces\Service\ClientCardPerimeter;
use App\Crm\Dto\ClientCardView;
use App\Crm\Entity\Client;
use App\Crm\Port\ClientCardsInterface;
use App\Offre\Entity\Produit;
use App\Securite\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Les cartes d'un client (CQ-0, G-5). La requête porte sur le porteur ; le filtrage par
 * établissement se fait en PHP, sur les établissements que l'appelant lit (`ClientCardPerimeter`).
 *
 * ⚠ Aucun total, aucun compteur : une carte hors périmètre n'existe pas pour l'appelant, y compris
 * dans un nombre. Les trois états sont calculés ici, jamais exposés tels quels :
 * `blocked` (support bloqué ou droit dévalidé) l'emporte sur `expired` (fenêtre échue, ou carte à
 * entrées sans crédit).
 */
final class ClientCardsAdapter implements ClientCardsInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClientCardPerimeter $perimeter,
    ) {
    }

    public function list(Client $client, Utilisateur $user): array
    {
        $group = $client->getGroupe();
        if ($group === null) {
            return [];
        }

        $readable = [];
        foreach ($this->perimeter->establishments($user, $group, 'lire') as $establishment) {
            $readable[(string) $establishment->getId()] = $establishment;
        }
        if ($readable === []) {
            return [];
        }

        /** @var list<DroitAcces> $rights */
        $rights = $this->em->createQuery(
            'SELECT d FROM ' . DroitAcces::class . ' d WHERE IDENTITY(d.holder) = :client',
        )
            ->setParameter('client', $client->getId(), 'uuid')
            ->getResult();

        $rights = array_values(array_filter(
            $rights,
            static fn (DroitAcces $d): bool => $d->getEtablissement() !== null
                && isset($readable[(string) $d->getEtablissement()->getId()]),
        ));
        if ($rights === []) {
            return [];
        }

        $pairings = [];
        /** @var list<Appairage> $active */
        $active = $this->em->createQuery(
            'SELECT a, s FROM ' . Appairage::class . ' a INNER JOIN a.support s WHERE a.actif = true AND a.droit IN ('
            . 'SELECT d.id FROM ' . DroitAcces::class . ' d WHERE IDENTITY(d.holder) = :client) ORDER BY a.dateAppairage ASC',
        )
            ->setParameter('client', $client->getId(), 'uuid')
            ->getResult();
        foreach ($active as $pairing) {
            $pairings[(string) $pairing->getDroit()?->getId()] = $pairing;
        }

        $products = $this->productLabels($client, $rights);
        $now = new \DateTimeImmutable();

        $views = [];
        foreach ($rights as $right) {
            $pairing = $pairings[(string) $right->getId()] ?? null;
            $support = $pairing?->getSupport();
            $establishment = $readable[(string) $right->getEtablissement()?->getId()];

            $state = match (true) {
                $support?->getStatut() === StatutSupport::Bloque,
                $right->getStatutProjection() === StatutProjectionDroit::Devalide => 'blocked',
                $right->getFenetreFin() !== null && $right->getFenetreFin() < $now => 'expired',
                // Une carte à entrées vidée n'ouvre plus rien : elle est échue, même dans sa fenêtre.
                $right->getSourceType() === TypeDroitAcces::CarteQuota && $right->getCreditRestant() !== null && $right->getCreditRestant() <= 0 => 'expired',
                default => 'active',
            };

            $views[] = new ClientCardView(
                $support?->getIdentifiant(),
                $products[(string) $right->getProduitRef()] ?? null,
                (string) $establishment->getId(),
                $establishment->getNom(),
                $right->getFenetreDebut(),
                $right->getFenetreFin(),
                $right->getCreditRestant(),
                $state,
                (string) $right->getId(),
            );
        }

        return $views;
    }

    /**
     * @param list<DroitAcces> $rights
     *
     * @return array<string, string> libellé (fr, sinon premier non vide) par identifiant de produit
     */
    private function productLabels(Client $client, array $rights): array
    {
        $ids = [];
        foreach ($rights as $right) {
            if ($right->getProduitRef() !== null) {
                $ids[(string) $right->getProduitRef()] = $right->getProduitRef();
            }
        }
        if ($ids === []) {
            return [];
        }

        /** @var list<Produit> $products */
        $products = $this->em->createQuery(
            'SELECT p FROM ' . Produit::class . ' p WHERE p.id IN ('
            . 'SELECT d.produitRef FROM ' . DroitAcces::class . ' d WHERE IDENTITY(d.holder) = :client)',
        )
            ->setParameter('client', $client->getId(), 'uuid')
            ->getResult();

        $labels = [];
        foreach ($products as $product) {
            $label = $product->getLibelle();
            foreach ([$label['fr'] ?? null, ...array_values($label)] as $value) {
                if (\is_string($value) && trim($value) !== '') {
                    $labels[(string) $product->getId()] = trim($value);
                    break;
                }
            }
        }

        return $labels;
    }
}
