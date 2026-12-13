<?php

/**
 * What OpenEMR reads and keeps to open and close tasks on its own: which sources are turned on,
 * what has arrived since it last looked, and which of its tasks' sources are dealt with.
 * TaskRepository answers it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskSourceQueries
{
    /**
     * Each kind of source as it is set up, in TaskSourceKind order.
     *
     * @return list<TaskSourceSetup>
     */
    public function sourceSetups(): array;

    /**
     * Stores a source's setup. Turning it on starts from what is newest now, so only what arrives
     * after gets a task.
     *
     * @throws \DomainException when the queue isn't an active queue
     */
    public function saveSourceSetup(TaskSourceSetup $setup): void;

    /**
     * What has arrived for a source after the row it last looked at, oldest first, that still
     * needs someone (a result waiting for review, a request still pending) and has no task yet.
     * The rows since the sweep before last are included again, for one that committed late.
     *
     * @return list<TaskSourceRecord>
     */
    public function newSourceRecords(TaskSourceKind $kind, int $limit): array;

    /**
     * Moves a source's cursor on to the last row looked at; each sweep calls it, even with none.
     * A sweep that stopped part way says so, and the rows to read again stay as they were.
     */
    public function advanceSource(TaskSourceKind $kind, int $lastId, bool $finished = true): void;

    /** The uuid of the task a source key already has, open or not, or null. */
    public function taskForSource(string $key): ?string;

    /**
     * Open tasks of a kind whose source has been dealt with somewhere else, and how each ends:
     * a reviewed result or a decided request completes it; a cancelled request cancels it.
     *
     * @return list<array{uuid: string, status: TaskStatus, reason: TaskAutoReason}>
     */
    public function resolvedSourceTasks(TaskSourceKind $kind, int $limit): array;

    /**
     * Open routine result tasks whose result now has an abnormal value: a lab's rows arrive one by
     * one, so the task may have been opened before the abnormal one was saved.
     *
     * @return list<string> task uuids
     */
    public function abnormalRoutineResultTasks(int $limit): array;

    /** The active queue's id as Lists has it now (Providers renamed providers, say), or null when it's retired. */
    public function activeQueue(string $queue): ?string;
}
