<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Pipeline;

use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStore;
use OpenEMR\Modules\EhiExporter\Import\Source\EhiCsvReader;

/**
 * Decides what to do with each source row, without writing anything. This is
 * what the preview shows, and what the dry run and the real run carry out.
 */
final readonly class ImportPlanner
{
    public function __construct(private BatchStore $batches)
    {
    }

    public function plan(EhiCsvReader $reader, TableImporter $importer, string $sourceSystem): TablePlan
    {
        $table = $importer->table();
        $columns = $reader->columns($table);
        $idColumn = $importer->sourceIdColumn();
        $seen = [];
        $rows = [];

        foreach ($reader->rows($table) as $row) {
            $sourceId = $row->value($idColumn);
            if ($sourceId === null) {
                $rows[] = PlannedRow::invalid($row, '', ['No source id in column ' . $idColumn]);
                continue;
            }
            if (isset($seen[$sourceId])) {
                $rows[] = PlannedRow::invalid($row, $sourceId, ['Source id is repeated from line ' . $seen[$sourceId]]);
                continue;
            }
            $seen[$sourceId] = $row->line;

            $imported = $this->batches->findTargetId($sourceSystem, $table, $sourceId);
            $rows[] = $imported === null
                ? $importer->plan($row, $sourceId)
                : PlannedRow::skip($row, $sourceId, $imported);
        }

        return new TablePlan($importer, $columns, $rows);
    }
}
