<?php

/**
 * Creating and working tasks as a signed-in user. Each change is kept in the task's history, and
 * a change made with the version the person saw is refused when the task has moved on since.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskCommands
{
    /**
     * Creates the task, requested by the actor: its uuid, and whether everything told about it
     * afterwards took it.
     *
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     */
    public function create(NewTask $task, TaskActor $actor): TaskCreated;

    /**
     * Moves the task along: TaskAction::target() is its new status. Accepting or starting a task no
     * one has makes it the actor's.
     *
     * @param ?string $reason why, which a hold or a cancellation needs
     */
    public function act(string $uuid, TaskAction $action, TaskActor $actor, TaskAccess $access, int $version, ?string $reason): TaskWriteOutcome;

    /**
     * Gives the task to a user, or puts it back in a queue for whoever takes it next.
     *
     * @param ?int    $ownerUserId users.id, or null for no one
     * @param ?string $queue       a task_queue option_id, or null for none
     */
    public function assign(string $uuid, ?int $ownerUserId, ?string $queue, TaskActor $actor, TaskAccess $access, int $version, ?string $reason): TaskWriteOutcome;

    /** Changes how soon the task is due, how pressing it is, and whether it repeats (null: once). */
    public function schedule(string $uuid, TaskPriority $priority, ?\DateTimeImmutable $due, ?TaskRecurrence $recurrence, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome;

    /** Adds a note to the task. */
    public function note(string $uuid, string $text, TaskActor $actor, TaskAccess $access): TaskWriteOutcome;

    /** Puts a task someone has taken back in its queue. */
    public function putBack(string $uuid, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome;

    /** Sends an open staff task back to the user who asked for it, with why. */
    public function returnToRequester(string $uuid, TaskActor $actor, TaskAccess $access, int $version, string $reason): TaskWriteOutcome;

    /** Snoozes an open staff task until a time to come, or wakes it with null. */
    public function snooze(string $uuid, ?\DateTimeImmutable $until, TaskActor $actor, TaskAccess $access, int $version, ?string $reason): TaskWriteOutcome;

    /** Rewrites what an open staff task asks for; the old wording stays in its history. */
    public function describe(string $uuid, string $description, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome;
}
