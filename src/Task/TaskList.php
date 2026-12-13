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
     * How many open tasks are in the user's inbox (TaskScope::Inbox), and how many of them are overdue.
     *
     * @return array{open: int, overdue: int}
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
}
