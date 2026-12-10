<?php

declare(strict_types=1);

namespace App\Import\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Import\Entity\ImportBatch;
use App\Import\Enum\ImportBatchStatus;
use App\Import\Service\ImportPermissionGuard;
use App\Import\Service\RowImporterRegistry;
use App\Securite\Service\ContexteEtablissement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST `/imports/{id}/annuler` (plan-import-i1.md §0.6/§0.8, SPEC-REPRISE-INITIALE.md §5) — supprime
 * **exactement** ce que ce lot a créé. Refuse (409) si le statut n'est pas `applied`, ou si
 * `RowImporter::isReferenced()` détecte qu'une ligne créée par ce lot a servi depuis (§0.8) : « on ne
 * défait pas ce qui a déjà servi, on corrige par un second import ».
 *
 * Même revérification D8 explicite qu'`ApplyImportBatchProcessor` (§3 point 2 du plan) : 404 si
 * l'établissement actif ne correspond pas à celui du lot.
 *
 * @implements ProcessorInterface<ImportBatch, ImportBatch>
 */
final class RevertImportBatchProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ContexteEtablissement $contexte,
        private readonly RowImporterRegistry $registry,
        private readonly ImportPermissionGuard $permissionGuard,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ImportBatch
    {
        // Échec fermé D8 (même piège que `ApplyImportBatchProcessor`) : lot hors périmètre filtré → `null`
        // → 404, jamais un 500 d'assertion.
        if (!$data instanceof ImportBatch) {
            throw new NotFoundHttpException('Lot d\'import introuvable.');
        }

        $actif = $this->contexte->idActif();
        if ($actif === null || $data->getEstablishment() === null || !$data->getEstablishment()->getId()->equals($actif)) {
            throw new NotFoundHttpException('Lot d\'import introuvable.');
        }

        // Droits propres au type STOCKÉ du lot (G-8), avant tout autre contrôle ou lecture du contenu.
        $storedType = $data->getType();
        if ($storedType !== null) {
            $this->permissionGuard->assertGranted($storedType);
        }

        if ($data->getStatus() !== ImportBatchStatus::Applied) {
            throw new ConflictHttpException(sprintf('Le lot doit être au statut « applied » pour être annulé (statut actuel : « %s »).', $data->getStatus()->value));
        }

        $type = $data->getType();
        if ($type === null) {
            throw new UnprocessableEntityHttpException('type est obligatoire.');
        }
        $rowImporter = $this->registry->forType($type);

        if ($rowImporter->isReferenced($data->getId())) {
            // Message volontairement sans détail (#364) : un client repris peut porter une carte d'un autre
            // établissement du groupe, et l'annulation ne dit pas lequel. La piste est donnée sans la nommer.
            throw new ConflictHttpException('Des lignes de ce lot ont été utilisées depuis (une vente, un abonnement, ou une carte rattachée à un client repris) : annulation refusée. Si des cartes sont rattachées à des clients de ce lot, annulez d\'abord les lots de cartes concernés, ou détachez ces cartes depuis la fiche client.');
        }

        $this->em->wrapInTransaction(function () use ($rowImporter, $data): void {
            $rowImporter->revert($data->getId());

            $data->setStatus(ImportBatchStatus::Reverted);
            // Le rapport décrirait des produits que l'annulation vient de supprimer.
            $data->setReport(null);

            $this->em->flush();
        });

        return $data;
    }
}
