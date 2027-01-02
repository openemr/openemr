<?php

/**
 * Stores batches in ehi_import_batch and their mappings in ehi_import_source_map.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Batch;

use OpenEMR\Common\Database\QueryUtils;

final readonly class DatabaseBatchStore implements BatchStore
{
    public function start(NewBatch $batch): int
    {
        $id = QueryUtils::sqlInsert(
            'INSERT INTO ehi_import_batch'
            . ' (source_format, source_system, source_path, source_hash, user_id, status)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            [
                $batch->format->value,
                $batch->sourceSystem,
                $batch->sourcePath,
                $batch->sourceHash,
                $batch->userId,
                BatchStatus::Running->value,
            ]
        );
        return self::toInt($id);
    }

    public function finish(int $batchId, BatchStatus $status, BatchCounts $counts): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE ehi_import_batch SET status = ?, finished_at = NOW(),'
            . ' rows_read = ?, rows_inserted = ?, rows_linked = ?, rows_skipped = ? WHERE id = ?',
            [$status->value, $counts->read, $counts->inserted, $counts->linked, $counts->skipped, $batchId]
        );
    }

    public function setStatus(int $batchId, BatchStatus $status): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE ehi_import_batch SET status = ?, finished_at = NOW() WHERE id = ?',
            [$status->value, $batchId]
        );
    }

    public function find(int $batchId): ?Batch
    {
        $row = QueryUtils::querySingleRow(
            'SELECT id, source_system, status, rows_read, rows_inserted, rows_linked, rows_skipped'
            . ' FROM ehi_import_batch WHERE id = ?',
            [$batchId]
        );
        if (!is_array($row)) {
            return null;
        }
        return new Batch(
            self::toInt($row['id'] ?? null),
            self::toString($row['source_system'] ?? null),
            BatchStatus::from(self::toString($row['status'] ?? null)),
            new BatchCounts(
                self::toInt($row['rows_read'] ?? null),
                self::toInt($row['rows_inserted'] ?? null),
                self::toInt($row['rows_linked'] ?? null),
                self::toInt($row['rows_skipped'] ?? null),
            ),
        );
    }

    public function findTargetId(string $sourceSystem, string $sourceTable, string $sourceId): ?int
    {
        $targetId = QueryUtils::fetchSingleValue(
            'SELECT target_id FROM ehi_import_source_map'
            . ' WHERE source_system = ? AND source_table = ? AND source_id = ?',
            'target_id',
            [$sourceSystem, $sourceTable, $sourceId]
        );
        return $targetId === null ? null : self::toInt($targetId);
    }

    public function addMapping(Mapping $mapping): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO ehi_import_source_map'
            . ' (batch_id, source_system, source_table, source_id, target_table, target_id, created)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $mapping->batchId,
                $mapping->sourceSystem,
                $mapping->sourceTable,
                $mapping->sourceId,
                $mapping->targetTable,
                $mapping->targetId,
                $mapping->created ? 1 : 0,
            ]
        );
    }

    public function mappings(int $batchId): array
    {
        $records = QueryUtils::fetchRecords(
            'SELECT batch_id, source_system, source_table, source_id, target_table, target_id, created'
            . ' FROM ehi_import_source_map WHERE batch_id = ? ORDER BY id DESC',
            [$batchId]
        );
        $mappings = [];
        foreach ($records as $record) {
            $mappings[] = new Mapping(
                self::toInt($record['batch_id'] ?? null),
                self::toString($record['source_system'] ?? null),
                self::toString($record['source_table'] ?? null),
                self::toString($record['source_id'] ?? null),
                self::toString($record['target_table'] ?? null),
                self::toInt($record['target_id'] ?? null),
                self::toInt($record['created'] ?? null) === 1,
            );
        }
        return $mappings;
    }

    public function deleteMappings(int $batchId): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_source_map WHERE batch_id = ?', [$batchId]);
    }

    private static function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('Expected an integer from the database');
    }

    private static function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        throw new \UnexpectedValueException('Expected a string from the database');
    }
}
