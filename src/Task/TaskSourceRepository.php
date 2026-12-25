<?php

/**
 * The sources OpenEMR opens tasks for on its own, against the database: their setup and cursors
 * (task_source), what has arrived in procedure_report, patient_review_request, onsite_mail and
 * patient_flag_history since, patients' flag answers about to lapse, and which of their tasks'
 * results, requests, messages and flags have been dealt with.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use Composer\Pcre\Preg;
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

    /**
     * Portal messages patients sent to staff after the cursor that staff haven't opened: the staff
     * member's own copy (owner and recipient both them, and a user, active or not), with that person
     * when they are an active user; a message to anyone else isn't staff work. One row per message. patient_access_onsite.portal_username has no unique key, so a username two
     * patients share names no one patient: the task is opened without one rather than for a guess.
     */
    private const NEW_PORTAL_MESSAGES = <<<'SQL'
        SELECT
            m.id,
            (
                SELECT IF(COUNT(DISTINCT pao.pid) = 1, MIN(pao.pid), NULL)
                FROM patient_access_onsite AS pao
                WHERE pao.portal_username = m.sender_id
            ) AS pid,
            u.id AS user_id
        FROM onsite_mail AS m
        LEFT JOIN
            users AS u
            ON
                m.owner = u.username
                AND u.active = 1
                AND u.username <> ''
        WHERE
            m.id > ?
            AND m.owner = m.recipient_id
            AND m.deleted = 0
            AND m.message_status = 'New'
            AND EXISTS (
                SELECT 1 FROM patient_access_onsite AS sender
                WHERE sender.portal_username = m.sender_id
            )
            AND EXISTS (
                SELECT 1 FROM users AS staff
                WHERE staff.username = m.recipient_id AND staff.username <> ''
            )
            AND NOT EXISTS (
                SELECT 1 FROM task AS t
                WHERE t.source = CONCAT('core/portal-message:', m.id)
            )
        ORDER BY m.id
        SQL;

    /** Open portal-message tasks whose message staff read, answered, finished or deleted. */
    private const HANDLED_MESSAGES = <<<'SQL'
        SELECT
            t.uuid,
            IF(m.id IS NULL OR m.deleted = 1, 'deleted', 'handled') AS outcome
        FROM task AS t
        LEFT JOIN
            onsite_mail AS m
            ON CAST(SUBSTRING(t.source, 21) AS UNSIGNED) = m.id
        WHERE
            t.source LIKE 'core/portal-message:%'
            AND t.status IN (
                'requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'
            )
            AND (m.id IS NULL OR m.deleted = 1 OR m.message_status <> 'New')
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

    /**
     * Changes to patients' flags that gave an answer ticked to open a task, still the flag's answer
     * now and the flag's latest change, on a flag tasks may name (active, and not limited to some
     * users by an ACO), with no task yet and none open for the same answer (set again, say). The
     * caller adds what to look at: after the cursor, or one patient's flag.
     */
    private const NEW_FLAG_ANSWERS = <<<'SQL'
        SELECT
            h.id,
            h.pid
        FROM patient_flag_history AS h
        INNER JOIN task_flag_answer AS a ON h.new_option_id = a.option_id
        INNER JOIN
            patient_flag_definition AS d
            ON
                h.flag_definition_id = d.id
                AND d.active = 1
                AND d.aco_spec = ''
        -- A retired answer opens no task, though it stays ticked where no one can see it.
        INNER JOIN patient_flag_option AS o ON h.new_option_id = o.id AND o.active = 1
        INNER JOIN
            patient_flag AS pf
            ON
                h.pid = pf.pid
                AND h.flag_definition_id = pf.flag_definition_id
                AND h.new_option_id = pf.flag_option_id
        WHERE
            h.id = (
                SELECT MAX(h2.id) FROM patient_flag_history AS h2
                WHERE
                    h2.pid = h.pid
                    AND h2.flag_definition_id = h.flag_definition_id
            )
            AND NOT EXISTS (
                SELECT 1 FROM task AS t
                WHERE t.source = CONCAT('core/flag:', h.id)
            )
            AND NOT EXISTS (
                SELECT 1
                FROM task AS t2
                INNER JOIN
                    patient_flag_history AS h3
                    ON CAST(SUBSTRING(t2.source, 11) AS UNSIGNED) = h3.id
                WHERE
                    t2.source LIKE 'core/flag:%'
                    AND t2.status IN (
                        'requested', 'received', 'accepted',
                        'ready', 'in-progress', 'on-hold'
                    )
                    AND h3.pid = h.pid
                    AND h3.flag_definition_id = h.flag_definition_id
                    AND h3.new_option_id = h.new_option_id
            )
        SQL;

    /** Open flag-answer tasks whose patient's flag no longer has that answer (changed or cleared). */
    private const CHANGED_FLAGS = <<<'SQL'
        SELECT
            t.uuid,
            t.patient_id,
            'changed' AS outcome
        FROM task AS t
        INNER JOIN
            patient_flag_history AS h
            ON CAST(SUBSTRING(t.source, 11) AS UNSIGNED) = h.id
        LEFT JOIN
            patient_flag AS pf
            ON
                h.pid = pf.pid
                AND h.flag_definition_id = pf.flag_definition_id
        WHERE
            t.source LIKE 'core/flag:%'
            AND t.status IN (
                'requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'
            )
            AND (pf.id IS NULL OR pf.flag_option_id <> h.new_option_id)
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

    /**
     * Patients' flag answers lapsing within the lead days (bound first), or lapsed in the last 30
     * days, on a flag tasks may name, with no task yet to renew that answer by that date.
     */
    private const FLAG_RENEWALS = <<<'SQL'
        SELECT
            pf.id,
            pf.pid,
            pf.expires_at
        FROM patient_flag AS pf
        INNER JOIN
            patient_flag_definition AS d
            ON
                pf.flag_definition_id = d.id
                AND d.active = 1
                AND d.aco_spec = ''
        INNER JOIN patient_flag_option AS o ON pf.flag_option_id = o.id
        WHERE
            pf.expires_at IS NOT NULL
            AND pf.expires_at <= NOW() + INTERVAL ? DAY
            AND pf.expires_at > NOW() - INTERVAL 30 DAY
            AND NOT EXISTS (
                SELECT 1 FROM task AS t
                WHERE
                    t.source = CONCAT(
                        'core/flag-renew:', pf.id, ':',
                        DATE_FORMAT(pf.expires_at, '%Y%m%d%H%i%s')
                    )
            )
        ORDER BY pf.expires_at
        SQL;

    /**
     * Open renew tasks whose answer was set again (its lapse date moved: renewed), or cleared or
     * answered with no lapse date (the flag row is gone, or it no longer lapses: changed).
     */
    private const RENEWED_FLAGS = <<<'SQL'
        SELECT
            t.uuid,
            t.patient_id,
            IF(pf.id IS NULL OR pf.expires_at IS NULL, 'changed', 'renewed') AS outcome
        FROM task AS t
        LEFT JOIN
            patient_flag AS pf
            ON
                CAST(
                    SUBSTRING_INDEX(SUBSTRING(t.source, 17), ':', 1) AS UNSIGNED
                ) = pf.id
        WHERE
            t.source LIKE 'core/flag-renew:%'
            AND t.status IN (
                'requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'
            )
            AND (
                pf.id IS NULL
                OR pf.expires_at IS NULL
                OR DATE_FORMAT(pf.expires_at, '%Y%m%d%H%i%s')
                <> SUBSTRING_INDEX(t.source, ':', -1)
            )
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

    /** The answers of the flags tasks may name, in the order the flags and answers are shown. */
    private const FLAG_ANSWER_CHOICES = <<<'SQL'
        SELECT
            o.id,
            d.title AS flag_title,
            o.title AS answer_title,
            o.action_text,
            a.option_id IS NOT NULL AS opens_task
        FROM patient_flag_option AS o
        INNER JOIN patient_flag_definition AS d ON o.flag_definition_id = d.id
        LEFT JOIN task_flag_answer AS a ON o.id = a.option_id
        WHERE
            d.active = 1
            AND d.aco_spec = ''
            AND o.active = 1
        ORDER BY d.seq, d.title, o.seq, o.title
        SQL;

    /**
     * The flag answer a flag-answer task (core/flag:{patient_flag_history.id}) was opened for, with
     * the flag's ACO, so it is shown only to those who may see the flag now.
     */
    private const FLAG_OF_ANSWER_TASK = <<<'SQL'
        SELECT
            d.title AS flag_title,
            d.aco_spec,
            o.title AS answer_title,
            o.action_text,
            NULL AS expires_at
        FROM patient_flag_history AS h
        INNER JOIN patient_flag_definition AS d ON h.flag_definition_id = d.id
        INNER JOIN patient_flag_option AS o ON h.new_option_id = o.id
        WHERE h.id = ?
        SQL;

    /** The flag answer a renew task (core/flag-renew:{patient_flag.id}:{lapse}) is for, as it stands now. */
    private const FLAG_OF_RENEW_TASK = <<<'SQL'
        SELECT
            d.title AS flag_title,
            d.aco_spec,
            o.title AS answer_title,
            o.action_text,
            pf.expires_at
        FROM patient_flag AS pf
        INNER JOIN patient_flag_definition AS d ON pf.flag_definition_id = d.id
        INNER JOIN patient_flag_option AS o ON pf.flag_option_id = o.id
        WHERE pf.id = ?
        SQL;

    public function __construct(private TaskList $list)
    {
    }

    /** Each kind of source as it is set up; a kind with no row is off. */
    public function sourceSetups(): array
    {
        $rows = [];
        foreach (QueryUtils::fetchRecords('SELECT source, enabled, queue, lead_days FROM task_source') as $record) {
            if (is_string($record['source'] ?? null)) {
                $rows[$record['source']] = $record;
            }
        }
        $setups = [];
        foreach (TaskSourceKind::cases() as $kind) {
            $queue = $rows[$kind->value]['queue'] ?? null;
            $leadDays = $rows[$kind->value]['lead_days'] ?? null;
            $setups[] = new TaskSourceSetup(
                $kind,
                is_numeric($rows[$kind->value]['enabled'] ?? null) && (int)$rows[$kind->value]['enabled'] === 1,
                is_string($queue) && $queue !== '' ? $queue : null,
                $kind === TaskSourceKind::PatientFlag && is_numeric($leadDays) ? (int)$leadDays : null,
            );
        }
        return $setups;
    }

    /**
     * Stores a source's setup, and for patient flags the answers that open a task, in one
     * transaction; turning it on starts its cursor at the newest row now.
     */
    public function saveSourceSetup(TaskSourceSetup $setup, ?array $flagAnswers = null): void
    {
        // A task no one in particular gets waits in the queue; with none, it would reach no inbox.
        if ($setup->enabled && $setup->queue === null) {
            throw new \DomainException('A task source that is on needs a queue');
        }
        if ($setup->queue !== null && !array_key_exists($setup->queue, $this->list->queues())) {
            throw new \DomainException('There is no task queue ' . $setup->queue);
        }
        if ($setup->leadDays !== null && ($setup->leadDays < 0 || $setup->leadDays > TaskSourceSetup::MAX_LEAD_DAYS)) {
            throw new \DomainException('Days ahead to renew must be 0 to ' . TaskSourceSetup::MAX_LEAD_DAYS);
        }
        $newest = match ($setup->kind) {
            TaskSourceKind::Result => 'SELECT COALESCE(MAX(procedure_report_id), 0) AS n FROM procedure_report',
            TaskSourceKind::PatientRequest => 'SELECT COALESCE(MAX(id), 0) AS n FROM patient_review_request',
            TaskSourceKind::PortalMessage => 'SELECT COALESCE(MAX(id), 0) AS n FROM onsite_mail',
            TaskSourceKind::PatientFlag => 'SELECT COALESCE(MAX(id), 0) AS n FROM patient_flag_history',
        };
        // Answers of flags the page doesn't offer (retired, or limited to some users) are left as they are.
        $offered = $setup->kind === TaskSourceKind::PatientFlag && $flagAnswers !== null
            ? array_map(static fn(TaskFlagAnswerChoice $choice): int => $choice->optionId, $this->flagAnswerChoices())
            : null;
        QueryUtils::inTransaction(static function () use ($setup, $newest, $offered, $flagAnswers): void {
            $was = QueryUtils::querySingleRow('SELECT enabled FROM task_source WHERE source = ? FOR UPDATE', [$setup->kind->value]);
            $wasOn = is_array($was) && is_numeric($was['enabled'] ?? null) && (int)$was['enabled'] === 1;
            if (!is_array($was)) {
                QueryUtils::sqlStatementThrowException('INSERT INTO task_source (source, enabled, queue, last_id) VALUES (?, 0, NULL, 0)', [$setup->kind->value]);
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE task_source SET enabled = ?, queue = ?, lead_days = ? WHERE source = ?',
                [$setup->enabled ? 1 : 0, $setup->queue, $setup->kind === TaskSourceKind::PatientFlag ? $setup->leadDays : null, $setup->kind->value]
            );
            if ($setup->enabled && !$wasOn) {
                $last = QueryUtils::fetchSingleValue($newest, 'n');
                QueryUtils::sqlStatementThrowException(
                    'UPDATE task_source SET last_id = ?, prev_id = ? WHERE source = ?',
                    [is_numeric($last) ? (int)$last : 0, is_numeric($last) ? (int)$last : 0, $setup->kind->value]
                );
            }
            if ($offered !== null && $offered !== []) {
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM task_flag_answer WHERE option_id IN (' . implode(', ', array_fill(0, count($offered), '?')) . ')',
                    $offered
                );
                foreach (array_intersect($offered, $flagAnswers) as $optionId) {
                    QueryUtils::sqlStatementThrowException('INSERT INTO task_flag_answer (option_id) VALUES (?)', [$optionId]);
                }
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
            TaskSourceKind::PortalMessage => self::NEW_PORTAL_MESSAGES,
            TaskSourceKind::PatientFlag => self::NEW_FLAG_ANSWERS . ' AND h.id > ? ORDER BY h.id',
        };
        $records = [];
        foreach (QueryUtils::fetchRecords($sql . ' LIMIT ' . max(1, $limit), [$after]) as $record) {
            $built = match ($kind) {
                TaskSourceKind::Result => self::resultRecord($record),
                TaskSourceKind::PatientRequest => self::requestRecord($record),
                TaskSourceKind::PortalMessage => self::messageRecord($record),
                TaskSourceKind::PatientFlag => self::flagAnswer($record),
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
        $queries = match ($kind) {
            TaskSourceKind::Result => [self::REVIEWED_RESULTS],
            TaskSourceKind::PatientRequest => [self::DECIDED_REQUESTS],
            TaskSourceKind::PortalMessage => [self::HANDLED_MESSAGES],
            TaskSourceKind::PatientFlag => [self::CHANGED_FLAGS, self::RENEWED_FLAGS],
        };
        $resolved = [];
        foreach ($queries as $sql) {
            $resolved = [...$resolved, ...self::endings($kind, QueryUtils::fetchRecords($sql . ' LIMIT ' . max(1, $limit)))];
        }
        return $resolved;
    }

    /**
     * One patient's open flag tasks whose flag has changed since, and how each ends: what a flag
     * change for that patient closes, without waiting behind other patients' tasks.
     *
     * @return list<array{uuid: string, status: TaskStatus, reason: TaskAutoReason}>
     */
    public function resolvedFlagTasksFor(int $patientId): array
    {
        $resolved = [];
        foreach ([self::CHANGED_FLAGS, self::RENEWED_FLAGS] as $sql) {
            // $sql is one of this class's own queries; the patient is bound.
            $records = QueryUtils::fetchRecords('SELECT r.uuid, r.outcome FROM (' . $sql . ') AS r WHERE r.patient_id = ?', [$patientId]);
            $resolved = [...$resolved, ...self::endings(TaskSourceKind::PatientFlag, $records)];
        }
        return $resolved;
    }

    /**
     * The resolved tasks among rows of a resolution query, each with how it ends.
     *
     * @param list<array<mixed>> $records
     * @return list<array{uuid: string, status: TaskStatus, reason: TaskAutoReason}>
     */
    private static function endings(TaskSourceKind $kind, array $records): array
    {
        $resolved = [];
        foreach ($records as $record) {
            if (!is_string($record['uuid'] ?? null) || $record['uuid'] === '') {
                continue;
            }
            $outcome = is_string($record['outcome'] ?? null) ? $record['outcome'] : '';
            [$status, $reason] = self::ending($kind, $outcome);
            $resolved[] = ['uuid' => UuidRegistry::uuidToString($record['uuid']), 'status' => $status, 'reason' => $reason];
        }
        return $resolved;
    }

    /** The task a patient's flag calls for as just changed, or null. */
    public function flagAnswerRecord(int $patientId, int $flagDefinitionId): ?TaskSourceRecord
    {
        $record = QueryUtils::querySingleRow(
            self::NEW_FLAG_ANSWERS . ' AND h.pid = ? AND h.flag_definition_id = ?',
            [$patientId, $flagDefinitionId]
        );
        return is_array($record) ? self::flagAnswer($record) : null;
    }

    /** Answers lapsing within the lead days, or lapsed lately, with no renew task yet. */
    public function flagRenewals(int $leadDays, int $limit): array
    {
        $records = [];
        foreach (QueryUtils::fetchRecords(self::FLAG_RENEWALS . ' LIMIT ' . max(1, $limit), [max(0, $leadDays)]) as $record) {
            $built = self::renewal($record);
            if ($built !== null) {
                $records[] = $built;
            }
        }
        return $records;
    }

    /** Every answer of the flags tasks may name, and whether it opens a task. */
    public function flagAnswerChoices(): array
    {
        $choices = [];
        foreach (QueryUtils::fetchRecords(self::FLAG_ANSWER_CHOICES) as $record) {
            if (!is_numeric($record['id'] ?? null)) {
                continue;
            }
            $choices[] = new TaskFlagAnswerChoice(
                (int)$record['id'],
                is_string($record['flag_title'] ?? null) ? $record['flag_title'] : '',
                is_string($record['answer_title'] ?? null) ? $record['answer_title'] : '',
                is_string($record['action_text'] ?? null) ? $record['action_text'] : '',
                is_numeric($record['opens_task'] ?? null) && (int)$record['opens_task'] === 1,
            );
        }
        return $choices;
    }

    /**
     * The patient flag a flag task is about, read now rather than copied into the task: null for a
     * task that isn't a flag's, or whose flag answer is gone.
     */
    public function flagForTask(string $source): ?TaskFlagDetails
    {
        if (str_starts_with($source, TaskSourceKind::FLAG_RENEW_PREFIX)) {
            $id = strstr(substr($source, strlen(TaskSourceKind::FLAG_RENEW_PREFIX)), ':', true);
            $sql = self::FLAG_OF_RENEW_TASK;
        } elseif (str_starts_with($source, TaskSourceKind::FLAG_PREFIX)) {
            $id = substr($source, strlen(TaskSourceKind::FLAG_PREFIX));
            $sql = self::FLAG_OF_ANSWER_TASK;
        } else {
            return null;
        }
        if ($id === false || !ctype_digit($id)) {
            return null;
        }
        $record = QueryUtils::querySingleRow($sql, [(int)$id]);
        if (!is_array($record)) {
            return null;
        }
        $expires = is_string($record['expires_at'] ?? null) && $record['expires_at'] !== ''
            ? new \DateTimeImmutable($record['expires_at'])
            : null;
        return new TaskFlagDetails(
            is_string($record['flag_title'] ?? null) ? trim($record['flag_title']) : '',
            is_string($record['answer_title'] ?? null) ? trim($record['answer_title']) : '',
            is_string($record['action_text'] ?? null) ? trim($record['action_text']) : '',
            is_string($record['aco_spec'] ?? null) ? $record['aco_spec'] : '',
            $expires,
        );
    }

    /**
     * How a task the source's queries found dealt with ends now, read again just before it is
     * closed: null when it no longer is (a flag answered away and back again meanwhile leaves its
     * task open), and the current ending otherwise (a renewal whose flag was cleared since is changed,
     * not renewed).
     *
     * @return ?array{status: TaskStatus, reason: TaskAutoReason}
     */
    public function currentEnding(TaskSourceKind $kind, string $uuid): ?array
    {
        $queries = match ($kind) {
            TaskSourceKind::Result => [self::REVIEWED_RESULTS],
            TaskSourceKind::PatientRequest => [self::DECIDED_REQUESTS],
            TaskSourceKind::PortalMessage => [self::HANDLED_MESSAGES],
            TaskSourceKind::PatientFlag => [self::CHANGED_FLAGS, self::RENEWED_FLAGS],
        };
        foreach ($queries as $sql) {
            // $sql is one of this class's own queries, chosen by the match above; the uuid is bound.
            $record = QueryUtils::querySingleRow(
                'SELECT resolved.outcome FROM (' . $sql . ') AS resolved WHERE resolved.uuid = ? LIMIT 1',
                [UuidRegistry::uuidToBytes($uuid)]
            );
            if (is_array($record)) {
                [$status, $reason] = self::ending($kind, is_string($record['outcome'] ?? null) ? $record['outcome'] : '');
                return ['status' => $status, 'reason' => $reason];
            }
        }
        return null;
    }

    /**
     * How a task whose source was dealt with ends, from the outcome its query gives.
     *
     * @return array{TaskStatus, TaskAutoReason}
     */
    private static function ending(TaskSourceKind $kind, string $outcome): array
    {
        return match ($kind) {
            TaskSourceKind::Result => [TaskStatus::Completed, TaskAutoReason::ResultReviewed],
            TaskSourceKind::PatientRequest => $outcome === 'cancelled'
                ? [TaskStatus::Cancelled, TaskAutoReason::RequestCancelled]
                : [TaskStatus::Completed, TaskAutoReason::RequestDecided],
            TaskSourceKind::PortalMessage => $outcome === 'deleted'
                ? [TaskStatus::Cancelled, TaskAutoReason::MessageDeleted]
                : [TaskStatus::Completed, TaskAutoReason::MessageHandled],
            TaskSourceKind::PatientFlag => $outcome === 'renewed'
                ? [TaskStatus::Completed, TaskAutoReason::FlagRenewed]
                : [TaskStatus::Cancelled, TaskAutoReason::FlagChanged],
        };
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

    /**
     * A patient's portal message as a task source: for the staff member it was sent to, when they
     * are an active user, and otherwise for the source's queue.
     *
     * @param array<mixed> $record
     */
    private static function messageRecord(array $record): ?TaskSourceRecord
    {
        $id = $record['id'] ?? null;
        if (!is_numeric($id)) {
            return null;
        }
        $id = (int)$id;
        $patientId = $record['pid'] ?? null;
        $userId = $record['user_id'] ?? null;
        return new TaskSourceRecord(
            $id,
            TaskSourceKind::PORTAL_MESSAGE_PREFIX . $id,
            is_numeric($patientId) && (int)$patientId > 0 ? (int)$patientId : null,
            is_numeric($userId) && (int)$userId > 0 ? (int)$userId : null,
            // Not the subject: the task's readers aren't the mailbox's, so the message stays in the mailbox.
            xl('Read the portal message'),
        );
    }

    /**
     * A change to a patient's flag as a task source: the flag and its answer, then what staff
     * should do for it, in the source's queue.
     *
     * @param array<mixed> $record
     */
    private static function flagAnswer(array $record): ?TaskSourceRecord
    {
        $id = $record['id'] ?? null;
        $patientId = $record['pid'] ?? null;
        if (!is_numeric($id) || !is_numeric($patientId)) {
            return null;
        }
        return new TaskSourceRecord(
            (int)$id,
            TaskSourceKind::FLAG_PREFIX . (int)$id,
            (int)$patientId > 0 ? (int)$patientId : null,
            null,
            xl('Follow up on a patient flag'),
        );
    }

    /**
     * A patient's flag answer about to lapse as a task: renew it, keyed by the flag and the date it
     * lapses, so answering it again (a later date) is a new one.
     *
     * @param array<mixed> $record
     */
    private static function renewal(array $record): ?TaskSourceRecord
    {
        $id = $record['id'] ?? null;
        $patientId = $record['pid'] ?? null;
        $expires = $record['expires_at'] ?? null;
        if (!is_numeric($id) || !is_numeric($patientId) || !is_string($expires) || $expires === '') {
            return null;
        }
        return new TaskSourceRecord(
            (int)$id,
            TaskSourceKind::FLAG_RENEW_PREFIX . (int)$id . ':' . Preg::replace('/\D/', '', $expires),
            (int)$patientId > 0 ? (int)$patientId : null,
            null,
            xl('Renew a patient flag'),
        );
    }
}
