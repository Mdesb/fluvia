<?php

declare(strict_types=1);

namespace App\Import\Port;

/**
 * Capacité facultative d'un `RowImporterInterface` : exiger des droits en plus de `import.*`, parce que
 * le type écrit dans un autre module (les produits écrivent au catalogue : `offre.creer`, G-8).
 *
 * Les droits s'appliquent à toutes les opérations d'un lot de ce type (validation, application,
 * annulation, lecture), sur l'établissement actif, et se décident sur le type stocké du lot.
 */
interface RowPermissionsInterface
{
    /**
     * @return list<string> codes `module.action`, tous exigés
     */
    public function requiredPermissions(): array;
}
