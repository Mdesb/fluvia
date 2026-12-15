<?php

declare(strict_types=1);

namespace App\Sepa\Exception;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Revérification avant envoi (plan sepa-raccordement-bancaire §8) : une ou plusieurs lignes de la remise
 * ne correspondent plus à leur échéance. Rien n'a été modifié ; l'exploitant annule la remise et la régénère.
 */
final class StaleBatchException extends ConflictHttpException
{
    /** @param list<array{ligne: string, reference: ?string, motif: string}> $lines */
    public function __construct(public readonly array $lines)
    {
        parent::__construct(sprintf(
            '%d ligne(s) de la remise ont changé depuis sa préparation : annulez la remise et régénérez-la. %s',
            \count($lines),
            implode(' ; ', array_map(static fn (array $l): string => sprintf('%s (%s)', $l['ligne'], $l['motif']), $lines)),
        ));
    }

    public function toResponse(): JsonResponse
    {
        return new JsonResponse(
            ['title' => 'Remise périmée', 'status' => 409, 'detail' => $this->getMessage(), 'lines' => $this->lines],
            409,
            ['Content-Type' => 'application/problem+json'],
        );
    }
}
