<?php

declare(strict_types=1);

namespace App\Sepa\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Service\BatchActionScope;
use App\Sepa\Service\ConfirmLinesHandler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * POST /sepa/remises/{id}/confirmer : « Confirmer l'encaissement » (étape 7). Corps facultatif `{"lignes": [uuid, …]}` :
 * absent, toutes les lignes transmises ; présent, uniquement celles-là (liste non vide). Remise cherchée par ID et confrontée au
 * périmètre de l'appelant sur SON établissement (404 hors périmètre, droit `sepa.confirmer_encaissement`).
 *
 * @implements ProcessorInterface<mixed, RemiseSepa|JsonResponse>
 */
final class ConfirmBatchProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly BatchActionScope $scope,
        private readonly ConfirmLinesHandler $handler,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RemiseSepa|JsonResponse
    {
        $remise = $this->scope->resolve($uriVariables['id'] ?? null, 'confirmer_encaissement');
        $request = $context['request'] ?? null;

        return $this->handler->confirm($remise, $request instanceof Request ? self::lineIds($request) : null);
    }

    /** @return list<string>|null */
    private static function lineIds(Request $request): ?array
    {
        $contenu = trim($request->getContent());
        if ('' === $contenu) {
            return null;
        }
        try {
            $corps = json_decode($contenu, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Corps JSON invalide.');
        }
        if (!\is_array($corps)) {
            throw new BadRequestHttpException('Le corps doit être un objet JSON.');
        }
        if (!\array_key_exists('lignes', $corps)) {
            return null;
        }
        $lignes = $corps['lignes'];
        if (!\is_array($lignes) || !array_is_list($lignes) || [] === $lignes) {
            throw new BadRequestHttpException('« lignes » doit être une liste non vide d\'identifiants (omettez-la pour tout confirmer).');
        }
        foreach ($lignes as $id) {
            if (!\is_string($id) || !Uuid::isValid($id)) {
                throw new BadRequestHttpException('« lignes » ne contient que des identifiants UUID.');
            }
        }

        return $lignes;
    }
}
