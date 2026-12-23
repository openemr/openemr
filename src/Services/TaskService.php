<?php

/**
 * Task records: the storage behind the FHIR Task resource (#14521; D9 and C7
 * of the questionnaire-driven workflows epic, #13266). A task tracks work on
 * something else, its focus: a referral being worked, or a questionnaire
 * assigned to a patient. Its inputs, in task_input, are what the work needs
 * (the questionnaire to fill in, whom to contact); its outputs, in task_output,
 * what it produced (the filled-in questionnaire, a result, a service delivered).
 * Its notes, and the history of its changes, are in task_note; its due date
 * and the work queue it waits in serve the clinical task list (#15721).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryPagination;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchConfigClauseBuilder;
use OpenEMR\Services\Search\SearchFieldException;
use OpenEMR\Services\Search\SearchQueryConfig;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Task\TaskChanges;
use OpenEMR\Task\TaskRecurrence;
use OpenEMR\Task\TaskStore;
use OpenEMR\Validators\ProcessingResult;

class TaskService extends BaseService implements TaskStore
{
    public const TABLE_NAME = 'task';

    /** Task.input and Task.output rows: the same columns in two tables. */
    private const PARAMETER_TABLES = ['inputs' => 'task_input', 'outputs' => 'task_output'];

    private const PARAMETER_COLUMNS = [
        'type_system', 'type_code', 'type_display', 'type_text', 'value_element', 'value_type', 'value_uuid', 'value_system', 'value_code', 'value_display',
        'value_text',
    ];

    /** Each task with its patient's uuid, so a search can name the patient by uuid. */
    private const SELECT = "SELECT task.id, task.uuid, task.status, task.status_reason, task.business_status,
            task.intent, task.priority, task.code, task.code_system, task.description, task.patient_id, patients.uuid AS puuid,
            task.focus_type, task.focus_uuid, task.owner_type, task.owner_uuid,
            task.requester_type, task.requester_uuid, task.part_of_uuid,
            task.authored_on, task.last_modified, task.created_by, task.updated_by, task.version, task.due_date, task.queue
        FROM task
        LEFT JOIN patient_data AS patients ON patients.pid = task.patient_id";

    /** Each note or change with its author's uuid and name. */
    private const NOTE_SELECT = <<<'SQL'
        SELECT
            n.id,
            n.task_id,
            n.created,
            n.kind,
            n.old_value,
            n.new_value,
            n.text,
            n.author_id,
            u.uuid AS author_uuid,
            TRIM(CONCAT(COALESCE(u.fname, ''), ' ', COALESCE(u.lname, '')))
                AS author_name
        FROM task_note AS n
        LEFT JOIN users AS u ON n.author_id = u.id
        SQL;

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    /**
     * @return string[]
     */
    public function getUuidFields(): array
    {
        return ['uuid', 'puuid', 'focus_uuid', 'owner_uuid', 'requester_uuid', 'part_of_uuid'];
    }

    /**
     * @param array<string, ISearchField> $search
     * @param mixed $isAndCondition
     * @param ?SearchQueryConfig $config paging (_count, _offset); with _count the query reads one row past the
     *                                   page so the result knows whether there is more
     */
    public function search(array $search, $isAndCondition = true, ?SearchQueryConfig $config = null): ProcessingResult
    {
        $processingResult = new ProcessingResult();
        $pagination = $config?->getPagination();
        if ($pagination !== null) {
            $processingResult->setPagination($pagination);
        }
        try {
            $where = FhirSearchWhereClauseBuilder::build($search, $isAndCondition !== false);
            // The tasks, then their inputs, outputs and notes: four statements, read in one
            // transaction so they see one snapshot. Read apart, an update committing between them
            // would pair one version of a task with another version's inputs and outputs. The
            // snapshot needs REPEATABLE READ, so it's asked for here rather than left to the server's
            // default, which a site can set to READ COMMITTED (OpenEMR sets no level). SET TRANSACTION
            // is refused inside an open transaction, so a caller that wraps this read in its own gets
            // an error, where ADODB's BEGIN would otherwise commit the caller's transaction (ADODB's
            // transactions don't nest).
            QueryUtils::sqlStatementThrowException('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', [], true);
            [$records, $parameters, $notes] = QueryUtils::inTransaction(static function () use ($where, $pagination): array {
                $records = QueryUtils::fetchRecords(
                    'SELECT tasks.* FROM (' . self::SELECT . ') AS tasks ' . $where->getFragment() . ' ORDER BY tasks.id '
                        . self::pagingClause($pagination),
                    $where->getBoundValues()
                );
                $ids = array_map(static fn(array $row): mixed => $row['id'] ?? null, $records);
                return [$records, array_map(static fn(string $table): array => self::parametersOf($table, $ids), self::PARAMETER_TABLES), self::notesOf($ids, 'note')];
            });
            foreach ($records as $row) {
                $record = [];
                foreach ($row as $column => $value) {
                    if (is_string($column)) {
                        $record[$column] = $value;
                    }
                }
                $record = $this->createResultRecordFromDatabaseResult($record);
                $id = $row['id'] ?? null;
                foreach ($parameters as $key => $byTask) {
                    $record[$key] = is_numeric($id) ? ($byTask[(int)$id] ?? []) : [];
                }
                $record['notes'] = is_numeric($id) ? ($notes[(int)$id] ?? []) : [];
                $processingResult->addData($record);
            }
        } catch (SearchFieldException $exception) {
            $processingResult->setValidationMessages([$exception->getField() => $exception->getMessage()]);
        }
        return $processingResult;
    }

    /**
     * One task as search() returns it, by uuid, or null.
     *
     * @return ?array<string, mixed>
     */
    public function getOne(string $uuid): ?array
    {
        $records = $this->search(['_id' => new TokenSearchField('uuid', [$uuid], true)])->getData();
        $record = is_array($records) ? ($records[0] ?? null) : null;
        return is_array($record) ? self::stringKeyed($record) : null;
    }

    /**
     * What a write needs to know about a stored task: its patient, status, parent and version, and
     * the code, focus and owner a referral's Task keeps. Null for no such task, including an id that
     * isn't a uuid at all.
     *
     * @return ?array{id: int, patient_id: ?int, status: string, part_of_uuid: ?string, version: int, code: ?string, focus_type: ?string, focus_uuid: ?string, owner_type: ?string, owner_uuid: ?string}
     */
    public function getForWrite(string $uuid): ?array
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT id, patient_id, status, part_of_uuid, version, code, focus_type, focus_uuid, owner_type, owner_uuid FROM task WHERE uuid = ?',
            [UuidRegistry::uuidToBytes($uuid)]
        );
        if (!is_array($row) || !is_numeric($row['id'] ?? null)) {
            return null;
        }
        $text = static fn(mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $uuid = static fn(mixed $value): ?string => is_string($value) && $value !== '' ? UuidRegistry::uuidToString($value) : null;
        return [
            'id' => (int)$row['id'],
            'patient_id' => is_numeric($row['patient_id'] ?? null) ? (int)$row['patient_id'] : null,
            'status' => is_string($row['status'] ?? null) ? $row['status'] : '',
            'part_of_uuid' => $uuid($row['part_of_uuid'] ?? null),
            'version' => is_numeric($row['version'] ?? null) ? (int)$row['version'] : 1,
            'code' => $text($row['code'] ?? null),
            'focus_type' => $text($row['focus_type'] ?? null),
            'focus_uuid' => $uuid($row['focus_uuid'] ?? null),
            'owner_type' => $text($row['owner_type'] ?? null),
            'owner_uuid' => $uuid($row['owner_uuid'] ?? null),
        ];
    }

    /**
     * Saves a new task with its inputs and outputs and returns its uuid.
     *
     * @param array<string, string|null> $fields the task's columns, uuids as strings
     * @param list<array<string, string|null>> $inputs task_input rows in order, value_uuid as a string
     * @param list<array<string, string|null>> $outputs task_output rows in order, value_uuid as a string
     */
    public function insert(array $fields, ?int $patientId, ?int $userId, array $inputs = [], array $outputs = []): string
    {
        $uuid = (new UuidRegistry(['table_name' => self::TABLE_NAME]))->createUuid();
        $columns = self::columns($fields);
        $sql = 'INSERT INTO task (uuid, patient_id, created_by, updated_by, version'
            . implode('', array_map(static fn(string $c): string => ", `$c`", array_keys($columns)))
            . ') VALUES (?, ?, ?, ?, 1' . str_repeat(', ?', count($columns)) . ')';
        $status = $fields['status'] ?? 'requested';
        QueryUtils::inTransaction(static function () use ($sql, $uuid, $patientId, $userId, $columns, $inputs, $outputs, $status): void {
            $taskId = QueryUtils::sqlInsert($sql, array_merge([$uuid, $patientId, $userId, $userId], array_values($columns)));
            self::insertParameters(self::PARAMETER_TABLES['inputs'], $taskId, $inputs);
            self::insertParameters(self::PARAMETER_TABLES['outputs'], $taskId, $outputs);
            self::insertNote($taskId, $userId, 'created', null, $status, null);
        });
        return UuidRegistry::uuidToString($uuid);
    }

    /**
     * Runs $action in one transaction that insert(), update() and addNote() join, so a task and the
     * change that depends on it are committed or rolled back together.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     *
     * When $action returns but the transaction can't be committed, this throws SqlQueryException, so
     * callers handle it as they do any database refusal; what $action throws passes through as is.
     * (Not a @throws tag: that would hide what $action throws from the callers' catches.)
     */
    public function atomically(callable $action): mixed
    {
        $returned = false;
        try {
            return QueryUtils::inOuterTransaction(
                /** @return T */
                static function () use ($action, &$returned): mixed {
                    $result = $action();
                    $returned = true;
                    return $result;
                }
            );
        } catch (\RuntimeException $e) {
            if (!$returned || $e instanceof SqlQueryException) {
                throw $e;
            }
            // inOuterTransaction() signals a failed commit with a plain RuntimeException.
            throw new SqlQueryException('COMMIT', 'The task transaction could not be committed', 0, $e);
        }
    }

    /**
     * Updates a task and raises its version, only while its version is still the one expected
     * (If-Match) when one is given. False when no row matched: the task is gone, or changed since.
     * Inputs and outputs, when given, replace the task's own in the same transaction; null leaves them.
     * Each change TaskChanges::between() finds is kept in task_note, in the same transaction, so
     * the history holds every writer's changes: the task list's, the FHIR API's and referrals'.
     *
     * @param array<string, string|null> $fields the task's columns, uuids as strings
     * @param ?list<array<string, string|null>> $inputs task_input rows in order, value_uuid as a string
     * @param ?list<array<string, string|null>> $outputs task_output rows in order, value_uuid as a string
     * @param ?string $reason why the change was made, kept with each change it records
     */
    public function update(string $uuid, array $fields, ?int $userId, ?int $expectedVersion = null, ?array $inputs = null, ?array $outputs = null, ?string $reason = null): bool
    {
        $columns = self::columns($fields);
        // A due date moved to another day without a series day given (as by the API) takes the new
        // date's day as the series' day, as a move on the task list does (TaskManager::schedule()),
        // for a task repeating by months; others store none. Set before due_date and recurrence, as
        // MySQL assigns in order, so it compares with the old date. A row never moved keeps its own.
        $moveDay = array_key_exists('due_date', $columns) && !array_key_exists('recurrence_day', $columns);
        $byMonths = array_values(array_map(
            static fn(TaskRecurrence $r): string => $r->value,
            array_filter(TaskRecurrence::cases(), static fn(TaskRecurrence $r): bool => $r->byMonths())
        ));
        $newRecurrence = array_key_exists('recurrence', $columns) ? TaskRecurrence::tryFrom($columns['recurrence'] ?? '') : null;
        $byMonthsSql = array_key_exists('recurrence', $columns)
            ? '?'
            : 'recurrence IN (' . implode(', ', array_fill(0, count($byMonths), '?')) . ')';
        $byMonthsBinds = array_key_exists('recurrence', $columns) ? [$newRecurrence?->byMonths() === true ? 1 : 0] : $byMonths;
        $sql = 'UPDATE task SET updated_by = ?, version = version + 1'
            . ($moveDay ? ', recurrence_day = IF(DATE(due_date) <=> DATE(?), recurrence_day, IF(' . $byMonthsSql . ', DAY(?), NULL))' : '')
            . implode('', array_map(static fn(string $c): string => ", `$c` = ?", array_keys($columns)))
            . ' WHERE uuid = ?' . ($expectedVersion === null ? '' : ' AND version = ?');
        $binds = array_merge(
            [$userId],
            $moveDay ? array_merge([$columns['due_date']], $byMonthsBinds, [$columns['due_date']]) : [],
            array_values($columns),
            [UuidRegistry::uuidToBytes($uuid)]
        );
        if ($expectedVersion !== null) {
            $binds[] = $expectedVersion;
        }
        return QueryUtils::inTransaction(static function () use ($sql, $binds, $uuid, $fields, $userId, $inputs, $outputs, $reason): bool {
            // Read before the write, and locked, so the history compares with the values this update replaces.
            $before = QueryUtils::querySingleRow(
                'SELECT id, ' . implode(', ', TaskChanges::COLUMNS) . ' FROM task WHERE uuid = ? FOR UPDATE',
                [UuidRegistry::uuidToBytes($uuid)]
            );
            QueryUtils::sqlStatementThrowException($sql, $binds);
            // The UPDATE holds the task's row until the transaction ends, so a rival update waits
            // and then finds the version moved on, rather than mixing its inputs and outputs with these.
            if (QueryUtils::affectedRows() < 1 || !is_array($before) || !is_numeric($before['id'] ?? null)) {
                return false;
            }
            $taskId = (int)$before['id'];
            foreach (['inputs' => $inputs, 'outputs' => $outputs] as $key => $rows) {
                if ($rows !== null) {
                    $table = self::PARAMETER_TABLES[$key];
                    QueryUtils::sqlStatementThrowException("DELETE FROM `$table` WHERE task_id = ?", [$taskId]);
                    self::insertParameters($table, $taskId, $rows);
                }
            }
            foreach (TaskChanges::between($before, $fields) as $kind => [$old, $new]) {
                if ($kind === 'description') {
                    // What a task asks for can run to 10,000 characters, past old_value's 255: the
                    // earlier wording is kept whole as the entry's text, and the new one is the task's.
                    self::insertNote($taskId, $userId, $kind, null, null, $old);
                    continue;
                }
                self::insertNote($taskId, $userId, $kind, $old, $new, $reason);
            }
            return true;
        });
    }

    /**
     * Adds a note to a task (FHIR Task.note), returning the task's status as the note was saved;
     * null when there is no such task.
     */
    public function addNote(string $uuid, string $text, ?int $userId): ?string
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return null;
        }
        $bytes = UuidRegistry::uuidToBytes($uuid);
        // The note changes what Task.note returns, so the task's version and last_modified move with
        // it, for ETag and _lastUpdated readers; together, so a failed insert moves neither.
        // The status is read under the same lock, so it is the one the task had when the note went on.
        return QueryUtils::inTransaction(static function () use ($bytes, $text, $userId): ?string {
            $row = QueryUtils::querySingleRow('SELECT id, status FROM task WHERE uuid = ? FOR UPDATE', [$bytes]);
            if (!is_array($row) || !is_numeric($row['id'] ?? null) || !is_string($row['status'] ?? null)) {
                return null;
            }
            QueryUtils::sqlStatementThrowException('UPDATE task SET version = version + 1, updated_by = ? WHERE id = ?', [$userId, (int)$row['id']]);
            self::insertNote((int)$row['id'], $userId, 'note', null, null, $text);
            return $row['status'];
        });
    }

    /**
     * The notes and changes of these tasks, oldest first, by task id, each with its author's uuid and name.
     *
     * @param array<mixed> $taskIds
     * @param ?string      $kind    only entries of this kind, such as 'note' for Task.note; null for all
     * @return array<int, list<array{id: int, created: string, kind: string, old_value: ?string, new_value: ?string, text: ?string, author_id: ?int, author_uuid: ?string, author_name: ?string}>>
     */
    public static function notesOf(array $taskIds, ?string $kind = null): array
    {
        $ids = array_values(array_unique(array_map(intval(...), array_filter($taskIds, is_numeric(...)))));
        if ($ids === []) {
            return [];
        }
        $records = QueryUtils::fetchRecords(
            self::NOTE_SELECT . ' WHERE n.task_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
                . ($kind === null ? '' : ' AND n.kind = ?') . ' ORDER BY n.task_id, n.id',
            $kind === null ? $ids : [...$ids, $kind]
        );
        $text = static fn(mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $byTask = [];
        foreach ($records as $record) {
            if (!is_numeric($record['task_id'] ?? null) || !is_numeric($record['id'] ?? null)) {
                continue;
            }
            $authorUuid = $text($record['author_uuid'] ?? null);
            $byTask[(int)$record['task_id']][] = [
                'id' => (int)$record['id'],
                'created' => $text($record['created'] ?? null) ?? '',
                'kind' => $text($record['kind'] ?? null) ?? 'note',
                'old_value' => $text($record['old_value'] ?? null),
                'new_value' => $text($record['new_value'] ?? null),
                'text' => $text($record['text'] ?? null),
                'author_id' => is_numeric($record['author_id'] ?? null) ? (int)$record['author_id'] : null,
                'author_uuid' => $authorUuid === null ? null : UuidRegistry::uuidToString($authorUuid),
                'author_name' => $text($record['author_name'] ?? null),
            ];
        }
        return $byTask;
    }

    /**
     * One row of a task's notes and history, with the version of the task it made (revision): it is
     * written after the task's own write, in the same transaction, so that is the task's version now.
     * Values longer than their column are cut, as a note's text never is.
     */
    private static function insertNote(int $taskId, ?int $userId, string $kind, ?string $old, ?string $new, ?string $text): void
    {
        $cut = static fn(?string $value): ?string => $value === null ? null : mb_substr($value, 0, 255);
        QueryUtils::sqlInsert(
            'INSERT INTO task_note (task_id, author_id, kind, old_value, new_value, `text`, revision)'
                . ' VALUES (?, ?, ?, ?, ?, ?, (SELECT t.version FROM task AS t WHERE t.id = ?))',
            [$taskId, $userId, $kind, $cut($old), $cut($new), $text, $taskId]
        );
    }

    /**
     * @param 'task_input'|'task_output' $table
     * @param list<array<string, string|null>> $rows
     */
    private static function insertParameters(string $table, int $taskId, array $rows): void
    {
        $sql = "INSERT INTO `$table` (task_id, seq, " . implode(', ', self::PARAMETER_COLUMNS) . ') VALUES (?, ?'
            . str_repeat(', ?', count(self::PARAMETER_COLUMNS)) . ')';
        foreach ($rows as $seq => $row) {
            $binds = [$taskId, $seq];
            foreach (self::PARAMETER_COLUMNS as $column) {
                $value = $row[$column] ?? null;
                $binds[] = $column === 'value_uuid' && $value !== null ? UuidRegistry::uuidToBytes($value) : $value;
            }
            QueryUtils::sqlInsert($sql, $binds);
        }
    }

    /**
     * The inputs or outputs of these tasks in order, by task id, value_uuid as a string.
     *
     * @param 'task_input'|'task_output' $table
     * @param array<mixed> $taskIds
     * @return array<int, list<array<string, string|null>>>
     */
    private static function parametersOf(string $table, array $taskIds): array
    {
        $ids = array_values(array_unique(array_map(intval(...), array_filter($taskIds, is_numeric(...)))));
        if ($ids === []) {
            return [];
        }
        $records = QueryUtils::fetchRecords(
            'SELECT task_id, ' . implode(', ', self::PARAMETER_COLUMNS) . " FROM `$table` WHERE task_id IN ("
                . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY task_id, seq, id',
            $ids
        );
        $byTask = [];
        foreach ($records as $record) {
            $taskId = $record['task_id'] ?? null;
            if (!is_numeric($taskId)) {
                continue;
            }
            $row = [];
            foreach (self::PARAMETER_COLUMNS as $column) {
                $value = $record[$column] ?? null;
                $row[$column] = is_string($value) ? ($column === 'value_uuid' ? UuidRegistry::uuidToString($value) : $value) : null;
            }
            $byTask[(int)$taskId][] = $row;
        }
        return $byTask;
    }

    /**
     * The writable columns, uuid columns as bytes. A write names only these, so a field that
     * isn't one of them can't reach the SQL.
     *
     * @param array<string, string|null> $fields
     * @return array<string, string|null>
     */
    private static function columns(array $fields): array
    {
        $writable = ['status', 'status_reason', 'business_status', 'intent', 'priority', 'code', 'code_system', 'description',
            'focus_type', 'focus_uuid', 'owner_type', 'owner_uuid', 'requester_type', 'requester_uuid', 'part_of_uuid', 'authored_on',
            'due_date', 'queue', 'recurrence', 'recurrence_day', 'escalated_at', 'source', 'snoozed_until'];
        $columns = [];
        foreach ($writable as $column) {
            if (array_key_exists($column, $fields)) {
                $value = $fields[$column];
                $columns[$column] = $value !== null && str_ends_with($column, '_uuid') ? UuidRegistry::uuidToBytes($value) : $value;
            }
        }
        return $columns;
    }

    /**
     * @param array<mixed> $record
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $record): array
    {
        $out = [];
        foreach ($record as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * The page as SQL: SearchConfigClauseBuilder's LIMIT and OFFSET for _count (with or without _offset).
     * It writes nothing when there is no limit, so _offset alone gets its own clause here; MySQL takes
     * an OFFSET only after a LIMIT, hence the largest one.
     */
    private static function pagingClause(?QueryPagination $pagination): string
    {
        $clause = SearchConfigClauseBuilder::buildQueryPaginationClause($pagination);
        $offset = $pagination?->getCurrentOffsetId();
        if ($clause === '' && is_numeric($offset) && (int)$offset > 0) {
            $clause = 'LIMIT 18446744073709551615 OFFSET ' . (int)$offset;
        }
        return $clause;
    }
}
