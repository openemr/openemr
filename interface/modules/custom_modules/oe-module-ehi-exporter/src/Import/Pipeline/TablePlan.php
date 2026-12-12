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

/**
 * Every row of one source table with its planned action, and how its columns map.
 */
final readonly class TablePlan
{
    /**
     * @param list<string> $sourceColumns the columns in the file's header
     * @param list<PlannedRow> $rows
     */
    public function __construct(
        public TableImporter $importer,
        public array $sourceColumns,
        public array $rows,
    ) {
    }

    public function table(): string
    {
        return $this->importer->table();
    }

    /**
     * @return list<string> columns in the file that the importer writes
     */
    public function writtenColumns(): array
    {
        return array_values(array_intersect($this->sourceColumns, $this->importer->writtenColumns()));
    }

    /**
     * @return array<string, string> columns in the file the importer reads but does not write, with the reason
     */
    public function ignoredColumns(): array
    {
        return array_intersect_key($this->importer->ignoredColumns(), array_flip($this->sourceColumns));
    }

    /**
     * @return list<string> columns in the file the importer does not know
     */
    public function unknownColumns(): array
    {
        $known = array_merge($this->importer->writtenColumns(), array_keys($this->importer->ignoredColumns()));
        return array_values(array_diff($this->sourceColumns, $known));
    }

    public function count(RowAction $action): int
    {
        return count(array_filter($this->rows, static fn(PlannedRow $row): bool => $row->action === $action));
    }

    /**
     * @return list<PlannedRow> rows that stop a real run
     */
    public function blockingRows(): array
    {
        return array_values(array_filter($this->rows, static fn(PlannedRow $row): bool => $row->action->blocksRun()));
    }
}
