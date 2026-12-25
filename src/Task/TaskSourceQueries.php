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
     * after gets a task. For patient flags, $flagAnswers (patient_flag_option ids), when given, are
     * made the answers that open a task, saved with the setup so neither is kept without the other.
     *
     * @param ?list<int> $flagAnswers
     * @throws \DomainException when the queue isn't an active queue, or days ahead are out of range
     */
    public function saveSourceSetup(TaskSourceSetup $setup, ?array $flagAnswers = null): void;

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
     * One patient's open flag tasks whose flag has changed since, and how each ends.
     *
     * @return list<array{uuid: string, status: TaskStatus, reason: TaskAutoReason}>
     */
    public function resolvedFlagTasksFor(int $patientId): array;

    /**
     * Open routine result tasks whose result now has an abnormal value: a lab's rows arrive one by
     * one, so the task may have been opened before the abnormal one was saved.
     *
     * @return list<string> task uuids
     */
    public function abnormalRoutineResultTasks(int $limit): array;

    /** The active queue's id as Lists has it now (Providers renamed providers, say), or null when it's retired. */
    public function activeQueue(string $queue): ?string;

    /**
     * The new task for a patient's flag as it was just changed, when its answer is one ticked to
     * open a task and no open task already asks for it; null otherwise. Told of the change by
     * PatientFlagChangedEvent, so the task opens with the change rather than at the next sweep.
     */
    public function flagAnswerRecord(int $patientId, int $flagDefinitionId): ?TaskSourceRecord;

    /**
     * Patients' flag answers that lapse within $leadDays days, or lapsed in the last 30, with no task
     * to renew them yet: one task for each answer and the date it lapses.
     *
     * @return list<TaskSourceRecord>
     */
    public function flagRenewals(int $leadDays, int $limit): array;

    /**
     * Every answer of the flags tasks may name (active, and not limited to some users), and whether
     * it opens a task.
     *
     * @return list<TaskFlagAnswerChoice>
     */
    public function flagAnswerChoices(): array;

    /**
     * The patient flag a flag task is about, as it stands now, with the flag's ACO for the caller
     * to check: null for a task that isn't a flag's, or whose flag answer is gone.
     */
    public function flagForTask(string $source): ?TaskFlagDetails;

    /**
     * How a task resolvedSourceTasks() found dealt with ends now, read again just before it is
     * closed: null when it no longer is.
     *
     * @return ?array{status: TaskStatus, reason: TaskAutoReason}
     */
    public function currentEnding(TaskSourceKind $kind, string $uuid): ?array;
}
