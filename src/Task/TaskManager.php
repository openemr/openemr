<?php

/**
 * Creates and works tasks for the task list, through TaskStore (TaskService), which keeps each change in the
 * task's history, and tells listeners (TaskCreatedEvent, TaskChangedEvent).
 *
 * A NewTask's focus is trusted as the caller gives it: core and modules pass the record a task
 * follows up on. The task list itself doesn't take one from a request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Events\Task\TaskChangedEvent;
use OpenEMR\Events\Task\TaskCreatedEvent;
use OpenEMR\Services\FHIR\FhirTaskWriteRules;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class TaskManager implements TaskCommands
{
    private const DB_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private TaskStore $tasks,
        private TaskList $list,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     */
    public function create(NewTask $task, TaskActor $actor): string
    {
        return $this->insert($task, $actor);
    }

    /** Moves a staff task along at the version the person saw; a hold or cancellation keeps its reason as Task.statusReason. */
    public function act(string $uuid, TaskAction $action, TaskActor $actor, TaskAccess $access, int $version, ?string $reason): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        $reason = self::text($reason);
        if (
            !$access->mayChange($task->patientId)
            || !$task->isStaffTask()
            // A referral's own task moves with the referral: its reply completes it. A task made part
            // of it through the API isn't one the reply completes, so it is worked here.
            || (!$task->isSubtask && $task->ownerType !== null && $task->isReferralTask() && $task->focusUuid !== null && $this->list->isReferral($task->focusUuid))
            || !$action->allowedFrom($task->status)
            || ($action->needsReason() && $reason === null)
            || ($reason !== null && mb_strlen($reason) > FhirTaskWriteRules::MAX_SYSTEM)
        ) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        $fields = [
            'status' => $action->target()->value,
            // FHIR Task.statusReason says why it is on hold or cancelled; carrying on clears it.
            'status_reason' => $action->needsReason() ? $reason : null,
        ];
        if ($action->claims() && $task->ownerType === null) {
            $fields['owner_type'] = 'Practitioner';
            $fields['owner_uuid'] = $actor->uuid;
        }
        // Closing a repeating task hands the repeat on to the next one.
        $repeats = $task->recurrence !== null && !$action->target()->isOpen();
        if ($repeats) {
            $fields['recurrence'] = null;
        }
        $outcome = $this->update($task, $fields, $actor, $version, $reason);
        if ($repeats && $outcome === TaskWriteOutcome::Done) {
            $this->next($task, $actor);
        }
        return $outcome;
    }

    /**
     * Opens a task OpenEMR or a module asked for, keyed by what it is for (task.source) so it gets
     * one task. It has no requester. TaskAutomation checks first that the key has none yet.
     *
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     */
    public function createFor(NewTask $task, string $source): string
    {
        return $this->insert($task, null, $source);
    }

    /**
     * Closes an open staff task whose work was dealt with somewhere else, as OpenEMR, keeping why.
     * False when it is closed already, isn't the practice's to close, or changed meanwhile.
     */
    public function closeFor(string $uuid, TaskStatus $status, TaskAutoReason $reason): bool
    {
        $task = $this->list->task($uuid);
        if ($task === null || !$task->status->isOpen() || !$task->isStaffTask() || $status->isOpen()) {
            return false;
        }
        $fields = ['status' => $status->value];
        $repeats = $task->recurrence !== null;
        if ($repeats) {
            $fields['recurrence'] = null;
        }
        if (!$this->tasks->update($task->uuid, $fields, null, $task->version, null, null, $reason->value)) {
            return false;
        }
        $this->changed($task, $status->value, null);
        if ($repeats) {
            $this->next($task, null);
        }
        return true;
    }

    /**
     * Makes the next copy of a repeating task that was closed somewhere other than the task list,
     * such as through the FHIR API. False when it isn't closed and repeating, or another run got
     * to it first.
     */
    public function repeatClosed(string $uuid): bool
    {
        $task = $this->list->task($uuid);
        if ($task === null || $task->recurrence === null || $task->status->isOpen()) {
            return false;
        }
        if (!$this->tasks->update($task->uuid, ['recurrence' => null], null, $task->version)) {
            return false;
        }
        $this->next($task, null);
        return true;
    }

    /**
     * Gives an open staff task to a user, or puts it in a queue; back in a queue, a taken task waits
     * to be taken again. A referral's own task keeps its recipient: it is sent elsewhere from the
     * referral's Refer To.
     */
    public function assign(string $uuid, ?int $ownerUserId, ?string $queue, TaskActor $actor, TaskAccess $access, int $version, ?string $reason): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        $owner = $ownerUserId === null ? null : $this->list->actor($ownerUserId);
        if (
            !$access->mayChange($task->patientId)
            || !$task->isStaffTask()
            || ($task->ownerType !== null && $task->isReferralTask() && $task->focusUuid !== null && $this->list->isReferral($task->focusUuid))
            || !$task->status->isOpen()
            || ($ownerUserId === null && $queue === null)
            || ($ownerUserId !== null && $owner === null)
            || ($queue !== null && !array_key_exists($queue, $this->list->queues()))
        ) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        $fields = [
            'owner_type' => $owner === null ? null : 'Practitioner',
            'owner_uuid' => $owner?->uuid,
            'queue' => $queue,
        ];
        // Back in the queue, a task someone had taken, started or put on hold waits to be taken again.
        if ($owner === null && in_array($task->status, [TaskStatus::Accepted, TaskStatus::InProgress, TaskStatus::OnHold], true)) {
            $fields['status'] = TaskStatus::Requested->value;
            $fields['status_reason'] = null;
        }
        return $this->update($task, $fields, $actor, $version, self::text($reason));
    }

    /**
     * Sets an open staff task's priority, due date and repeat at the version the person saw. The
     * form picks a day, so a due date on the day the task already has keeps its time.
     */
    public function schedule(string $uuid, TaskPriority $priority, ?\DateTimeImmutable $due, ?TaskRecurrence $recurrence, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        if (!$access->mayChange($task->patientId) || !$task->isStaffTask() || !$task->status->isOpen()) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        if ($due !== null && $task->due !== null && $due->format('Y-m-d') === $task->due->format('Y-m-d')) {
            $due = $task->due;
        }
        return $this->update($task, [
            'priority' => $priority->value,
            'due_date' => $due?->format(self::DB_FORMAT),
            'recurrence' => $recurrence?->value,
        ], $actor, $version, null);
    }

    /** Adds a note to any task the user may see, staff task or not. */
    public function note(string $uuid, string $text, TaskActor $actor, TaskAccess $access): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        $text = self::text($text);
        if (!$access->mayAdd($task->patientId)) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($text === null || mb_strlen($text) > FhirTaskWriteRules::MAX_TEXT) {
            return TaskWriteOutcome::NotAllowed;
        }
        $status = $this->tasks->addNote($uuid, $text, $actor->userId);
        if ($status === null) {
            return TaskWriteOutcome::NotFound;
        }
        // A note changes no status; the event gives the one the task had as the note was saved,
        // which someone may have changed since this read it.
        $this->dispatcher->dispatch(
            new TaskChangedEvent($task->uuid, $task->patientId, $status, $status, $actor->userId),
            TaskChangedEvent::EVENT_NAME
        );
        return TaskWriteOutcome::Done;
    }

    /**
     * Stores a new task and tells listeners. With no actor, OpenEMR made it on its own: it has no
     * requester.
     *
     * @param ?string $source what it was opened for, when OpenEMR or a module opened it
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     */
    private function insert(NewTask $task, ?TaskActor $actor, ?string $source = null): string
    {
        if ($task->patientId !== null && $this->list->patientName($task->patientId) === null) {
            throw new \DomainException('There is no patient ' . $task->patientId);
        }
        if ($task->queue !== null && !array_key_exists($task->queue, $this->list->queues())) {
            throw new \DomainException('There is no task queue ' . $task->queue);
        }
        $owner = $task->ownerUserId === null ? null : $this->list->actor($task->ownerUserId);
        if ($task->ownerUserId !== null && $owner === null) {
            throw new \DomainException('There is no active user ' . $task->ownerUserId);
        }
        $uuid = $this->tasks->insert([
            'status' => TaskStatus::Requested->value,
            'intent' => 'order',
            'priority' => $task->priority->value,
            'description' => $task->description,
            'focus_type' => $task->focusType,
            'focus_uuid' => $task->focusUuid,
            'owner_type' => $owner === null ? null : 'Practitioner',
            'owner_uuid' => $owner?->uuid,
            'queue' => $task->queue,
            'requester_type' => $actor === null ? null : 'Practitioner',
            'requester_uuid' => $actor?->uuid,
            'authored_on' => $this->clock->now()->format(self::DB_FORMAT),
            'due_date' => $task->due?->format(self::DB_FORMAT),
            'recurrence' => $task->recurrence?->value,
            'source' => $source,
        ], $task->patientId, $actor?->userId);
        $this->dispatcher->dispatch(
            new TaskCreatedEvent($uuid, $task->patientId, $owner?->userId, $task->queue, $actor?->userId),
            TaskCreatedEvent::EVENT_NAME
        );
        return $uuid;
    }

    /** The task, when this user may see it. */
    private function visible(string $uuid, TaskAccess $access): ?TaskSummary
    {
        $task = $this->list->task($uuid);
        return $task !== null && $access->allows($task->patientId) ? $task : null;
    }

    /**
     * Writes the change at the version the person saw, and tells listeners.
     *
     * @param array<string, string|null> $fields
     */
    private function update(TaskSummary $task, array $fields, TaskActor $actor, int $version, ?string $reason): TaskWriteOutcome
    {
        if (!$this->tasks->update($task->uuid, $fields, $actor->userId, $version, null, null, $reason)) {
            return TaskWriteOutcome::Conflict;
        }
        $this->changed($task, $fields['status'] ?? $task->status->value, $actor);
        return TaskWriteOutcome::Done;
    }

    private function changed(TaskSummary $task, string $newStatus, ?TaskActor $actor): void
    {
        $this->dispatcher->dispatch(
            new TaskChangedEvent($task->uuid, $task->patientId, $task->status->value, $newStatus, $actor?->userId),
            TaskChangedEvent::EVENT_NAME
        );
    }

    /**
     * The next copy of a repeating task just closed: the same work for the same patient, person
     * and queue, due one interval on. A task made through the API without a description isn't repeated.
     */
    private function next(TaskSummary $closed, ?TaskActor $actor): void
    {
        if ($closed->recurrence === null || $closed->description === null) {
            return;
        }
        $owner = $closed->ownerUserId === null ? null : $this->list->actor($closed->ownerUserId);
        $this->insert(new NewTask(
            $closed->description,
            $closed->patientId,
            $closed->priority,
            $closed->recurrence->nextDue($closed->due, $this->clock->now()),
            // Someone who has left can't be given the next one, nor can a queue since retired.
            $owner?->userId,
            $closed->queue !== null && array_key_exists($closed->queue, $this->list->queues()) ? $closed->queue : null,
            recurrence: $closed->recurrence,
        ), $actor);
    }

    /** Text as the person typed it, trimmed, or null for none. */
    private static function text(?string $text): ?string
    {
        $text = $text === null ? '' : trim($text);
        return $text === '' ? null : $text;
    }
}
