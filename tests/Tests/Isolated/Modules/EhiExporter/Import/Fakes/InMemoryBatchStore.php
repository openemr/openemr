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

use OpenEMR\Modules\EhiExporter\Import\Batch\Batch;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchCounts;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStatus;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStore;
use OpenEMR\Modules\EhiExporter\Import\Batch\Mapping;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;

final class InMemoryBatchStore implements BatchStore
{
    /** @var array<int, Batch> */
    public array $batches = [];

    /** @var list<Mapping> */
    public array $mappings = [];

    public function start(NewBatch $batch): int
    {
        $id = count($this->batches) + 1;
        $this->batches[$id] = new Batch($id, $batch->sourceSystem, BatchStatus::Running, new BatchCounts());
        return $id;
    }

    public function finish(int $batchId, BatchStatus $status, BatchCounts $counts): void
    {
        $batch = $this->batches[$batchId];
        $this->batches[$batchId] = new Batch($batchId, $batch->sourceSystem, $status, $counts);
    }

    public function setStatus(int $batchId, BatchStatus $status): void
    {
        $batch = $this->batches[$batchId];
        $this->batches[$batchId] = new Batch($batchId, $batch->sourceSystem, $status, $batch->counts);
    }

    public function find(int $batchId): ?Batch
    {
        return $this->batches[$batchId] ?? null;
    }

    public function findTargetId(string $sourceSystem, string $sourceTable, string $sourceId): ?int
    {
        foreach ($this->mappings as $mapping) {
            if ($mapping->sourceSystem === $sourceSystem && $mapping->sourceTable === $sourceTable && $mapping->sourceId === $sourceId) {
                return $mapping->targetId;
            }
        }
        return null;
    }

    public function addMapping(Mapping $mapping): void
    {
        $this->mappings[] = $mapping;
    }

    public function mappings(int $batchId): array
    {
        $mappings = array_values(array_filter($this->mappings, static fn(Mapping $mapping): bool => $mapping->batchId === $batchId));
        return array_reverse($mappings);
    }

    public function deleteMappings(int $batchId): void
    {
        $this->mappings = array_values(array_filter($this->mappings, static fn(Mapping $mapping): bool => $mapping->batchId !== $batchId));
    }
}
