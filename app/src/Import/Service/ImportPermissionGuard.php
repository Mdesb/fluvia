<?php

declare(strict_types=1);

namespace App\Import\Service;

use App\Import\Enum\ImportType;
use App\Import\Port\RowImporterInterface;
use App\Import\Port\RowPermissionsInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Droits supplémentaires par type d'import (`RowPermissionsInterface`, G-8), sur l'établissement actif
 * (le `PermissionVoter` lit `X-Etablissement`). Le refus est celui d'un droit `import.*` manquant :
 * `AccessDeniedException`, donc le même 403 et le même corps.
 */
final class ImportPermissionGuard
{
    /** @var array<string, list<string>> type => droits exigés */
    private array $required = [];

    /**
     * @param iterable<RowImporterInterface> $importers
     */
    public function __construct(
        #[AutowireIterator('app.import.row_importer')]
        iterable $importers,
        private readonly Security $security,
    ) {
        foreach ($importers as $importer) {
            if ($importer instanceof RowPermissionsInterface && $importer->requiredPermissions() !== []) {
                $this->required[$importer->type()->value] = $importer->requiredPermissions();
            }
        }
    }

    /** @throws AccessDeniedException */
    public function assertGranted(ImportType $type): void
    {
        if (!$this->isGranted($type)) {
            throw new AccessDeniedException();
        }
    }

    public function isGranted(ImportType $type): bool
    {
        foreach ($this->required[$type->value] ?? [] as $permission) {
            if (!$this->security->isGranted('PERM', $permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Types dont l'appelant n'a pas les droits supplémentaires (lecture : ces lots lui sont invisibles).
     *
     * @return list<ImportType>
     */
    public function deniedTypes(): array
    {
        $denied = [];
        foreach (array_keys($this->required) as $value) {
            $type = ImportType::from($value);
            if (!$this->isGranted($type)) {
                $denied[] = $type;
            }
        }

        return $denied;
    }
}
