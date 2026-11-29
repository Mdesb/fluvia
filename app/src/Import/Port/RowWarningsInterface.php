<?php

declare(strict_types=1);

namespace App\Import\Port;

use App\Import\Dto\ParsedImportRow;
use App\Organisation\Entity\Etablissement;

/**
 * Capacité facultative d'un `RowImporterInterface` : signaler, ligne par ligne, ce que la reprise
 * fera autrement que le fichier ne le demande, sans refuser le lot (#364).
 *
 * Un avertissement ne change JAMAIS le statut d'un lot. Pur : aucune écriture. Les avertissements
 * sont stockés à la validation, puis recalculés à l'application, dans la transaction, d'après l'état
 * du moment.
 */
interface RowWarningsInterface
{
    /**
     * @param list<ParsedImportRow> $rows
     *
     * @return array<int,string> ligne => message
     */
    public function warnings(array $rows, Etablissement $establishment): array;
}
