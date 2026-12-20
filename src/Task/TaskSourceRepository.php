<?php

/**
 * The sources OpenEMR opens tasks for on its own, against the database: their setup and cursors
 * (task_source), what has arrived in procedure_report and patient_review_request since, and which
 * of their tasks' results and requests have been dealt with.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;

final readonly class TaskSourceRepository implements TaskSourceQueries
{
    /**
     * Results after the cursor still waiting for review, with the ordering provider when they are
     * an active user, and whether any value is abnormal.
     */
    private const NEW_RESULTS = <<<'SQL'
        SELECT
            pr.procedure_report_id,
            pr.uuid,
            po.patient_id,
            pu.id AS provider_id,
            poc.procedure_name,
            poc.procedure_code,
            EXISTS(
                SELECT 1
                FROM procedure_result AS r
                WHERE
                    r.procedure_report_id = pr.procedure_report_id
                    AND r.abnormal NOT IN ('', 'no')
            ) AS abnormal
        FROM procedure_report AS pr
        INNER JOIN
            procedure_order AS po
            ON pr.procedure_order_id = po.procedure_order_id
        LEFT JOIN
            procedure_order_code AS poc
            ON
                pr.procedure_order_id = poc.procedure_order_id
                AND pr.procedure_order_seq = poc.procedure_order_seq
        LEFT JOIN
            users AS pu
            ON
                po.provider_id = pu.id
                AND pu.active = 1
                AND pu.username IS NOT NULL
                AND pu.username <> ''
        WHERE
            pr.procedure_report_id > ?
            AND pr.review_status = 'received'
            AND NOT EXISTS (
                SELECT 1 FROM task AS t
                WHERE t.source = CONCAT('result:', pr.procedure_report_id)
            )
        ORDER BY pr.procedure_report_id
        SQL;

    /** Patients' requests after the cursor still waiting for staff. */
    private const NEW_PATIENT_REQUESTS = <<<'SQL'
        SELECT
            id,
            pid,
            type,
            summary
        FROM patient_review_request AS r
        WHERE
            r.id > ?
            AND r.status = 'pending'
            AND NOT EXISTS (
                SELECT 1 FROM task AS t
                WHERE
                    t.source = CONCAT(
                        IF(r.type = 'fhir-write', 'app-request:', 'portal-request:'),
                        r.id
                    )
            )
        ORDER BY r.id
        SQL;

    /** Open result tasks whose result has been marked reviewed. */
    private const ABNORMAL_ROUTINE_RESULTS = <<<'SQL'
        SELECT t.uuid
        FROM task AS t
        INNER JOIN
            procedure_report AS pr
            ON CAST(SUBSTRING(t.source, 8) AS UNSIGNED) = pr.procedure_report_id
        WHERE
            t.source LIKE 'result:%'
            AND t.status IN (
                'requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'
            )
            AND COALESCE(t.priority, 'routine') = 'routine'
            AND (
                t.owner_type IS NULL
                OR (
                    t.owner_type = 'Practitioner'
                    AND EXISTS (
                        SELECT 1 FROM users AS su
                        WHERE su.uuid = t.owner_uuid AND su.username <> ''
                    )
                )
            )
            AND EXISTS (
                SELECT 1
                FROM procedure_result AS r
                WHERE
                    r.procedure_report_id = pr.procedure_report_id
                    AND r.abnormal NOT IN ('', 'no')
            )
        ORDER BY t.id
        SQL;

    private const REVIEWED_RESULTS = <<<'SQL'
        SELECT
            t.uuid,
            'completed' AS outcome
        FROM task AS t
        INNER JOIN
            procedure_report AS pr
            ON CAST(SUBSTRING(t.source, 8) AS UNSIGNED) = pr.procedure_report_id
        WHERE
            t.source LIKE 'result:%'
            AND t.status IN (
                'requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'
            )
            AND pr.review_status = 'reviewed'
            AND (
                t.owner_type IS NULL
                OR (
                    t.owner_type = 'Practitioner'
                    AND EXISTS (
                        SELECT 1 FROM users AS su
                        WHERE su.uuid = t.owner_uuid AND su.username <> ''
                    )
                )
            )
        ORDER BY t.id
        SQL;

    /** Open patient-request tasks whose request was decided or withdrawn. */
    private const DECIDED_REQUESTS = <<<'SQL'
        SELECT
            t.uuid,
            rr.status AS outcome
        FROM task AS t
        INNER JOIN
            patient_review_request AS rr
            ON CAST(SUBSTRING_INDEX(t.source, ':', -1) AS UNSIGNED) = rr.id
        WHERE
            (t.source LIKE 'app-request:%' OR t.source LIKE 'portal-request:%')
            AND t.status IN (
                'requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'
            )
            AND rr.status NOT IN ('pending', 'awaiting_payment')
            AND (
                t.owner_type IS NULL
                OR (
                    t.owner_type = 'Practitioner'
                    AND EXISTS (
                        SELECT 1 FROM users AS su
                        WHERE su.uuid = t.owner_uuid AND su.username <> ''
                    )
                )
            )
        ORDER BY t.id
        SQL;

    public function __construct(private TaskList $list)
    {
    }

    /** Each kind of source as it is set up; a kind with no row is off. */
    public function sourceSetups(): array
    {
        $rows = [];
        foreach (QueryUtils::fetchRecords('SELECT source, enabled, queue FROM task_source') as $record) {
            if (is_string($record['source'] ?? null)) {
                $rows[$record['source']] = $record;
            }
        }
        $setups = [];
        foreach (TaskSourceKind::cases() as $kind) {
            $queue = $rows[$kind->value]['queue'] ?? null;
            $setups[] = new TaskSourceSetup(
                $kind,
                is_numeric($rows[$kind->value]['enabled'] ?? null) && (int)$rows[$kind->value]['enabled'] === 1,
                is_string($queue) && $queue !== '' ? $queue : null,
            );
        }
        return $setups;
    }

    /** Stores a source's setup; turning it on starts its cursor at the newest row now. */
    public function saveSourceSetup(TaskSourceSetup $setup): void
    {
        // A task no one in particular gets waits in the queue; with none, it would reach no inbox.
        if ($setup->enabled && $setup->queue === null) {
            throw new \DomainException('A task source that is on needs a queue');
        }
        if ($setup->queue !== null && !array_key_exists($setup->queue, $this->list->queues())) {
            throw new \DomainException('There is no task queue ' . $setup->queue);
        }
        $newest = match ($setup->kind) {
            TaskSourceKind::Result => 'SELECT COALESCE(MAX(procedure_report_id), 0) AS n FROM procedure_report',
            TaskSourceKind::PatientRequest => 'SELECT COALESCE(MAX(id), 0) AS n FROM patient_review_request',
        };
        QueryUtils::inTransaction(static function () use ($setup, $newest): void {
            $was = QueryUtils::querySingleRow('SELECT enabled FROM task_source WHERE source = ? FOR UPDATE', [$setup->kind->value]);
            $wasOn = is_array($was) && is_numeric($was['enabled'] ?? null) && (int)$was['enabled'] === 1;
            if (!is_array($was)) {
                QueryUtils::sqlStatementThrowException('INSERT INTO task_source (source, enabled, queue, last_id) VALUES (?, 0, NULL, 0)', [$setup->kind->value]);
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE task_source SET enabled = ?, queue = ? WHERE source = ?',
                [$setup->enabled ? 1 : 0, $setup->queue, $setup->kind->value]
            );
            if ($setup->enabled && !$wasOn) {
                $last = QueryUtils::fetchSingleValue($newest, 'n');
                QueryUtils::sqlStatementThrowException(
                    'UPDATE task_source SET last_id = ?, prev_id = ? WHERE source = ?',
                    [is_numeric($last) ? (int)$last : 0, is_numeric($last) ? (int)$last : 0, $setup->kind->value]
                );
            }
        });
    }

    /**
     * What arrived for a source after its cursor that still needs someone and has no task, oldest
     * first. The rows since the sweep before last are read again: one that committed after a
     * higher one was read (two overlapping saves) is found on the next sweep, not passed over.
     */
    public function newSourceRecords(TaskSourceKind $kind, int $limit): array
    {
        $prev = QueryUtils::fetchSingleValue('SELECT LEAST(prev_id, last_id) AS n FROM task_source WHERE source = ?', 'n', [$kind->value]);
        $after = is_numeric($prev) ? (int)$prev : 0;
        $sql = match ($kind) {
            TaskSourceKind::Result => self::NEW_RESULTS,
            TaskSourceKind::PatientRequest => self::NEW_PATIENT_REQUESTS,
        };
        $records = [];
        foreach (QueryUtils::fetchRecords($sql . ' LIMIT ' . max(1, $limit), [$after]) as $record) {
            $built = match ($kind) {
                TaskSourceKind::Result => self::resultRecord($record),
                TaskSourceKind::PatientRequest => self::requestRecord($record),
            };
            if ($built !== null) {
                $records[] = $built;
            }
        }
        return $records;
    }

    /**
     * Moves a source's cursor on, never back. A finished sweep keeps where the cursor was for one
     * more look; one stopped part way keeps the rows to read again as they were, so none it
     * didn't reach is left behind.
     */
    public function advanceSource(TaskSourceKind $kind, int $lastId, bool $finished = true): void
    {
        if (!$finished) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE task_source SET last_id = GREATEST(last_id, ?) WHERE source = ?',
                [$lastId, $kind->value]
            );
            return;
        }
        // MySQL applies SET left to right: prev_id takes last_id before last_id moves on.
        QueryUtils::sqlStatementThrowException(
            'UPDATE task_source SET prev_id = last_id, last_id = GREATEST(last_id, ?) WHERE source = ?',
            [$lastId, $kind->value]
        );
    }

    /** The task a source key already has, or null. */
    public function taskForSource(string $key): ?string
    {
        return $this->list->taskForSource($key);
    }

    /** Open tasks of a kind whose source was dealt with, and how each ends. */
    public function activeQueue(string $queue): ?string
    {
        return $this->list->activeQueueId($queue);
    }

    public function abnormalRoutineResultTasks(int $limit): array
    {
        $uuids = [];
        foreach (QueryUtils::fetchRecords(self::ABNORMAL_ROUTINE_RESULTS . ' LIMIT ' . max(1, $limit)) as $record) {
            if (is_string($record['uuid'] ?? null) && $record['uuid'] !== '') {
                $uuids[] = UuidRegistry::uuidToString($record['uuid']);
            }
        }
        return $uuids;
    }

    /** Open tasks of a kind whose source was dealt with, and how each ends. */
    public function resolvedSourceTasks(TaskSourceKind $kind, int $limit): array
    {
        $sql = match ($kind) {
            TaskSourceKind::Result => self::REVIEWED_RESULTS,
            TaskSourceKind::PatientRequest => self::DECIDED_REQUESTS,
        };
        $resolved = [];
        foreach (QueryUtils::fetchRecords($sql . ' LIMIT ' . max(1, $limit)) as $record) {
            if (!is_string($record['uuid'] ?? null) || $record['uuid'] === '') {
                continue;
            }
            $cancelled = ($record['outcome'] ?? null) === 'cancelled';
            $resolved[] = [
                'uuid' => UuidRegistry::uuidToString($record['uuid']),
                'status' => $cancelled ? TaskStatus::Cancelled : TaskStatus::Completed,
                'reason' => match ($kind) {
                    TaskSourceKind::Result => TaskAutoReason::ResultReviewed,
                    TaskSourceKind::PatientRequest => $cancelled ? TaskAutoReason::RequestCancelled : TaskAutoReason::RequestDecided,
                },
            ];
        }
        return $resolved;
    }

    /**
     * A result row as a task source: for its ordering provider, urgent when a value is abnormal.
     *
     * @param array<mixed> $record
     */
    private static function resultRecord(array $record): ?TaskSourceRecord
    {
        $id = $record['procedure_report_id'] ?? null;
        if (!is_numeric($id)) {
            return null;
        }
        $id = (int)$id;
        $uuid = $record['uuid'] ?? null;
        if (!is_string($uuid) || $uuid === '') {
            // A report the UUID service hasn't reached yet gets its uuid now, for the task's focus.
            UuidRegistry::createMissingUuidForRow('procedure_report', 'procedure_report_id', $id);
            $uuid = QueryUtils::fetchSingleValue('SELECT uuid FROM procedure_report WHERE procedure_report_id = ?', 'uuid', [$id]);
        }
        $name = is_string($record['procedure_name'] ?? null) ? trim($record['procedure_name']) : '';
        $code = is_string($record['procedure_code'] ?? null) ? trim($record['procedure_code']) : '';
        $patientId = $record['patient_id'] ?? null;
        $providerId = $record['provider_id'] ?? null;
        return new TaskSourceRecord(
            $id,
            'result:' . $id,
            is_numeric($patientId) && (int)$patientId > 0 ? (int)$patientId : null,
            is_numeric($providerId) && (int)$providerId > 0 ? (int)$providerId : null,
            $name !== '' ? $name : ($code !== '' ? $code : '#' . $id),
            is_numeric($record['abnormal'] ?? null) && (int)$record['abnormal'] === 1 ? TaskPriority::Urgent : TaskPriority::Routine,
            is_string($uuid) && $uuid !== '' ? 'DiagnosticReport' : null,
            is_string($uuid) && $uuid !== '' ? UuidRegistry::uuidToString($uuid) : null,
        );
    }

    /**
     * A patient's request as a task source, keyed by where staff review it.
     *
     * @param array<mixed> $record
     */
    private static function requestRecord(array $record): ?TaskSourceRecord
    {
        $id = $record['id'] ?? null;
        if (!is_numeric($id)) {
            return null;
        }
        $id = (int)$id;
        $type = is_string($record['type'] ?? null) ? $record['type'] : '';
        $summary = is_string($record['summary'] ?? null) ? trim($record['summary']) : '';
        $patientId = $record['pid'] ?? null;
        return new TaskSourceRecord(
            $id,
            ($type === 'fhir-write' ? 'app-request:' : 'portal-request:') . $id,
            is_numeric($patientId) && (int)$patientId > 0 ? (int)$patientId : null,
            null,
            $summary !== '' ? $summary : ($type !== '' ? $type : '#' . $id),
        );
    }
}
