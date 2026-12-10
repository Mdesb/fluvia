<?php

declare(strict_types=1);

namespace App\Crm\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Crm\Entity\Client;
use App\Crm\Port\ClientCardsInterface;
use App\Securite\Entity\Utilisateur;
use App\Vente\Service\LecteurCorps;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST /clients/{id}/cartes/detacher (CQ-0, G-6) : détache de la fiche une carte, par l'identifiant
 * de son droit (`rightId` de GET /clients/{id}/cartes). Corps : { "droit": "…" }.
 *
 * @implements ProcessorInterface<Client, JsonResponse>
 */
final class DetachClientCardProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly LecteurCorps $reader,
        private readonly ClientCardsInterface $cards,
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        \assert($data instanceof Client);

        $body = $this->reader->corps();
        $rightId = \is_string($body['droit'] ?? null) ? trim($body['droit']) : '';
        if ($rightId === '') {
            throw new UnprocessableEntityHttpException('Le champ « droit » est requis.');
        }
        $user = $this->security->getUser();
        if (!$user instanceof Utilisateur) {
            throw new AccessDeniedHttpException('Authentification requise.');
        }

        // Même transaction DBAL que le rattachement (voir AttachClientCardProcessor).
        $this->em->getConnection()->transactional(function () use ($data, $rightId, $user): void {
            $this->cards->detach($data, $rightId, $user);
            $this->em->flush();
        });

        return new JsonResponse(['rightId' => $rightId, 'detache' => true]);
    }
}
