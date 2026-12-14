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
 * POST /clients/{id}/cartes (CQ-0, G-6) : rattache à la fiche une carte, par son n°.
 * Corps : { "identifiant": "…" }. Le client est cloisonné au groupe par `read: true` ; la carte l'est
 * à l'établissement, par le port (mêmes refus uniformes, voir `ClientCardsInterface::attach`).
 *
 * @implements ProcessorInterface<Client, JsonResponse>
 */
final class AttachClientCardProcessor implements ProcessorInterface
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
        $identifier = \is_string($body['identifiant'] ?? null) ? trim($body['identifiant']) : '';
        if ($identifier === '') {
            throw new UnprocessableEntityHttpException('Le champ « identifiant » (n° de carte) est requis.');
        }
        $user = $this->security->getUser();
        if (!$user instanceof Utilisateur) {
            throw new AccessDeniedHttpException('Authentification requise.');
        }

        // Transaction DBAL, pas `wrapInTransaction` (elle fermerait l'EntityManager sur un refus métier, cf. ValiderVenteService) : l'UPDATE du porteur et son audit passent ou échouent ensemble.
        $rightId = $this->em->getConnection()->transactional(function () use ($data, $identifier, $user): string {
            $rightId = $this->cards->attach($data, $identifier, $user);
            $this->em->flush();

            return $rightId;
        });

        return new JsonResponse(['rightId' => $rightId, 'rattache' => true]);
    }
}
