<?php

/**
 * Carries out a plan: a dry run writes everything and rolls it back, a real run
 * writes everything in one transaction and records a batch that can be rolled back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Pipeline;

use OpenEMR\Modules\EhiExporter\Import\Batch\BatchCounts;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStatus;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStore;
use OpenEMR\Modules\EhiExporter\Import\Batch\Mapping;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;
use OpenEMR\Modules\EhiExporter\Import\Batch\Transaction;

final readonly class ImportRunner
{
    /**
     * @param array<string, TableImporter> $importers by EHI table, for rollback
     */
    public function __construct(
        private BatchStore $batches,
        private Transaction $transaction,
        private array $importers,
    ) {
    }

    /**
     * Writes the rows that a real run would write, then rolls everything back.
     * Rows with blocking actions are left out, so the dry run still exercises
     * every other row.
     *
     * @param list<TablePlan> $plans
     */
    public function dryRun(array $plans, NewBatch $batch): BatchCounts
    {
        try {
            $this->transaction->run(function () use ($plans, $batch): never {
                $counts = $this->write($plans, $this->batches->start($batch), $batch->sourceSystem);
                throw new DryRunFinished($counts);
            });
        } catch (DryRunFinished $finished) {
            return $finished->counts;
        }
    }

    /**
     * @param list<TablePlan> $plans
     * @return array{int, BatchCounts} the batch id and what was written
     * @throws ImportException when any row blocks the run
     */
    public function run(array $plans, NewBatch $batch): array
    {
        $blocking = array_sum(array_map(static fn(TablePlan $plan): int => count($plan->blockingRows()), $plans));
        if ($blocking > 0) {
            throw new ImportException($blocking . ' rows are ambiguous or invalid; fix them before importing');
        }

        // started outside the transaction, so a failed batch stays on record
        $batchId = $this->batches->start($batch);
        try {
            $counts = $this->transaction->run(fn(): BatchCounts => $this->write($plans, $batchId, $batch->sourceSystem));
        } catch (\Throwable $e) {
            $this->batches->finish($batchId, BatchStatus::Failed, new BatchCounts(read: self::rowCount($plans)));
            throw $e;
        }
        $this->batches->finish($batchId, BatchStatus::Completed, $counts);
        return [$batchId, $counts];
    }

    /**
     * Deletes the records a completed batch created and forgets its mappings.
     * Records the batch only linked to are left alone.
     *
     * @return int how many records were deleted
     * @throws ImportException when the batch can't be rolled back
     */
    public function rollback(int $batchId): int
    {
        $batch = $this->batches->find($batchId);
        if ($batch === null) {
            throw new ImportException('There is no batch ' . $batchId);
        }
        if ($batch->status !== BatchStatus::Completed) {
            throw new ImportException('Batch ' . $batchId . ' is ' . $batch->status->value . '; only a completed batch can be rolled back');
        }

        return $this->transaction->run(function () use ($batchId): int {
            $deleted = 0;
            foreach ($this->batches->mappings($batchId) as $mapping) {
                if (!$mapping->created) {
                    continue;
                }
                $importer = $this->importers[$mapping->sourceTable]
                    ?? throw new ImportException('No importer for table ' . $mapping->sourceTable);
                $importer->delete($mapping->targetId);
                $deleted++;
            }
            $this->batches->deleteMappings($batchId);
            $this->batches->setStatus($batchId, BatchStatus::RolledBack);
            return $deleted;
        });
    }

    /**
     * @param list<TablePlan> $plans
     */
    private function write(array $plans, int $batchId, string $sourceSystem): BatchCounts
    {
        $counts = new BatchCounts();
        foreach ($plans as $plan) {
            $counts = $counts->add($this->writeTable($plan, $batchId, $sourceSystem));
        }
        return $counts;
    }

    private function writeTable(TablePlan $plan, int $batchId, string $sourceSystem): BatchCounts
    {
        $importer = $plan->importer;
        $inserted = $linked = $skipped = 0;
        foreach ($plan->rows as $row) {
            switch ($row->action) {
                case RowAction::Insert:
                    $targetId = $importer->insert($row);
                    $this->map($importer, $row, $batchId, $sourceSystem, $targetId, true);
                    $inserted++;
                    break;
                case RowAction::Link:
                    $targetId = $row->targetId ?? throw new \LogicException('A linked row has no target id');
                    $this->map($importer, $row, $batchId, $sourceSystem, $targetId, false);
                    $linked++;
                    break;
                case RowAction::Skip:
                    $skipped++;
                    break;
                case RowAction::Ambiguous:
                case RowAction::Invalid:
                    break;
            }
        }
        return new BatchCounts(count($plan->rows), $inserted, $linked, $skipped);
    }

    private function map(TableImporter $importer, PlannedRow $row, int $batchId, string $sourceSystem, int $targetId, bool $created): void
    {
        $this->batches->addMapping(new Mapping(
            $batchId,
            $sourceSystem,
            $importer->table(),
            $row->sourceId,
            $importer->targetTable(),
            $targetId,
            $created,
        ));
    }

    /**
     * @param list<TablePlan> $plans
     */
    private static function rowCount(array $plans): int
    {
        return array_sum(array_map(static fn(TablePlan $plan): int => count($plan->rows), $plans));
    }
}
