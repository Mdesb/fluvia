<?php

declare(strict_types=1);

namespace App\Acces\Adapter;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Acces\Enum\StatutProjectionDroit;
use App\Acces\Enum\TypeDroitAcces;
use App\Acces\Enum\StatutSupport;
use App\Acces\Service\ClientCardPerimeter;
use App\Audit\Service\JournalAudit;
use App\Crm\Dto\ClientCardView;
use App\Crm\Entity\Client;
use App\Crm\Enum\StatutClient;
use App\Crm\Port\ClientCardsInterface;
use App\Offre\Entity\Produit;
use App\Securite\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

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
    /** Un seul message pour tous les refus de périmètre : il ne doit rien apprendre. */
    private const NOT_FOUND = 'Carte introuvable.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClientCardPerimeter $perimeter,
        private readonly JournalAudit $audit,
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

        $pairings = $this->activePairings($client);

        $products = $this->productLabels($client, $rights);
        $now = new \DateTimeImmutable();

        $views = [];
        foreach ($rights as $right) {
            $pairing = $pairings[(string) $right->getId()] ?? null;
            $support = $pairing?->getSupport();
            $establishment = $readable[(string) $right->getEtablissement()?->getId()];

            $state = $this->cardState($right, $support, $now);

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

    public function attach(Client $client, string $identifier, Utilisateur $user): string
    {
        if (\in_array($client->getStatut(), [StatutClient::Anonymise, StatutClient::Fusionne], true)) {
            throw new UnprocessableEntityHttpException('Cette fiche est anonymisée ou fusionnée : on ne peut pas lui rattacher de carte.');
        }
        $group = $client->getGroupe();
        $support = trim($identifier) === '' ? null : $this->em->getRepository(Support::class)->findOneBy(['identifiant' => trim($identifier)]);
        $pairing = $support === null ? null : $this->em->getRepository(Appairage::class)->findOneBy(['support' => $support, 'actif' => true]);
        $right = $pairing?->getDroit();
        $establishment = $right?->getEtablissement();
        if ($group === null || $right === null || $establishment === null
            || !$this->inPerimeter($user, $group, $establishment->getId(), ['appairer', 'lire'])
        ) {
            throw new NotFoundHttpException(self::NOT_FOUND);
        }
        try {
            $right->assertCanBeHeldBy($client);
        } catch (\DomainException|\LogicException) {
            throw new NotFoundHttpException(self::NOT_FOUND);
        }

        // G-9 : `updated_at` n'est volontairement PAS posé par ces UPDATE (ni ceux de detach) : le porteur
        // ne doit faire avancer ni la version de projection ni le delta des terminaux.
        // D-5 : l'UPDATE conditionnel est l'arbitre. Deux rattachements simultanés : un seul gagne.
        $db = $this->em->getConnection();
        $rightHex = bin2hex($right->getId()->toBinary());
        $clientHex = bin2hex($client->getId()->toBinary());
        $changed = $db->executeStatement(
            'UPDATE acces_droit_acces SET holder_id = UNHEX(:c) WHERE id = UNHEX(:d) AND holder_id IS NULL',
            ['c' => $clientHex, 'd' => $rightHex],
        );
        if ($changed === 0) {
            $current = $db->fetchOne('SELECT LOWER(HEX(holder_id)) FROM acces_droit_acces WHERE id = UNHEX(:d)', ['d' => $rightHex]);
            if ($current === $clientHex) {
                return (string) $right->getId();
            }
            throw new ConflictHttpException('Cette carte a déjà un porteur, détachez-la d\'abord.');
        }

        $this->em->refresh($right);
        $this->audit->enregistrer('acces.carte.rattachee', 'DroitAcces', (string) $right->getId(), $establishment->getId())
            ->setValeurAvant(['holder' => null])
            ->setValeurApres(['holder' => (string) $client->getId()]);

        return (string) $right->getId();
    }

    public function detach(Client $client, string $rightId, Utilisateur $user): void
    {
        $group = $client->getGroupe();
        $right = null;
        if ($group !== null && Uuid::isValid($rightId)) {
            // Jamais par l'id seul : le droit doit être porté par CE client.
            $right = $this->em->createQuery(
                'SELECT d FROM ' . DroitAcces::class . ' d WHERE d.id = :id AND IDENTITY(d.holder) = :client',
            )
                ->setParameter('id', Uuid::fromString($rightId), 'uuid')
                ->setParameter('client', $client->getId(), 'uuid')
                ->getOneOrNullResult();
        }
        $establishment = $right?->getEtablissement();
        if ($group === null || !$right instanceof DroitAcces || $establishment === null
            || !$this->inPerimeter($user, $group, $establishment->getId(), ['appairer'])
        ) {
            throw new NotFoundHttpException(self::NOT_FOUND);
        }

        $changed = $this->em->getConnection()->executeStatement(
            'UPDATE acces_droit_acces SET holder_id = NULL WHERE id = UNHEX(:d) AND holder_id = UNHEX(:c)',
            ['d' => bin2hex($right->getId()->toBinary()), 'c' => bin2hex($client->getId()->toBinary())],
        );
        if ($changed === 0) {
            // Détachée entre-temps par un autre geste : rien à faire, rien à tracer.
            throw new NotFoundHttpException(self::NOT_FOUND);
        }

        $this->em->refresh($right);
        $this->audit->enregistrer('acces.carte.detachee', 'DroitAcces', (string) $right->getId(), $establishment->getId())
            ->setValeurAvant(['holder' => (string) $client->getId()])
            ->setValeurApres(['holder' => null]);
    }

    public function exportFor(Client $client): array
    {
        /** @var list<DroitAcces> $rights */
        $rights = $this->em->createQuery(
            'SELECT d FROM ' . DroitAcces::class . ' d WHERE IDENTITY(d.holder) = :client',
        )
            ->setParameter('client', $client->getId(), 'uuid')
            ->getResult();
        if ($rights === []) {
            return [];
        }

        $pairings = $this->activePairings($client);
        $products = $this->productLabels($client, $rights);
        $now = new \DateTimeImmutable();

        $cards = [];
        foreach ($rights as $right) {
            $support = ($pairings[(string) $right->getId()] ?? null)?->getSupport();
            // Aucun identifiant interne (droit, établissement) : c'est un document pour la personne.
            $cards[] = [
                'supportNumber' => $support?->getIdentifiant(),
                'product' => $products[(string) $right->getProduitRef()] ?? null,
                'establishment' => $right->getEtablissement()?->getNom(),
                'validFrom' => $right->getFenetreDebut()?->format(DATE_ATOM),
                'validUntil' => $right->getFenetreFin()?->format(DATE_ATOM),
                'state' => $this->cardState($right, $support, $now),
            ];
        }

        return $cards;
    }

    /** @return array<string, Appairage> appairage actif par identifiant de droit */
    private function activePairings(Client $client): array
    {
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

        return $pairings;
    }

    private function cardState(DroitAcces $right, ?Support $support, \DateTimeImmutable $now): string
    {
        return match (true) {
            $support?->getStatut() === StatutSupport::Bloque,
            $right->getStatutProjection() === StatutProjectionDroit::Devalide => 'blocked',
            $right->getFenetreFin() !== null && $right->getFenetreFin() < $now => 'expired',
            // Une carte à entrées vidée n'ouvre plus rien : elle est échue, même dans sa fenêtre.
            $right->getSourceType() === TypeDroitAcces::CarteQuota && $right->getCreditRestant() !== null && $right->getCreditRestant() <= 0 => 'expired',
            default => 'active',
        };
    }

    /** @param list<string> $actions toutes requises sur l'établissement, dans le groupe du client */
    private function inPerimeter(Utilisateur $user, \App\Organisation\Entity\Groupe $group, Uuid $establishmentId, array $actions): bool
    {
        foreach ($actions as $action) {
            $ids = array_map(
                static fn ($e): string => (string) $e->getId(),
                $this->perimeter->establishments($user, $group, $action),
            );
            if (!\in_array((string) $establishmentId, $ids, true)) {
                return false;
            }
        }

        return true;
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
