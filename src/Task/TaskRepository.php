<?php

/**
 * The task list's reads, from task, task_note and task_queue_member, with the names the list shows:
 * the patient's, the owner's, the queue's and the creator's.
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
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\TaskService;

final class TaskRepository implements TaskList, TaskQueueAdmin, TaskSweepQueries, TaskSettings
{
    public const QUEUE_LIST = 'task_queue';

    private const DB_FORMAT = 'Y-m-d H:i:s';

    /** Each task with the names the list shows. Owners that are users here are Practitioners; outside ones, Organizations. */
    private const SELECT = <<<'SQL'
        SELECT
            t.id,
            t.uuid,
            t.status,
            t.priority,
            t.description,
            t.code,
            t.patient_id,
            t.focus_type,
            t.focus_uuid,
            t.part_of_uuid,
            t.owner_type,
            t.queue,
            t.recurrence,
            t.recurrence_day,
            t.source,
            t.due_date,
            t.authored_on,
            t.status_reason,
            t.version,
            t.snoozed_until,
            t.updated_by,
            p.fname AS patient_fname,
            p.lname AS patient_lname,
            p.pubpid AS patient_pubpid,
            ou.id AS owner_user_id,
            ou.username AS owner_username,
            ou.fname AS owner_fname,
            ou.lname AS owner_lname,
            ou.organization AS owner_organization,
            q.option_id AS queue_option_id,
            q.title AS queue_title,
            q.activity AS queue_activity,
            cu.fname AS creator_fname,
            cu.lname AS creator_lname,
            fr.procedure_order_id AS focus_order_id,
            rt.id AS referral_id,
            ru.id AS requester_user_id,
            ru.username AS requester_username,
            ru.active AS requester_active,
            ru.fname AS requester_fname,
            ru.lname AS requester_lname
        FROM task AS t
        LEFT JOIN patient_data AS p ON t.patient_id = p.pid
        LEFT JOIN
            users AS ou
            ON
                t.owner_uuid = ou.uuid
                AND t.owner_type IN ('Practitioner', 'Organization')
        LEFT JOIN
            list_options AS q
            ON q.list_id = 'task_queue' AND t.queue = q.option_id
        LEFT JOIN users AS cu ON t.created_by = cu.id
        LEFT JOIN
            procedure_report AS fr
            ON t.focus_type = 'DiagnosticReport' AND t.focus_uuid = fr.uuid
        LEFT JOIN
            transactions AS rt
            ON t.focus_type = 'ServiceRequest' AND t.focus_uuid = rt.uuid
        LEFT JOIN
            users AS ru
            ON t.requester_type = 'Practitioner' AND t.requester_uuid = ru.uuid
        SQL;

    /**
     * Open staff tasks, not on hold, overdue past their queue's wait since they were due or last
     * escalated, with a step left: a priority to raise, or a queue to move to.
     */
    private const DUE_FOR_ESCALATION = <<<'SQL'
        SELECT
            t.uuid,
            t.version,
            t.patient_id,
            t.status,
            t.priority,
            t.queue,
            eq.option_id AS escalate_to
        FROM task AS t
        INNER JOIN task_queue_setting AS s ON t.queue = s.queue
        -- A queue retired since it was chosen is no queue to move to.
        LEFT JOIN
            list_options AS eq
            ON
                eq.list_id = 'task_queue'
                AND s.escalate_to = eq.option_id
                AND eq.activity = 1
        WHERE
            t.status IN ('requested', 'received', 'accepted', 'ready', 'in-progress')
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
            AND t.due_date IS NOT NULL
            -- Snoozed, it waits: moved now, it would leave its owner without reaching the next inbox.
            AND (t.snoozed_until IS NULL OR t.snoozed_until <= ?)
            AND s.escalate_after_hours IS NOT NULL
            AND TIMESTAMPADD(
                HOUR,
                s.escalate_after_hours,
                GREATEST(t.due_date, COALESCE(t.escalated_at, t.due_date))
            )
            <= ?
            AND NOT (
                COALESCE(t.priority, '') = 'stat'
                AND (eq.option_id IS NULL OR eq.option_id = t.queue)
            )
            -- A referral's own task keeps its recipient: the referral names who does the work.
            AND NOT (
                t.owner_type IS NOT NULL
                AND t.part_of_uuid IS NULL
                AND COALESCE(t.code, '') = 'fulfill'
                AND t.focus_type = 'ServiceRequest'
                AND COALESCE(t.priority, '') = 'stat'
                AND EXISTS (
                    SELECT 1 FROM transactions AS rt
                    WHERE rt.uuid = t.focus_uuid
                )
            )
        ORDER BY t.due_date, t.id
        SQL;

    /** The version of the task the user last saw (bound once): 0 for none. */
    private const SEEN = 'COALESCE((SELECT ts.version FROM task_seen AS ts WHERE ts.task_id = t.id AND ts.user_id = ?), 0)';

    /** Whether the user marked the task new (bound once). */
    private const MARKED = 'EXISTS (SELECT 1 FROM task_seen AS tm WHERE tm.task_id = t.id AND tm.user_id = ? AND tm.marked = 1)';

    /**
     * Whether a task is new to the user (bound five times): marked new, or holding a note or change
     * by someone else that they haven't seen, each by the version it made (task_note.revision), so
     * their own note added since doesn't hide it. A change OpenEMR or an API client made has no
     * author, so it is new to everyone. A version with no history row of its own (a FHIR change to
     * what the history doesn't record, or rows from before revisions were kept) is judged by the
     * task's last writer, as before: its creator for version 1, then its updater.
     */
    private const UNREAD = '(' . self::MARKED
        . ' OR EXISTS (SELECT 1 FROM task_note AS un WHERE un.task_id = t.id AND un.revision > ' . self::SEEN . ' AND COALESCE(un.author_id, 0) <> ?)'
        . ' OR (t.version > ' . self::SEEN . ' AND COALESCE(CASE WHEN t.version = 1 THEN t.created_by ELSE t.updated_by END, 0) <> ?'
        . ' AND NOT EXISTS (SELECT 1 FROM task_note AS rn WHERE rn.task_id = t.id AND rn.revision = t.version)))';

    /** How many times UNREAD binds the user. */
    private const UNREAD_BINDS = 5;


    /** How far back a closed task the user asked for still counts as an update to them. */
    private const UPDATE_DAYS = 14;

    /** The updates on tasks the user asked for: closed by someone else lately, and unread. */
    public static function updatesFilter(): TaskFilter
    {
        return new TaskFilter(TaskScope::Requested, TaskStatusFilter::Closed, onlyNew: true, onlyUpdates: true);
    }

    /** The tasks the filter matches for this user, most pressing first, with how many matched in all. */
    public function tasks(TaskFilter $filter, TaskActor $actor, TaskAccess $access, \DateTimeImmutable $now, int $limit): TaskPage
    {
        [$where, $binds] = self::where($filter, $actor, $access, $now);
        $total = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM task AS t WHERE ' . $where, 'n', $binds);
        $records = QueryUtils::fetchRecords(
            self::SELECT . ' WHERE ' . $where . ' ' . $filter->sort->orderBy() . ' LIMIT ' . max(1, $limit),
            $binds
        );
        $rows = array_map(self::summary(...), $records);
        return new TaskPage($rows, is_numeric($total) ? (int)$total : 0, $this->unreadAmong($rows, $actor->userId));
    }

    /**
     * Which of these tasks are new to the user, by uuid.
     *
     * @param list<TaskSummary> $rows
     * @return list<string>
     */
    private function unreadAmong(array $rows, int $userId): array
    {
        if ($rows === []) {
            return [];
        }
        $uuids = array_map(static fn(TaskSummary $row): string => UuidRegistry::uuidToBytes($row->uuid), $rows);
        $records = QueryUtils::fetchRecords(
            'SELECT t.uuid FROM task AS t WHERE t.uuid IN (' . implode(', ', array_fill(0, count($uuids), '?')) . ') AND ' . self::UNREAD,
            array_merge($uuids, array_fill(0, self::UNREAD_BINDS, $userId))
        );
        $unread = [];
        foreach ($records as $record) {
            if (is_string($record['uuid'] ?? null)) {
                $unread[] = UuidRegistry::uuidToString($record['uuid']);
            }
        }
        return $unread;
    }

    /** Who covers this user, from the one coverage row they may have. */
    public function coverageOf(int $userId): ?TaskCoverage
    {
        $coverages = $this->coverages('c.user_id = ?', [$userId]);
        return $coverages[0] ?? null;
    }

    /** Whom this user covers on this day, by name. */
    public function coveringFor(int $userId, \DateTimeImmutable $day): array
    {
        $date = $day->format('Y-m-d');
        return $this->coverages('c.covered_by = ? AND ? BETWEEN c.starts_on AND c.ends_on', [$userId, $date]);
    }

    /**
     * Coverage rows with both users' names.
     *
     * @param list<int|string> $binds
     * @return list<TaskCoverage>
     */
    private function coverages(string $where, array $binds): array
    {
        $records = QueryUtils::fetchRecords(
            'SELECT c.user_id, c.covered_by, c.starts_on, c.ends_on, u.fname AS user_fname, u.lname AS user_lname,'
            . ' b.fname AS by_fname, b.lname AS by_lname FROM task_coverage AS c'
            . ' LEFT JOIN users AS u ON c.user_id = u.id LEFT JOIN users AS b ON c.covered_by = b.id'
            . ' WHERE ' . $where . ' ORDER BY u.lname, u.fname',
            $binds
        );
        $coverages = [];
        foreach ($records as $record) {
            $starts = is_string($record['starts_on'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $record['starts_on']) : false;
            $ends = is_string($record['ends_on'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $record['ends_on']) : false;
            if (!is_numeric($record['user_id'] ?? null) || !is_numeric($record['covered_by'] ?? null) || $starts === false || $ends === false) {
                continue;
            }
            try {
                $coverages[] = new TaskCoverage(
                    (int)$record['user_id'],
                    (int)$record['covered_by'],
                    $starts,
                    $ends,
                    self::name($record['user_fname'] ?? null, $record['user_lname'] ?? null) ?? ('#' . $record['user_id']),
                    self::name($record['by_fname'] ?? null, $record['by_lname'] ?? null) ?? ('#' . $record['covered_by']),
                );
            } catch (\DomainException) {
                // A row edited by hand into nonsense covers no one.
            }
        }
        return $coverages;
    }

    /** Replaces the user's coverage row. */
    public function setCoverage(TaskCoverage $coverage): void
    {
        QueryUtils::sqlStatementThrowException(
            'REPLACE INTO task_coverage (user_id, covered_by, starts_on, ends_on) VALUES (?, ?, ?, ?)',
            [$coverage->userId, $coverage->coveredBy, $coverage->startsOn->format('Y-m-d'), $coverage->endsOn->format('Y-m-d')]
        );
    }

    /** Removes the user's coverage row. */
    public function clearCoverage(int $userId): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM task_coverage WHERE user_id = ?', [$userId]);
    }

    /** The templates, by title. */
    public function templates(bool $all = false): array
    {
        // A queue as Lists has its id now, matched the way the database compares them, so the edit
        // form still selects it after a rename that changed only case or accents.
        $records = QueryUtils::fetchRecords(
            'SELECT t.id, t.title, t.description, t.priority, COALESCE(q.option_id, t.queue) AS queue, t.due_days, t.recurrence, t.active'
            . " FROM task_template AS t LEFT JOIN list_options AS q ON q.list_id = 'task_queue' AND q.activity = 1 AND q.option_id = t.queue"
            . ($all ? '' : ' WHERE t.active = 1') . ' ORDER BY t.title, t.id'
        );
        $templates = [];
        foreach ($records as $record) {
            $queue = is_string($record['queue'] ?? null) && $record['queue'] !== '' ? $record['queue'] : null;
            try {
                $templates[] = new TaskTemplate(
                    is_numeric($record['id'] ?? null) ? (int)$record['id'] : null,
                    is_string($record['title'] ?? null) ? $record['title'] : '',
                    is_string($record['description'] ?? null) ? $record['description'] : '',
                    TaskPriority::tryFrom(is_string($record['priority'] ?? null) ? $record['priority'] : '') ?? TaskPriority::Routine,
                    $queue,
                    is_numeric($record['due_days'] ?? null) ? (int)$record['due_days'] : null,
                    TaskRecurrence::tryFrom(is_string($record['recurrence'] ?? null) ? $record['recurrence'] : ''),
                    is_numeric($record['active'] ?? null) && (int)$record['active'] === 1,
                );
            } catch (\DomainException) {
                // A row edited by hand into one that can't make a task isn't offered.
            }
        }
        return $templates;
    }

    /** Inserts or updates a template, its queue checked against the active ones. */
    public function saveTemplate(TaskTemplate $template): void
    {
        $queue = $template->queue === null ? null : $this->activeQueueId($template->queue);
        if ($template->queue !== null && $queue === null) {
            throw new \DomainException('There is no task queue ' . $template->queue);
        }
        $values = [
            trim($template->title),
            trim($template->description),
            $template->priority->value,
            $queue,
            $template->dueDays,
            $template->recurrence?->value,
            $template->active ? 1 : 0,
        ];
        // An id that names no template is refused, not an UPDATE that matches nothing reported saved.
        if ($template->id !== null && !is_numeric(QueryUtils::fetchSingleValue('SELECT id FROM task_template WHERE id = ?', 'id', [$template->id]))) {
            throw new \DomainException('There is no task template ' . $template->id);
        }
        if ($template->id === null) {
            QueryUtils::sqlInsert(
                'INSERT INTO task_template (title, description, priority, queue, due_days, recurrence, active) VALUES (?, ?, ?, ?, ?, ?, ?)',
                $values
            );
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE task_template SET title = ?, description = ?, priority = ?, queue = ?, due_days = ?, recurrence = ?, active = ? WHERE id = ?',
            array_merge($values, [$template->id])
        );
    }

    /** Each queue's open, waiting, overdue and oldest work, and its work done lately and how fast. */
    public function queueFigures(TaskAccess $access, \DateTimeImmutable $now): array
    {
        $scope = [];
        if (!$access->patientTasks) {
            $scope[] = 't.patient_id IS NULL';
        }
        if (!$access->officeTasks) {
            $scope[] = 't.patient_id IS NOT NULL';
        }
        $scopeSql = $scope === [] ? '' : ' AND ' . implode(' AND ', $scope);
        $open = TaskStatus::openValues();
        $openList = implode(', ', array_fill(0, count($open), '?'));
        $nowValue = $now->format(self::DB_FORMAT);
        // A queue's id as Lists has it, so tasks stored with another case count with it.
        $queueOf = 'COALESCE(q.option_id, t.queue)';
        // When a task was made: Task.authoredOn, or for one an API client made without it, its first history entry.
        $madeAt = 'COALESCE(t.authored_on, (SELECT MIN(fn.created) FROM task_note AS fn WHERE fn.task_id = t.id))';
        $join = " LEFT JOIN list_options AS q ON q.list_id = 'task_queue' AND t.queue = q.option_id";
        $openRecords = QueryUtils::fetchRecords(
            "SELECT $queueOf AS queue, COUNT(*) AS open_count, COALESCE(SUM(t.owner_uuid IS NULL), 0) AS waiting,"
            . " COALESCE(SUM(t.due_date < ?), 0) AS overdue, MIN($madeAt) AS oldest FROM task AS t" . $join
            . " WHERE t.status IN ($openList)" . $scopeSql . " GROUP BY $queueOf",
            array_merge([$nowValue], $open)
        );
        // Done: the change to completed in its history, within the window; how long from made to then.
        // A task an API client recorded as already completed has that on its created entry instead.
        // One completed before the authoredOn its client gave counts as done, but has no duration
        // to average: AVG() skips the NULL.
        // Compared as times, not minutes: TIMESTAMPDIFF rounds a completion seconds before it to 0.
        $elapsed = "TIMESTAMPDIFF(MINUTE, $madeAt, n.created)";
        $doneRecords = QueryUtils::fetchRecords(
            "SELECT $queueOf AS queue, COUNT(*) AS done, AVG(CASE WHEN n.created >= $madeAt THEN $elapsed END) AS minutes"
            . " FROM task AS t INNER JOIN task_note AS n ON n.task_id = t.id AND n.kind IN ('status', 'created') AND n.new_value = 'completed'"
            // Still completed: one an API client later marked entered-in-error was not work done.
            . $join . " WHERE n.created >= ? AND t.status = 'completed'" . $scopeSql . " GROUP BY $queueOf",
            [$now->modify('-' . TaskSettings::REPORT_DAYS . ' days')->format(self::DB_FORMAT)]
        );
        $byQueue = [];
        $key = static fn(mixed $queue): string => is_string($queue) && $queue !== '' ? $queue : '';
        $int = static fn(mixed $value): int => is_numeric($value) ? (int)$value : 0;
        foreach ($openRecords as $record) {
            $oldest = is_string($record['oldest'] ?? null) ? \DateTimeImmutable::createFromFormat(self::DB_FORMAT, $record['oldest']) : false;
            $byQueue[$key($record['queue'] ?? null)] = [
                'open' => $int($record['open_count'] ?? null),
                'waiting' => $int($record['waiting'] ?? null),
                'overdue' => $int($record['overdue'] ?? null),
                'oldest' => $oldest === false ? null : $oldest,
                'done' => 0,
                'hours' => null,
            ];
        }
        foreach ($doneRecords as $record) {
            $queue = $key($record['queue'] ?? null);
            $byQueue[$queue] ??= ['open' => 0, 'waiting' => 0, 'overdue' => 0, 'oldest' => null, 'done' => 0, 'hours' => null];
            $byQueue[$queue]['done'] = $int($record['done'] ?? null);
            $byQueue[$queue]['hours'] = is_numeric($record['minutes'] ?? null) ? round((float)$record['minutes'] / 60, 1) : null;
        }
        $figures = [];
        $titles = $this->queueTitles();
        // Active queues in list order, then any others that still hold work, then no queue.
        $order = array_map(strval(...), array_keys($this->queues()));
        foreach (array_keys($byQueue) as $queue) {
            if ($queue !== '' && !in_array((string)$queue, $order, true)) {
                $order[] = (string)$queue;
            }
        }
        $order[] = '';
        foreach ($order as $queue) {
            $row = $byQueue[$queue] ?? null;
            if ($row === null) {
                continue;
            }
            $figures[] = new TaskQueueFigures(
                $queue === '' ? null : $queue,
                $queue === '' ? xl('No queue') : ($titles[$queue] ?? $queue),
                $row['open'],
                $row['waiting'],
                $row['overdue'],
                $row['oldest'],
                $row['done'],
                $row['hours'],
            );
        }
        return $figures;
    }

    /**
     * Records the version the user saw, never lowering what they saw before, and clears a mark as
     * new, unless one was set since $marks was read. False when the task is still marked new.
     * Without $marks the write clears the mark outright, so there is nothing to check after it, and
     * a failed check can't make a saved read look refused.
     */
    public function markSeen(string $uuid, int $userId, ?int $version = null, ?int $marks = null): bool
    {
        $this->writeSeen($uuid, $userId, false, $version, $marks);
        if ($marks === null || !UuidRegistry::isValidStringUUID($uuid)) {
            return true;
        }
        $marked = QueryUtils::fetchSingleValue(
            'SELECT ts.marked FROM task_seen AS ts INNER JOIN task AS t ON t.id = ts.task_id WHERE t.uuid = ? AND ts.user_id = ?',
            'marked',
            [UuidRegistry::uuidToBytes($uuid), $userId]
        );
        return !is_numeric($marked) || (int)$marked === 0;
    }

    /** How many times the user has marked the task as new: 0 when never, or for no such task. */
    public function seenMarks(string $uuid, int $userId): int
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return 0;
        }
        $marks = QueryUtils::fetchSingleValue(
            'SELECT ts.marks FROM task_seen AS ts INNER JOIN task AS t ON t.id = ts.task_id WHERE t.uuid = ? AND ts.user_id = ?',
            'marks',
            [UuidRegistry::uuidToBytes($uuid), $userId]
        );
        return is_numeric($marks) ? (int)$marks : 0;
    }

    /**
     * Marks the task unread for the user until they next see it; given a version, only while the
     * task is still at it. False when it has moved on, so the caller counts it as left alone.
     */
    public function markUnseen(string $uuid, int $userId, ?int $version = null): bool
    {
        if ($version === null) {
            $this->writeSeen($uuid, $userId, true);
            return true;
        }
        if (!UuidRegistry::isValidStringUUID($uuid) || $userId <= 0) {
            return false;
        }
        // The version is checked in the write itself, so a change landing between a check and the
        // write, and a read of that change, can't be replaced by the unread mark.
        $bytes = UuidRegistry::uuidToBytes($uuid);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO task_seen (task_id, user_id, version, marked, marks) SELECT t.id, ?, 0, 1, 1 FROM task AS t WHERE t.uuid = ? AND t.version = ?'
            . ' ON DUPLICATE KEY UPDATE task_seen.marked = 1, task_seen.marks = task_seen.marks + 1',
            [$userId, $bytes, $version]
        );
        if (QueryUtils::affectedRows() > 0) {
            return true;
        }
        // Nothing written: the task moved on (a mark always counts one more, so a match writes).
        $current = QueryUtils::fetchSingleValue('SELECT version FROM task WHERE uuid = ?', 'version', [$bytes]);
        return is_numeric($current) && (int)$current === $version;
    }

    /**
     * Writes the user's task_seen row: the version seen (the task's current one when none is given),
     * kept when a later one was seen before, which clears a mark as new; or a mark as new, which
     * keeps the version seen and counts one more mark. Given the marks read before the view
     * ($marks), seeing it doesn't clear a mark set after that read.
     */
    private function writeSeen(string $uuid, int $userId, bool $unread, ?int $version = null, ?int $marks = null): void
    {
        if (!UuidRegistry::isValidStringUUID($uuid) || $userId <= 0) {
            return;
        }
        $task = QueryUtils::querySingleRow('SELECT id, version FROM task WHERE uuid = ?', [UuidRegistry::uuidToBytes($uuid)]);
        if (!is_array($task) || !is_numeric($task['id'] ?? null) || !is_numeric($task['version'] ?? null)) {
            return;
        }
        if ($unread) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO task_seen (task_id, user_id, version, marked, marks) VALUES (?, ?, 0, 1, 1) ON DUPLICATE KEY UPDATE marked = 1, marks = marks + 1',
                [(int)$task['id'], $userId]
            );
            return;
        }
        // GREATEST keeps a later version seen before. The mark as new is cleared unless it was set
        // after the view read the marks (a later count). A note sent without a version (0) keeps
        // the version seen and only clears the mark.
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO task_seen (task_id, user_id, version) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE'
                . ' marked = IF(? IS NOT NULL AND marks <> ?, marked, 0), version = GREATEST(version, VALUES(version))',
            [(int)$task['id'], $userId, $version === null ? (int)$task['version'] : min($version, (int)$task['version']), $marks, $marks]
        );
    }

    /** One task with the names the list shows, or null. */
    public function task(string $uuid): ?TaskSummary
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return null;
        }
        $record = QueryUtils::querySingleRow(self::SELECT . ' WHERE t.uuid = ?', [UuidRegistry::uuidToBytes($uuid)]);
        return is_array($record) ? self::summary($record) : null;
    }

    /** A task's notes and changes, owners and queues by name, oldest first. */
    public function history(string $uuid): array
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return [];
        }
        $taskId = QueryUtils::fetchSingleValue('SELECT id FROM task WHERE uuid = ?', 'id', [UuidRegistry::uuidToBytes($uuid)]);
        if (!is_numeric($taskId)) {
            return [];
        }
        $notes = TaskService::notesOf([(int)$taskId])[(int)$taskId] ?? [];
        // Owners and queues are kept as references; the history shows them by name.
        $owners = [];
        foreach ($notes as $note) {
            if ($note['kind'] === 'owner') {
                foreach ([$note['old_value'], $note['new_value']] as $value) {
                    if ($value !== null) {
                        $owners[$value] = $value;
                    }
                }
            }
        }
        $ownerNames = self::ownerNames(array_values($owners));
        $queues = $this->queueTitles();
        // A queue renamed only in case or accents (Lab to lab, Café to Cafe) is the same queue to the
        // database's comparison, which the list's join uses; the history matches by the same
        // collation key. A deleted one shows its id.
        $stored = [];
        foreach ($notes as $note) {
            if ($note['kind'] === 'queue') {
                array_push($stored, ...array_filter([$note['old_value'], $note['new_value']], is_string(...)));
            }
        }
        $byKey = [];
        $keys = [];
        if ($stored !== []) {
            $keys = $this->queueKeys([...array_map(strval(...), array_keys($queues)), ...$stored]);
            foreach ($queues as $id => $title) {
                $byKey[$keys[(string)$id] ?? (string)$id] ??= $title;
            }
        }
        $show = static fn(string $kind, ?string $value): ?string => $value === null ? null : match ($kind) {
            'owner' => $ownerNames[$value] ?? $value,
            'queue' => $queues[$value] ?? $byKey[$keys[$value] ?? $value] ?? $value,
            default => $value,
        };
        $entries = [];
        foreach ($notes as $note) {
            $at = \DateTimeImmutable::createFromFormat(self::DB_FORMAT, $note['created']);
            $entries[] = new TaskNoteEntry(
                $at === false ? new \DateTimeImmutable('@0') : $at,
                $note['kind'],
                $show($note['kind'], $note['old_value']),
                $show($note['kind'], $note['new_value']),
                $note['text'],
                $note['author_name'],
                $note['author_id'] !== null,
            );
        }
        return $entries;
    }

    /** The inbox's open, overdue and new tasks in one query, and the updates on tasks the user asked for in another. */
    public function inboxCounts(TaskActor $actor, TaskAccess $access, \DateTimeImmutable $now): array
    {
        [$where, $binds] = self::where(new TaskFilter(), $actor, $access, $now);
        $record = QueryUtils::querySingleRow(
            'SELECT COUNT(*) AS open_count, COALESCE(SUM(t.due_date < ?), 0) AS overdue_count, COALESCE(SUM(' . self::UNREAD . '), 0) AS new_count'
            . ' FROM task AS t WHERE ' . $where,
            array_merge([$now->format(self::DB_FORMAT)], array_fill(0, self::UNREAD_BINDS, $actor->userId), $binds),
            false
        );
        // The same filter as the link to them, so the count and the list it opens agree.
        [$updatesWhere, $updatesBinds] = self::where(self::updatesFilter(), $actor, $access, $now);
        $updates = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM task AS t WHERE ' . $updatesWhere, 'n', $updatesBinds);
        $count = static fn(mixed $value): int => is_numeric($value) ? (int)$value : 0;
        return [
            'open' => is_array($record) ? $count($record['open_count'] ?? null) : 0,
            'overdue' => is_array($record) ? $count($record['overdue_count'] ?? null) : 0,
            'new' => is_array($record) ? $count($record['new_count'] ?? null) : 0,
            'updates' => $count($updates),
        ];
    }

    /** Each active queue's waiting and overdue tasks, keyed by its id as Lists has it. */
    public function queueCounts(TaskAccess $access, \DateTimeImmutable $now): array
    {
        $open = TaskStatus::openValues();
        $clauses = [
            't.owner_uuid IS NULL',
            't.status IN (' . implode(', ', array_fill(0, count($open), '?')) . ')',
            '(t.snoozed_until IS NULL OR t.snoozed_until <= ?)',
        ];
        $nowValue = $now->format(self::DB_FORMAT);
        $binds = array_merge([$nowValue], $open, [$nowValue]);
        if (!$access->patientTasks) {
            $clauses[] = 't.patient_id IS NULL';
        }
        if (!$access->officeTasks) {
            $clauses[] = 't.patient_id IS NOT NULL';
        }
        $records = QueryUtils::fetchRecords(
            'SELECT q.option_id AS queue, COUNT(*) AS waiting, COALESCE(SUM(t.due_date < ?), 0) AS overdue FROM task AS t'
            . " INNER JOIN list_options AS q ON q.list_id = 'task_queue' AND q.activity = 1 AND t.queue = q.option_id"
            . ' WHERE ' . implode(' AND ', $clauses) . ' GROUP BY q.option_id',
            $binds
        );
        $counts = [];
        foreach ($records as $record) {
            if (is_string($record['queue'] ?? null) && is_numeric($record['waiting'] ?? null) && is_numeric($record['overdue'] ?? null)) {
                $counts[$record['queue']] = ['waiting' => (int)$record['waiting'], 'overdue' => (int)$record['overdue']];
            }
        }
        return $counts;
    }

    /** The active Task Queues list options, by option_id. */
    public function activeQueueId(string $queue): ?string
    {
        if ($queue === '') {
            return null;
        }
        $record = QueryUtils::querySingleRow(
            'SELECT option_id FROM list_options WHERE list_id = ? AND activity = 1 AND option_id = ? ORDER BY seq LIMIT 1',
            [self::QUEUE_LIST, $queue]
        );
        $id = is_array($record) ? ($record['option_id'] ?? null) : null;
        return is_string($id) && $id !== '' && mb_strlen($id) <= TaskFilter::QUEUE_MAX ? $id : null;
    }

    public function queues(): array
    {
        $queues = [];
        $records = QueryUtils::fetchRecords(
            "SELECT option_id, title FROM list_options WHERE list_id = ? AND activity = 1 ORDER BY seq, title",
            [self::QUEUE_LIST]
        );
        foreach ($records as $record) {
            // task.queue holds 63 characters; a longer id couldn't be stored, so it isn't offered. Lists
            // can save an option with an empty id, which the form would send as no queue at all.
            if (
                is_string($record['option_id'] ?? null)
                && $record['option_id'] !== ''
                && mb_strlen($record['option_id']) <= TaskFilter::QUEUE_MAX
                && is_string($record['title'] ?? null)
            ) {
                $queues[$record['option_id']] = $record['title'];
            }
        }
        return $queues;
    }

    /**
     * The active queues a user has said they work, by their ids in Lists. Each membership is matched
     * to its queue by the database, as the inbox matches it, so after Lab is renamed lab (or Café
     * Cafe, where the collation ignores accents) the form still shows it ticked and saving keeps it.
     */
    public function queuesOf(int $userId): array
    {
        $records = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT lo.option_id
                FROM task_queue_member AS m
                INNER JOIN
                    list_options AS lo
                    ON lo.list_id = ? AND lo.activity = 1 AND m.queue = lo.option_id
                WHERE m.user_id = ?
                ORDER BY lo.seq, lo.title
                SQL,
            [self::QUEUE_LIST, $userId]
        );
        $offered = $this->queues();
        $queues = [];
        foreach ($records as $record) {
            $queue = $record['option_id'] ?? null;
            if (is_string($queue) && array_key_exists($queue, $offered) && !in_array($queue, $queues, true)) {
                $queues[] = $queue;
            }
        }
        return $queues;
    }

    /**
     * The retired queues a user still works: memberships no active queue matches (the database
     * comparing, as the inbox does), titled from Lists where the queue is only turned off.
     */
    public function retiredQueuesOf(int $userId): array
    {
        $records = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    m.queue,
                    MAX(lo.title) AS title
                FROM task_queue_member AS m
                LEFT JOIN
                    list_options AS active
                    ON active.list_id = ? AND active.activity = 1 AND m.queue = active.option_id
                LEFT JOIN list_options AS lo ON lo.list_id = ? AND m.queue = lo.option_id
                WHERE m.user_id = ? AND active.option_id IS NULL
                GROUP BY m.queue
                ORDER BY m.queue
                SQL,
            [self::QUEUE_LIST, self::QUEUE_LIST, $userId]
        );
        $queues = [];
        foreach ($records as $record) {
            $queue = $record['queue'] ?? null;
            if (is_string($queue) && $queue !== '') {
                $title = $record['title'] ?? null;
                $queues[$queue] = is_string($title) && $title !== '' ? $title : $queue;
            }
        }
        return $queues;
    }

    /**
     * Replaces the active queues a user works, in one transaction. Each is matched to its queue by
     * the database, so a form opened before Lab was renamed lab still keeps it. A membership of a
     * retired queue isn't on the form and is kept: its waiting tasks stay in the user's inbox.
     */
    public function setQueuesOf(int $userId, array $queues): void
    {
        $queues = array_values(array_unique(array_filter(array_map($this->activeQueueId(...), $queues), is_string(...))));
        QueryUtils::inTransaction(static function () use ($userId, $queues): void {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                    DELETE m FROM task_queue_member AS m
                    INNER JOIN
                        list_options AS lo
                        ON lo.list_id = ? AND lo.activity = 1 AND m.queue = lo.option_id
                    WHERE m.user_id = ?
                    SQL,
                [self::QUEUE_LIST, $userId]
            );
            foreach ($queues as $queue) {
                QueryUtils::sqlStatementThrowException('INSERT IGNORE INTO task_queue_member (queue, user_id) VALUES (?, ?)', [$queue, $userId]);
            }
        });
    }

    /** Every active queue, in list order, with its members and escalation. */
    public function queueSetups(): array
    {
        // Each stored id is matched to its queue by the database, as the sweep's joins match it, so a
        // queue renamed from Lab to lab keeps its members and wait here too. Read together, in one
        // transaction's snapshot, so another administrator's save can't show its new wait beside the
        // old members. The snapshot needs REPEATABLE READ, asked for as TaskService::search() does,
        // since a site can set the server's default to READ COMMITTED.
        QueryUtils::sqlStatementThrowException('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', [], true);
        // The queues themselves are read in the same snapshot: a rename between would show a queue
        // with none of its members or wait, which saving the form unchanged would then store.
        [$memberRows, $settingRows, $queues] = QueryUtils::inTransaction(fn(): array => [
            QueryUtils::fetchRecords(
                <<<'SQL'
                    SELECT
                        lo.option_id AS queue,
                        m.user_id
                    FROM task_queue_member AS m
                    INNER JOIN
                        list_options AS lo
                        ON lo.list_id = ? AND lo.activity = 1 AND m.queue = lo.option_id
                    ORDER BY lo.option_id, m.user_id
                    SQL,
                [self::QUEUE_LIST]
            ),
            QueryUtils::fetchRecords(
                <<<'SQL'
                    SELECT
                        lo.option_id AS queue,
                        s.escalate_after_hours,
                        COALESCE(eq.option_id, s.escalate_to) AS escalate_to
                    FROM task_queue_setting AS s
                    INNER JOIN
                        list_options AS lo
                        ON lo.list_id = ? AND lo.activity = 1 AND s.queue = lo.option_id
                    -- The destination as the list spells it now, so the form selects it after a rename;
                    -- a retired one keeps its stored id, which the form shows as no longer in use.
                    LEFT JOIN
                        list_options AS eq
                        ON eq.list_id = ? AND eq.activity = 1 AND s.escalate_to = eq.option_id
                    SQL,
                [self::QUEUE_LIST, self::QUEUE_LIST]
            ),
            $this->queues(),
        ]);
        $members = [];
        foreach ($memberRows as $record) {
            if (is_string($record['queue'] ?? null) && is_numeric($record['user_id'] ?? null)) {
                $members[$record['queue']][] = (int)$record['user_id'];
            }
        }
        $settings = [];
        foreach ($settingRows as $record) {
            if (is_string($record['queue'] ?? null)) {
                $settings[$record['queue']] = $record;
            }
        }
        $setups = [];
        foreach ($queues as $queue => $title) {
            // PHP keeps an id such as '123' as an integer key.
            $queue = (string)$queue;
            $hours = $settings[$queue]['escalate_after_hours'] ?? null;
            $to = $settings[$queue]['escalate_to'] ?? null;
            $to = is_string($to) && $to !== '' ? $to : null;
            try {
                $setups[] = new TaskQueueSetup(
                    $queue,
                    $title,
                    $members[$queue] ?? [],
                    is_numeric($hours) ? (int)$hours : null,
                    $to,
                );
            } catch (\DomainException) {
                // A setting edited by hand into one the page can't save shows as no escalation.
                $setups[] = new TaskQueueSetup($queue, $title, $members[$queue] ?? []);
            }
        }
        return $setups;
    }

    /**
     * Whether a task escalated from $from would, queue by queue, come back to $to: following each
     * queue that escalates (has a wait and a queue to move to), as the sweep would.
     */
    private function escalatesTo(string $from, string $to): bool
    {
        // Each stored id is matched to its queue by the database, as the sweep's joins match it, so a
        // queue renamed from Café to Cafe (where the collation ignores accents) is still the same
        // queue here. Retired queues' settings count too: the sweep skips them, but turning a queue
        // back on in Lists would bring a loop through it back with it. So do a deleted queue's, by
        // their stored ids: adding the queue back to Lists would do the same.
        $records = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    COALESCE(lo.option_id, s.queue) AS queue,
                    COALESCE(eq.option_id, s.escalate_to) AS escalate_to
                FROM task_queue_setting AS s
                LEFT JOIN list_options AS lo ON lo.list_id = ? AND s.queue = lo.option_id
                LEFT JOIN list_options AS eq ON eq.list_id = ? AND s.escalate_to = eq.option_id
                WHERE s.escalate_after_hours IS NOT NULL
                SQL,
            [self::QUEUE_LIST, self::QUEUE_LIST]
        );
        // A deleted queue's stored id has no Lists row for the database to match it through, so ids
        // are compared by the column's collation key: Café saved before a rename to Cafe and a
        // delete is still the queue Cafe would be if added back, wherever the database says so.
        $ids = [$from, $to];
        foreach ($records as $record) {
            if (is_string($record['queue'] ?? null) && is_string($record['escalate_to'] ?? null)) {
                array_push($ids, $record['queue'], $record['escalate_to']);
            }
        }
        $keys = $this->queueKeys($ids);
        $key = static fn(string $queue): string => $keys[$queue] ?? $queue;
        $next = [];
        foreach ($records as $record) {
            if (is_string($record['queue'] ?? null) && is_string($record['escalate_to'] ?? null)) {
                $next[$key($record['queue'])] = $key($record['escalate_to']);
            }
        }
        $to = $key($to);
        $seen = [];
        for ($queue = $key($from); $queue !== null && !isset($seen[$queue]); $queue = $next[$queue] ?? null) {
            if ($queue === $to) {
                return true;
            }
            $seen[$queue] = true;
        }
        return false;
    }

    /** Replaces a queue's members and escalation in one transaction, keeping only active users. */
    public function saveQueueSetup(TaskQueueSetup $setup): void
    {
        $queues = $this->queues();
        if (!array_key_exists($setup->queue, $queues)) {
            throw new \DomainException('There is no task queue ' . $setup->queue);
        }
        if ($setup->escalateTo !== null && !array_key_exists($setup->escalateTo, $queues)) {
            throw new \DomainException('There is no task queue ' . $setup->escalateTo);
        }
        $members = array_values(array_intersect(array_unique($setup->members), array_keys($this->owners())));
        // One administrator's save at a time: two saving A to B and B to A at once would each pass
        // the loop check against the other's old setting.
        if (!in_array(QueryUtils::fetchSingleValue("SELECT GET_LOCK('openemr.task_queue_setting', 5) AS got", 'got'), [1, '1'], true)) {
            throw new \DomainException('Another administrator is saving the queues; try again');
        }
        try {
            if ($setup->escalateAfterHours !== null && $setup->escalateTo !== null && $this->escalatesTo($setup->escalateTo, $setup->queue)) {
                throw new \DomainException('A queue does not escalate to a queue that escalates back to it');
            }
            $this->writeQueueSetup($setup, $members);
        } finally {
            self::releaseQueueLock();
        }
    }

    /**
     * Lets go of the queue settings lock. A failure here doesn't replace how the save went (saved,
     * refused, or its own error): MySQL holds a named lock for its connection, so it goes when the
     * request's connection closes.
     */
    private static function releaseQueueLock(): void
    {
        try {
            QueryUtils::fetchSingleValue("SELECT RELEASE_LOCK('openemr.task_queue_setting') AS released", 'released');
        } catch (SqlQueryException) {
            // The connection is failing; the lock ends with it.
        }
    }

    /**
     * Replaces a queue's members and escalation, in one transaction.
     *
     * @param list<int> $members
     */
    private function writeQueueSetup(TaskQueueSetup $setup, array $members): void
    {
        QueryUtils::inTransaction(static function () use ($setup, $members): void {
            QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_member WHERE queue = ?', [$setup->queue]);
            foreach ($members as $userId) {
                QueryUtils::sqlStatementThrowException('INSERT INTO task_queue_member (queue, user_id) VALUES (?, ?)', [$setup->queue, $userId]);
            }
            QueryUtils::sqlStatementThrowException(
                'REPLACE INTO task_queue_setting (queue, escalate_after_hours, escalate_to) VALUES (?, ?, ?)',
                [$setup->queue, $setup->escalateAfterHours, $setup->escalateTo]
            );
        });
    }

    /** Overdue tasks to escalate, most overdue first. */
    public function dueForEscalation(\DateTimeImmutable $now, int $limit): array
    {
        $escalations = [];
        $records = QueryUtils::fetchRecords(self::DUE_FOR_ESCALATION . ' LIMIT ' . max(1, $limit), [$now->format(self::DB_FORMAT), $now->format(self::DB_FORMAT)]);
        foreach ($records as $record) {
            $uuid = $record['uuid'] ?? null;
            $queue = $record['queue'] ?? null;
            $status = TaskStatus::tryFrom(is_string($record['status'] ?? null) ? $record['status'] : '');
            if (!is_string($uuid) || $uuid === '' || !is_string($queue) || $status === null || !is_numeric($record['version'] ?? null)) {
                continue;
            }
            $priority = is_string($record['priority'] ?? null) ? TaskPriority::tryFrom($record['priority']) : null;
            $escalateTo = $record['escalate_to'] ?? null;
            $escalations[] = new TaskEscalation(
                UuidRegistry::uuidToString($uuid),
                (int)$record['version'],
                is_numeric($record['patient_id'] ?? null) && (int)$record['patient_id'] > 0 ? (int)$record['patient_id'] : null,
                $status,
                $priority ?? TaskPriority::Routine,
                $queue,
                is_string($escalateTo) && $escalateTo !== '' ? $escalateTo : null,
            );
        }
        return $escalations;
    }

    /** Closed tasks whose next copy hasn't been made. */
    public function closedRepeating(int $limit): array
    {
        // Done or cancelled only: a draft, a refusal or a failure doesn't make the next copy.
        $records = QueryUtils::fetchRecords(
            "SELECT uuid FROM task WHERE recurrence IS NOT NULL AND status IN ('completed', 'cancelled') ORDER BY id LIMIT " . max(1, $limit)
        );
        $uuids = [];
        foreach ($records as $record) {
            if (is_string($record['uuid'] ?? null) && $record['uuid'] !== '') {
                $uuids[] = UuidRegistry::uuidToString($record['uuid']);
            }
        }
        return $uuids;
    }

    /** The active users who can sign in, by last name, as the people a task can be given to. */
    public function owners(): array
    {
        $owners = [];
        $records = QueryUtils::fetchRecords(<<<'SQL'
            SELECT
                id,
                fname,
                lname
            FROM users
            WHERE active = 1 AND username IS NOT NULL AND username <> ''
            ORDER BY lname, fname
            SQL);
        foreach ($records as $record) {
            if (is_numeric($record['id'] ?? null)) {
                $owners[(int)$record['id']] = self::name($record['fname'] ?? null, $record['lname'] ?? null) ?? ('#' . $record['id']);
            }
        }
        return $owners;
    }

    /** A patient's name as the list shows it, or null when there is no such patient. */
    public function patientName(int $patientId): ?string
    {
        $record = QueryUtils::querySingleRow('SELECT fname, lname FROM patient_data WHERE pid = ?', [$patientId]);
        return is_array($record) ? (self::name($record['fname'] ?? null, $record['lname'] ?? null, true) ?? ('#' . $patientId)) : null;
    }

    /** Whether a ServiceRequest uuid is a referral's: referrals are transactions rows, lab orders procedure_order rows. */
    public function isReferral(string $serviceRequestUuid): bool
    {
        if (!UuidRegistry::isValidStringUUID($serviceRequestUuid)) {
            return false;
        }
        return QueryUtils::fetchSingleValue('SELECT 1 AS found FROM transactions WHERE uuid = ?', 'found', [UuidRegistry::uuidToBytes($serviceRequestUuid)]) !== null;
    }

    /**
     * The task's latest status change, when and by whom, read from its history: its close, for a
     * closed task. Null when it has none, or for a uuid that isn't valid.
     */
    public function closing(string $uuid): ?TaskClosing
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return null;
        }
        $record = QueryUtils::querySingleRow(
            <<<'SQL'
                SELECT
                    n.created,
                    n.author_id
                FROM task_note AS n
                INNER JOIN task AS t ON n.task_id = t.id
                WHERE t.uuid = ? AND n.kind = 'status'
                ORDER BY n.id DESC
                LIMIT 1
                SQL,
            [UuidRegistry::uuidToBytes($uuid)]
        );
        if (!is_array($record) || !is_string($record['created'] ?? null) || $record['created'] === '') {
            return null;
        }
        $author = $record['author_id'] ?? null;
        return new TaskClosing(new \DateTimeImmutable($record['created']), is_numeric($author) ? (int)$author : null);
    }

    /**
     * What the sweep's escalation changed on a task, as it was before, read from its history: each
     * run of escalation changes to a field since the last change a person or the API made to it
     * gives the value before the run. An owner is given as a user here who signs in, or null.
     */
    public function beforeEscalation(string $uuid): array
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return [];
        }
        $records = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    n.kind,
                    n.old_value,
                    n.text,
                    n.author_id
                FROM task_note AS n
                INNER JOIN task AS t ON n.task_id = t.id
                WHERE t.uuid = ? AND n.kind IN ('priority', 'queue', 'owner')
                ORDER BY n.id
                SQL,
            [UuidRegistry::uuidToBytes($uuid)]
        );
        $before = [];
        foreach ($records as $record) {
            $kind = $record['kind'] ?? null;
            if (!is_string($kind)) {
                continue;
            }
            // The sweep writes as no one; a person who gave the same words as their reason still set it.
            $bySweep = ($record['text'] ?? null) === TaskAutoReason::Escalated->value && ($record['author_id'] ?? null) === null;
            if (!$bySweep) {
                // Someone set it since: what they set is the series' value.
                unset($before[$kind]);
            } elseif (!array_key_exists($kind, $before)) {
                $old = $record['old_value'] ?? null;
                $before[$kind] = is_string($old) && $old !== '' ? $old : null;
            }
        }
        $values = [];
        if (array_key_exists('priority', $before)) {
            $values['priority'] = $before['priority'];
        }
        if (array_key_exists('queue', $before)) {
            $values['queue'] = $before['queue'];
        }
        if (array_key_exists('owner', $before)) {
            $values['ownerUserId'] = $this->staffUserId($before['owner']);
        }
        return $values;
    }

    /** The user here, one who signs in, that an owner reference such as Practitioner/{uuid} names; null for anyone else. */
    private function staffUserId(?string $reference): ?int
    {
        if ($reference === null || !str_starts_with($reference, 'Practitioner/')) {
            return null;
        }
        $uuid = substr($reference, strlen('Practitioner/'));
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return null;
        }
        $id = QueryUtils::fetchSingleValue(
            "SELECT id FROM users WHERE uuid = ? AND username IS NOT NULL AND username <> ''",
            'id',
            [UuidRegistry::uuidToBytes($uuid)]
        );
        return is_numeric($id) ? (int)$id : null;
    }

    /** The task opened for a source key, by uuid; task.source is unique and case-sensitive. */
    public function taskForSource(string $source): ?string
    {
        $uuid = QueryUtils::fetchSingleValue('SELECT uuid FROM task WHERE source = ?', 'uuid', [$source]);
        return is_string($uuid) && $uuid !== '' ? UuidRegistry::uuidToString($uuid) : null;
    }

    /** An active user as a task actor, giving them a users.uuid first if they have none. */
    public function actor(int $userId): ?TaskActor
    {
        if ($userId <= 0) {
            return null;
        }
        // An address book entry is an active users row too, but one no one signs in as.
        $uuid = QueryUtils::querySingleRow("SELECT uuid FROM users WHERE id = ? AND active = 1 AND username IS NOT NULL AND username <> ''", [$userId]);
        if (!is_array($uuid)) {
            return null;
        }
        if (!is_string($uuid['uuid'] ?? null) || $uuid['uuid'] === '') {
            UuidRegistry::createMissingUuidForRow('users', 'id', $userId);
            $uuid = QueryUtils::querySingleRow('SELECT uuid FROM users WHERE id = ?', [$userId]);
        }
        $bytes = is_array($uuid) ? ($uuid['uuid'] ?? null) : null;
        return is_string($bytes) && $bytes !== '' ? new TaskActor($userId, UuidRegistry::uuidToString($bytes)) : null;
    }

    /**
     * The WHERE clause and its binds for a filter, as this user sees it.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private static function where(TaskFilter $filter, TaskActor $actor, TaskAccess $access, \DateTimeImmutable $now): array
    {
        $clauses = [];
        $binds = [];
        if (!$access->patientTasks) {
            $clauses[] = 't.patient_id IS NULL';
        }
        if (!$access->officeTasks) {
            $clauses[] = 't.patient_id IS NOT NULL';
        }
        $me = UuidRegistry::uuidToBytes($actor->uuid);
        $nowValue = $now->format(self::DB_FORMAT);
        // A snoozed task stays out of the inbox and Mine until its time comes, and shows under Snoozed.
        $awake = '(t.snoozed_until IS NULL OR t.snoozed_until <= ?)';
        // The inbox holds the user's own tasks and their queues' untaken ones, and the same of anyone
        // they cover today.
        $covered = '(SELECT c.user_id FROM task_coverage AS c WHERE c.covered_by = ? AND ? BETWEEN c.starts_on AND c.ends_on)';
        $inbox = "((t.owner_type = 'Practitioner' AND (t.owner_uuid = ? OR t.owner_uuid IN (SELECT cu.uuid FROM users AS cu WHERE cu.id IN $covered)))"
            . " OR (t.owner_uuid IS NULL AND t.queue IN (SELECT m.queue FROM task_queue_member AS m WHERE m.user_id = ? OR m.user_id IN $covered)))";
        $today = $now->format('Y-m-d');
        $inboxBinds = [$me, $actor->userId, $today, $actor->userId, $actor->userId, $today];
        switch ($filter->scope) {
            case TaskScope::Inbox:
                $clauses[] = $inbox;
                $clauses[] = $awake;
                array_push($binds, ...$inboxBinds);
                $binds[] = $nowValue;
                break;
            case TaskScope::Snoozed:
                $clauses[] = $inbox;
                $clauses[] = 't.snoozed_until > ?';
                array_push($binds, ...$inboxBinds);
                $binds[] = $nowValue;
                break;
            case TaskScope::Mine:
                $clauses[] = "t.owner_type = 'Practitioner' AND t.owner_uuid = ?";
                $clauses[] = $awake;
                array_push($binds, $me, $nowValue);
                break;
            case TaskScope::Requested:
                // Who asked is the task's requester; its creator counts only for a task with none (one an
                // API client made). A repeat's copy keeps the series' requester, whoever made the copy.
                $clauses[] = "((t.requester_type = 'Practitioner' AND t.requester_uuid = ?) OR (t.requester_uuid IS NULL AND t.created_by = ?))";
                $binds[] = $me;
                $binds[] = $actor->userId;
                break;
            case TaskScope::All:
                break;
        }
        $open = TaskStatus::openValues();
        $openList = implode(', ', array_fill(0, count($open), '?'));
        switch ($filter->status) {
            case TaskStatusFilter::Open:
                $clauses[] = "t.status IN ($openList)";
                $binds = array_merge($binds, $open);
                break;
            case TaskStatusFilter::Closed:
                // Finished work only: a draft or a task entered in error isn't closed work.
                $finished = TaskStatus::finishedValues();
                $clauses[] = 't.status IN (' . implode(', ', array_fill(0, count($finished), '?')) . ')';
                $binds = array_merge($binds, $finished);
                break;
            case TaskStatusFilter::All:
                break;
        }
        switch ($filter->due) {
            case TaskDueFilter::Overdue:
                $clauses[] = "t.due_date < ? AND t.status IN ($openList)";
                $binds = array_merge($binds, [$now->format(self::DB_FORMAT)], $open);
                break;
            case TaskDueFilter::Today:
                // Due today, whatever its status (so Closed and By today shows today's done work);
                // or past due and still open.
                $clauses[] = "(t.due_date BETWEEN ? AND ? OR (t.due_date < ? AND t.status IN ($openList)))";
                $startOfToday = $now->setTime(0, 0)->format(self::DB_FORMAT);
                $binds = array_merge($binds, [$startOfToday, $now->setTime(23, 59, 59)->format(self::DB_FORMAT), $startOfToday], $open);
                break;
            case TaskDueFilter::Any:
                break;
        }
        if ($filter->queue !== null) {
            $clauses[] = 't.queue = ?';
            $binds[] = $filter->queue;
        }
        if ($filter->patientId !== null) {
            $clauses[] = 't.patient_id = ?';
            $binds[] = $filter->patientId;
        }
        if ($filter->search !== null) {
            // Each word must be in what it asks for or in its patient's name or ID; LIKE's wildcards are taken literally.
            // Split at any Unicode space, a pasted non-breaking one too; text that isn't valid UTF-8
            // makes the /u split fail, and is split at ASCII spaces instead.
            foreach (preg_split('/\s+/u', $filter->search) ?: preg_split('/\s+/', $filter->search) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                $like = '%' . addcslashes($word, '\\%_') . '%';
                $clauses[] = '(t.description LIKE ? OR t.patient_id IN'
                    . ' (SELECT sp.pid FROM patient_data AS sp WHERE sp.fname LIKE ? OR sp.lname LIKE ? OR sp.pubpid LIKE ?))';
                array_push($binds, $like, $like, $like, $like);
            }
        }
        if ($filter->onlyNew) {
            $clauses[] = self::UNREAD;
            array_push($binds, ...array_fill(0, self::UNREAD_BINDS, $actor->userId));
        }
        if ($filter->onlyUpdates) {
            // Timed by its closing, not its last change: a note added to a task closed weeks ago
            // isn't a new update. Closed by someone other than the user, OpenEMR included, and the
            // closing itself not yet seen (its revision past what they saw, or marked new), so a
            // note added after they saw it doesn't bring it back, and their own note doesn't hide it.
            // A closing from before revisions were kept is judged as the task is, by UNREAD.
            $finished = TaskStatus::finishedValues();
            $clauses[] = "EXISTS (SELECT 1 FROM task_note AS tc WHERE tc.task_id = t.id AND tc.kind = 'status'"
                . ' AND tc.new_value IN (' . implode(', ', array_fill(0, count($finished), '?')) . ')'
                . ' AND tc.created >= ? AND COALESCE(tc.author_id, 0) <> ?'
                . ' AND (tc.revision > ' . self::SEEN . ' OR ' . self::MARKED . ' OR (tc.revision IS NULL AND ' . self::UNREAD . ')))';
            array_push($binds, ...$finished);
            $binds[] = $now->modify('-' . self::UPDATE_DAYS . ' days')->format(self::DB_FORMAT);
            $binds[] = $actor->userId;
            $binds[] = $actor->userId;
            $binds[] = $actor->userId;
            array_push($binds, ...array_fill(0, self::UNREAD_BINDS, $actor->userId));
        }
        return [$clauses === [] ? '1 = 1' : implode(' AND ', $clauses), $binds];
    }

    /**
     * A row of SELECT as a task summary.
     *
     * @param array<mixed> $record
     */
    private static function summary(array $record): TaskSummary
    {
        $text = static fn(string $column): ?string => is_string($record[$column] ?? null) && $record[$column] !== '' ? $record[$column] : null;
        $int = static fn(string $column): ?int => is_numeric($record[$column] ?? null) ? (int)$record[$column] : null;
        $date = static function (string $column) use ($text): ?\DateTimeImmutable {
            $value = $text($column);
            $parsed = $value === null ? false : \DateTimeImmutable::createFromFormat(self::DB_FORMAT, $value);
            return $parsed === false ? null : $parsed;
        };
        $uuid = $text('uuid');
        $focusUuid = $text('focus_uuid');
        $ownerType = $text('owner_type');
        // A Practitioner owner is one of the practice's users only when they sign in; an address book
        // entry (an outside specialist with an NPI, say) is someone else's to work.
        $ownerUserId = $ownerType === 'Practitioner' && $text('owner_username') !== null ? $int('owner_user_id') : null;
        $ownerName = match ($ownerType) {
            'Practitioner' => self::name($record['owner_fname'] ?? null, $record['owner_lname'] ?? null),
            'Organization' => $text('owner_organization'),
            default => null,
        };
        $patientId = $int('patient_id');
        return new TaskSummary(
            $uuid === null ? '' : UuidRegistry::uuidToString($uuid),
            $text('description'),
            $text('code'),
            TaskStatus::tryFrom($text('status') ?? '') ?? TaskStatus::Requested,
            TaskPriority::tryFrom($text('priority') ?? '') ?? TaskPriority::Routine,
            $date('due_date'),
            $patientId !== null && $patientId > 0 ? $patientId : null,
            self::name($record['patient_fname'] ?? null, $record['patient_lname'] ?? null, true),
            $text('patient_pubpid'),
            $ownerType,
            $ownerUserId,
            $ownerName,
            // The queue's id as Lists has it now, which the join matched without case: after Lab is
            // renamed lab the reassignment form still selects it. A queue since deleted keeps its stored id.
            $text('queue_option_id') ?? $text('queue'),
            $text('queue_title'),
            $text('focus_type'),
            $focusUuid === null ? null : UuidRegistry::uuidToString($focusUuid),
            self::name($record['creator_fname'] ?? null, $record['creator_lname'] ?? null),
            $date('authored_on'),
            $text('status_reason'),
            $int('version') ?? 1,
            TaskRecurrence::tryFrom($text('recurrence') ?? ''),
            $text('source'),
            $int('focus_order_id'),
            focusIsReferral: $int('referral_id') !== null,
            isSubtask: $text('part_of_uuid') !== null,
            snoozedUntil: $date('snoozed_until'),
            // Like an owner, a requester is one of the practice's users only when they sign in and are
            // active; one who left keeps their name on the task, but nothing can go back to them.
            requesterUserId: $text('requester_username') !== null && $int('requester_active') === 1 ? $int('requester_user_id') : null,
            requesterName: self::name($record['requester_fname'] ?? null, $record['requester_lname'] ?? null),
            updatedBy: $int('updated_by'),
            // No row is a queue since deleted: retired too.
            queueActive: $int('queue_activity') === 1,
            recurrenceDay: $int('recurrence_day'),
        );
    }

    /** A person's name as the list shows it, "First Last", or "Last, First" for a patient; null when there is none. */
    private static function name(mixed $first, mixed $last, bool $lastFirst = false): ?string
    {
        $first = is_string($first) ? trim($first) : '';
        $last = is_string($last) ? trim($last) : '';
        if ($first === '' && $last === '') {
            return null;
        }
        if ($first === '' || $last === '') {
            return $first . $last;
        }
        return $lastFirst ? "$last, $first" : "$first $last";
    }

    /**
     * Names for owners kept as {type}/{uuid} in the history.
     *
     * @param list<string> $references
     * @return array<string, string>
     */
    private static function ownerNames(array $references): array
    {
        $names = [];
        foreach ($references as $reference) {
            [$type, $uuid] = array_pad(explode('/', $reference, 2), 2, '');
            if (!UuidRegistry::isValidStringUUID($uuid)) {
                continue;
            }
            if ($type === 'Practitioner' || $type === 'Organization') {
                $user = QueryUtils::querySingleRow('SELECT fname, lname, organization FROM users WHERE uuid = ?', [UuidRegistry::uuidToBytes($uuid)]);
                if (is_array($user)) {
                    $name = $type === 'Organization' && is_string($user['organization'] ?? null) && $user['organization'] !== ''
                        ? $user['organization']
                        : self::name($user['fname'] ?? null, $user['lname'] ?? null);
                    if ($name !== null) {
                        $names[$reference] = $name;
                    }
                }
            } elseif ($type === 'Patient') {
                $names[$reference] = xl('the patient');
            }
        }
        return $names;
    }

    /**
     * Each queue id's comparison key under task_queue_setting.queue's collation, from the database:
     * two ids get the same key exactly when the database's = calls them equal under that collation
     * (Lab and lab, Café and Cafe, Lab and "Lab " where it pads), as every join that compares them
     * does. Without the column's collation, the id itself.
     *
     * @param list<string> $ids
     * @return array<string, string> id => key
     */
    private function queueKeys(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $column = QueryUtils::querySingleRow(
            <<<'SQL'
                SELECT
                    character_set_name AS charset,
                    collation_name AS collation
                FROM information_schema.columns
                WHERE
                    table_schema = DATABASE()
                    AND table_name = 'task_queue_setting'
                    AND column_name = 'queue'
                SQL
        );
        $charset = is_array($column) && is_string($column['charset'] ?? null) ? $column['charset'] : '';
        $collation = is_array($column) && is_string($column['collation'] ?? null) ? $column['collation'] : '';
        // Names, not values, so they can't be bound; the schema gives them, and only word characters pass.
        if (preg_match('/^\w+$/', $charset) !== 1 || preg_match('/^\w+$/', $collation) !== 1) {
            return array_combine($ids, $ids);
        }
        // Each id paired with every id the database's = matches under the collation; its key is the
        // first of those. The positions are PHP's own integers; the ids are bound.
        $rows = implode(' UNION ALL ', array_map(
            static fn(int $i): string => "SELECT $i AS i, CONVERT(? USING $charset) COLLATE $collation AS v",
            array_keys($ids)
        ));
        $records = QueryUtils::fetchRecords(
            "SELECT x.i, MIN(y.i) AS k FROM ($rows) AS x INNER JOIN ($rows) AS y ON x.v = y.v GROUP BY x.i",
            [...$ids, ...$ids]
        );
        $keys = array_combine($ids, $ids);
        foreach ($records as $record) {
            $i = $record['i'] ?? null;
            $k = $record['k'] ?? null;
            if (is_numeric($i) && is_numeric($k) && isset($ids[(int)$i], $ids[(int)$k])) {
                $keys[$ids[(int)$i]] = $ids[(int)$k];
            }
        }
        return $keys;
    }

    /**
     * Every queue's title, active or not, so the history still names a queue that has been retired.
     *
     * @return array<string, string>
     */
    private function queueTitles(): array
    {
        $titles = [];
        foreach (QueryUtils::fetchRecords('SELECT option_id, title FROM list_options WHERE list_id = ?', [self::QUEUE_LIST]) as $record) {
            if (is_string($record['option_id'] ?? null) && is_string($record['title'] ?? null)) {
                $titles[$record['option_id']] = $record['title'];
            }
        }
        return $titles;
    }
}
