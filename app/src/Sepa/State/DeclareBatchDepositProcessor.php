<?php

declare(strict_types=1);

namespace App\Sepa\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Exception\StaleBatchException;
use App\Sepa\Service\DeclareBatchDepositHandler;
use App\Sepa\Service\BatchActionScope;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * POST /sepa/remises/{id}/declarer-depot : « J'ai déposé le fichier » (validee -> transmise). Remise cherchée par ID et confrontée au périmètre de l'appelant
 * sur SON établissement (404 hors périmètre). Une revérification qui échoue rend 409 avec les lignes.
 *
 * @implements ProcessorInterface<mixed, RemiseSepa|JsonResponse>
 */
final class DeclareBatchDepositProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly BatchActionScope $scope,
        private readonly DeclareBatchDepositHandler $handler,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RemiseSepa|JsonResponse
    {
        $remise = $this->scope->resolve($uriVariables['id'] ?? null, 'valider_remise');

        try {
            return $this->handler->declareDeposit($remise);
        } catch (StaleBatchException $e) {
            return $e->toResponse();
        }
    }
}
