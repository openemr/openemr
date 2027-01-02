<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes;

use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\PlannedRow;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\TableImporter;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceRow;

/**
 * Imports a "widgets" table into memory. A row's "match" column decides its plan:
 * blank inserts, one id links, several ids are ambiguous, "bad" is invalid.
 */
final class FakeTableImporter implements TableImporter
{
    /** @var array<int, array<string, string|int|null>> */
    public array $records = [];

    /** @var list<int> */
    public array $deleted = [];

    /** @var list<int> */
    public array $referenced = [];

    public ?string $failOnName = null;

    private int $nextId = 100;

    public function table(): string
    {
        return 'widgets';
    }

    public function targetTable(): string
    {
        return 'openemr_widgets';
    }

    public function sourceIdColumn(): string
    {
        return 'id';
    }

    public function writtenColumns(): array
    {
        return ['name', 'match'];
    }

    public function ignoredColumns(): array
    {
        return ['id' => 'source id', 'uuid' => 'new uuid'];
    }

    public function plan(SourceRow $row, string $sourceId): PlannedRow
    {
        $match = $row->value('match');
        if ($match === null) {
            return PlannedRow::insert($row, $sourceId, ['name' => $row->value('name')]);
        }
        if ($match === 'bad') {
            return PlannedRow::invalid($row, $sourceId, ['bad row']);
        }
        $ids = array_map(intval(...), explode('|', $match));
        return count($ids) === 1
            ? PlannedRow::link($row, $sourceId, $ids[0])
            : PlannedRow::ambiguous($row, $sourceId, $ids);
    }

    public function insert(PlannedRow $row): int
    {
        if ($this->failOnName !== null && ($row->data['name'] ?? null) === $this->failOnName) {
            throw new \RuntimeException('insert failed');
        }
        $id = $this->nextId++;
        $this->records[$id] = $row->data;
        return $id;
    }

    public function delete(int $targetId): void
    {
        if (in_array($targetId, $this->referenced, true)) {
            throw new ImportException('referenced');
        }
        unset($this->records[$targetId]);
        $this->deleted[] = $targetId;
    }
}
