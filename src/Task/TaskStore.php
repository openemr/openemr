<?php

/**
 * Where tasks are written: OpenEMR\Services\TaskService, behind the FHIR Task API and the task list
 * alike, which keeps each change in the task's history.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Database\SqlQueryException;

interface TaskStore
{
    /**
     * Saves a new task with its inputs and outputs and returns its uuid.
     *
     * @param array<string, string|null> $fields the task's columns, uuids as strings
     * @param list<array<string, string|null>> $inputs task_input rows in order, value_uuid as a string
     * @param list<array<string, string|null>> $outputs task_output rows in order, value_uuid as a string
     * @throws SqlQueryException when the database refuses it, as the unique task.source does a second task for one source
     */
    public function insert(array $fields, ?int $patientId, ?int $userId, array $inputs = [], array $outputs = []): string;

    /**
     * Updates a task at the version expected, or any version for null. False when no row matched.
     *
     * @param array<string, string|null> $fields the task's columns, uuids as strings
     * @param ?list<array<string, string|null>> $inputs task_input rows in order, or null to leave them
     * @param ?list<array<string, string|null>> $outputs task_output rows in order, or null to leave them
     * @param ?string $reason why the change was made, kept with each change it records
     */
    public function update(string $uuid, array $fields, ?int $userId, ?int $expectedVersion = null, ?array $inputs = null, ?array $outputs = null, ?string $reason = null): bool;

    /** Adds a note to a task (FHIR Task.note), returning the task's status as the note was saved; null when there is no such task. */
    public function addNote(string $uuid, string $text, ?int $userId): ?string;

    /**
     * Runs $action in one transaction that the store's own writes join: everything it writes is
     * committed together, or rolled back together when it throws.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     *
     * When $action returns but the transaction can't be committed, this throws SqlQueryException;
     * what $action throws passes through as is.
     */
    public function atomically(callable $action): mixed;
}
