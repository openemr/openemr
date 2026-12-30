<?php

/**
 * Reading tasks for the task list, its badge and the patient dashboard, and who works which queue.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskList
{
    /** The tasks a filter matches, for this user, most pressing first, at most $limit of them. */
    public function tasks(TaskFilter $filter, TaskActor $actor, TaskAccess $access, \DateTimeImmutable $now, int $limit): TaskPage;

    /** One task by uuid, or null when there is none. */
    public function task(string $uuid): ?TaskSummary;

    /**
     * A task's notes and changes, oldest first.
     *
     * @return list<TaskNoteEntry>
     */
    public function history(string $uuid): array;

    /**
     * How many open tasks are in the user's inbox (TaskScope::Inbox), how many of them are overdue,
     * and how many are new to them; and how many tasks they asked for were closed by someone else
     * lately without their having seen it (updates).
     *
     * @return array{open: int, overdue: int, new: int, updates: int}
     */
    public function inboxCounts(TaskActor $actor, TaskAccess $access, \DateTimeImmutable $now): array;

    /**
     * The active task queues, option_id => title, in list order.
     *
     * @return array<string, string>
     */
    public function queues(): array;

    /**
     * The active queue's id as Lists has it now, matched by the database as the list's queue join
     * matches (so Lab finds lab, and on an accent-insensitive database Cafe finds Café), or null
     * when no active queue matches.
     */
    public function activeQueueId(string $queue): ?string;

    /**
     * The active queues a user works, by their option_ids as Lists has them now.
     *
     * @return list<string>
     */
    public function queuesOf(int $userId): array;

    /**
     * The retired queues a user still works, by their stored ids, with their titles where Lists
     * still has them: their waiting tasks stay in the user's inbox, so My Queues shows them.
     *
     * @return array<string, string>
     */
    public function retiredQueuesOf(int $userId): array;

    /**
     * Sets the queues a user works to exactly these, leaving out any that isn't an active queue.
     *
     * @param list<string> $queues task_queue option_ids
     */
    public function setQueuesOf(int $userId, array $queues): void;

    /**
     * The active users a task can be given to, users.id => name, by name.
     *
     * @return array<int, string>
     */
    public function owners(): array;

    /** A patient's name, "Last, First", or null when there is no such patient. */
    public function patientName(int $patientId): ?string;

    /** The user as a task actor, giving them a uuid if they have none yet; null for no such active user. */
    public function actor(int $userId): ?TaskActor;

    /** Whether a ServiceRequest uuid is a referral (a transactions row), not a lab order. */
    public function isReferral(string $serviceRequestUuid): bool;

    /** The uuid of the task OpenEMR or a module opened for a source key (task.source), or null for none. */
    public function taskForSource(string $source): ?string;

    /**
     * What the sweep's escalation changed on a task, as it was before: for each of priority, queue
     * and owner whose latest changes were escalations, the value before the first of them. A change
     * a person made since leaves that one out, so the task's own value stands.
     *
     * @return array{priority?: ?string, queue?: ?string, ownerUserId?: ?int}
     */
    public function beforeEscalation(string $uuid): array;

    /** The task's latest status change, when and by whom: its close, for a closed task; null when it has none. */
    public function closing(string $uuid): ?TaskClosing;

    /**
     * For each active queue, the open tasks no one has taken that are not snoozed, and how many of
     * them are overdue, as this user may see them; queues with none are left out.
     *
     * @return array<string, array{waiting: int, overdue: int}>
     */
    public function queueCounts(TaskAccess $access, \DateTimeImmutable $now): array;

    /**
     * Records that the user has seen the task at the version shown them, or as it is now when no
     * version is given, so it isn't new to them. A later version seen before is kept. Given the
     * count of marks as new read before the task was shown ($marks, from seenMarks()), a mark set
     * since is kept: the view began before it. False when the task is still marked new after it.
     */
    public function markSeen(string $uuid, int $userId, ?int $version = null, ?int $marks = null): bool;

    /** How many times the user has marked the task as new, read before a view so markSeen() can tell a later mark. */
    public function seenMarks(string $uuid, int $userId): int;

    /**
     * Marks the task new to the user again, until they next see it. Given a version, only while the
     * task is still at it, checked in the same statement as the write: false when it isn't.
     */
    public function markUnseen(string $uuid, int $userId, ?int $version = null): bool;
}
