<?php

declare(strict_types=1);

namespace App\Crm\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Crm\Dto\ClientCardView;
use App\Crm\Entity\Client;
use App\Crm\Port\ClientCardsInterface;
use App\Securite\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * GET /clients/{id}/cartes (CQ-0, G-5) : les cartes et titres d'accès rattachés à la fiche.
 *
 * Le client est cloisonné au GROUPE (404 si l'appelant n'y est pas affecté, `verifierAccesSoi`) ;
 * les cartes le sont à l'ÉTABLISSEMENT, par le port (`acces.lire`). Une liste vide est un 200.
 *
 * @implements ProviderInterface<JsonResponse>
 */
final class ListClientCardsProvider implements ProviderInterface
{
    use ResolutionClientSoiTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ClientCardsInterface $cards,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $id = $uriVariables['id'] ?? null;
        $uuid = match (true) {
            $id instanceof Uuid => $id,
            \is_string($id) && Uuid::isValid($id) => Uuid::fromString($id),
            default => null,
        };
        $client = $uuid === null ? null : $this->em->getRepository(Client::class)->find($uuid);
        if (!$client instanceof Client) {
            throw new NotFoundHttpException('Client introuvable.');
        }
        // Pas de variante « soi » : lire les cartes d'un client est un droit d'exploitant.
        $this->verifierAccesSoi($client, 'crm.lire', 'crm.lire');

        $user = $this->security->getUser();
        if (!$user instanceof Utilisateur) {
            throw new AccessDeniedHttpException('Authentification requise.');
        }

        return new JsonResponse(array_map(
            static fn (ClientCardView $c): array => [
                'supportNumber' => $c->supportNumber,
                'productLabel' => $c->productLabel,
                'establishment' => ['id' => $c->establishmentId, 'name' => $c->establishmentName],
                'windowStart' => $c->windowStart?->format(DATE_ATOM),
                'windowEnd' => $c->windowEnd?->format(DATE_ATOM),
                'creditRemaining' => $c->creditRemaining,
                'state' => $c->state,
                'rightId' => $c->rightId,
            ],
            $this->cards->list($client, $user),
        ));
    }
}
