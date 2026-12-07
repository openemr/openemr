<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Batch;

/**
 * Keeps the record of import batches and of the source rows each one mapped.
 */
interface BatchStore
{
    /**
     * Records a batch as running and returns its id.
     */
    public function start(NewBatch $batch): int;

    public function finish(int $batchId, BatchStatus $status, BatchCounts $counts): void;

    public function setStatus(int $batchId, BatchStatus $status): void;

    public function find(int $batchId): ?Batch;

    /**
     * The OpenEMR record an earlier batch mapped this source row to, if any.
     */
    public function findTargetId(string $sourceSystem, string $sourceTable, string $sourceId): ?int;

    public function addMapping(Mapping $mapping): void;

    /**
     * @return list<Mapping> the batch's mappings, newest first
     */
    public function mappings(int $batchId): array;

    public function deleteMappings(int $batchId): void;
}
