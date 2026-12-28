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

use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Events\FailOpenEventDispatch;
use OpenEMR\Events\Task\TaskChangedEvent;
use OpenEMR\Events\Task\TaskCreatedEvent;
use OpenEMR\Services\FHIR\FhirTaskWriteRules;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class TaskManager implements TaskCommands
{
    private const DB_FORMAT = 'Y-m-d H:i:s';

    /** task.source of a repeating task's next copy: repeat:{the closed task's uuid}. */
    public const REPEAT_PREFIX = 'repeat:';

    public function __construct(
        private TaskStore $tasks,
        private TaskList $list,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     */
    public function create(NewTask $task, TaskActor $actor): TaskCreated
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
            || (!$task->isSubtask && $this->isReferralsOwn($task, $action->takesOwner()))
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
        // Taking or starting a task makes it yours; so does resuming one no one has, or it would sit
        // in progress with no one to take it.
        if ($action->takesOwner() && $task->ownerType === null) {
            $fields['owner_type'] = 'Practitioner';
            $fields['owner_uuid'] = $actor->uuid;
        }
        $outcome = $this->update($task, $fields, $actor, $version, $reason);
        // Done or cancelled, a repeating task hands the repeat on to the next copy. The close is
        // saved either way: if the copy can't be made now, the task keeps its repeat and the
        // background sweep makes the copy (repeatClosed()).
        if ($outcome->isSaved() && $task->recurrence !== null && self::repeatsWhen($action->target())) {
            try {
                // A listener that failed for the copy is reported as the close's own would be.
                if ($this->repeat($task->uuid, $version + 1, $actor, $actor->userId) === TaskWriteOutcome::DoneListenerFailed) {
                    $outcome = TaskWriteOutcome::DoneListenerFailed;
                }
            } catch (\DomainException | SqlQueryException) {
                // The close is saved; the copy is left for the sweep, which logs why if it still can't.
            }
        }
        return $outcome;
    }

    /**
     * Opens a task OpenEMR or a module asked for, keyed by what it is for (task.source) so it gets
     * one task, or finds the one the key has. It has no requester.
     *
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     * @throws SqlQueryException when the database refuses it and no task holds the source
     * @throws \LogicException inside a transaction, before anything is written: listeners are told after a commit
     */
    public function createFor(NewTask $task, string $source): string
    {
        // Listeners are told only after a commit, so inside the module's transaction nothing is written.
        FailOpenEventDispatch::refuseInsideTransaction(TaskCreatedEvent::EVENT_NAME);
        return $this->list->taskForSource($source) ?? $this->insertOnce($task, null, $source)->uuid;
    }

    /**
     * Closes an open staff task whose work was dealt with somewhere else, as OpenEMR, keeping why.
     * False when it is closed already, isn't the practice's to close, or changed meanwhile. With
     * $repeat false, a repeating task's next occurrence is left for the sweep.
     *
     * @throws SqlQueryException when the database refuses the close, as when the row is held past the lock wait
     * @throws \LogicException inside a transaction, before anything is written: listeners are told after a commit
     */
    public function closeFor(string $uuid, TaskStatus $status, TaskAutoReason $reason, bool $repeat = true): bool
    {
        FailOpenEventDispatch::refuseInsideTransaction(TaskChangedEvent::EVENT_NAME);
        $task = $this->list->task($uuid);
        if ($task === null || !$task->status->isOpen() || !$task->isStaffTask() || $status->isOpen()) {
            return false;
        }
        // A hold's reason no longer applies once it is closed; why it closed is in its history.
        if (!$this->tasks->update($task->uuid, ['status' => $status->value, 'status_reason' => null], null, $task->version, null, null, $reason->value)) {
            return false;
        }
        $this->changed($task, $status->value, null);
        if ($repeat && $task->recurrence !== null && self::repeatsWhen($status)) {
            try {
                $this->repeat($task->uuid, $task->version + 1, null, null);
            } catch (\DomainException | SqlQueryException) {
                // Left for the sweep, as in act().
            }
        }
        return true;
    }

    /** Whether the task is open: null when there is no such task. */
    public function isOpen(string $uuid): ?bool
    {
        return $this->list->task($uuid)?->status->isOpen();
    }

    /**
     * Raises an open staff task's priority, as OpenEMR, keeping why. False when it is closed, isn't
     * the practice's, is already as pressing, or changed meanwhile.
     */
    public function raiseFor(string $uuid, TaskPriority $priority, TaskAutoReason $reason): bool
    {
        $task = $this->list->task($uuid);
        if ($task === null || !$task->status->isOpen() || !$task->isStaffTask() || $task->priority->rank() <= $priority->rank()) {
            return false;
        }
        if (!$this->tasks->update($task->uuid, ['priority' => $priority->value], null, $task->version, null, null, $reason->value)) {
            return false;
        }
        $this->changed($task, $task->status->value, null);
        return true;
    }

    /**
     * Makes the next copy of a repeating task that was done or cancelled somewhere other than the
     * task list, such as through the FHIR API, or whose copy couldn't be made when it closed. False
     * when it isn't one, or changed meanwhile.
     *
     * @throws \DomainException when there is no copy to make, as for a patient who is gone; the
     *   task's repeat is taken off so the sweep doesn't try again
     * @throws SqlQueryException when the database refuses the copy; the task keeps its repeat for the next run
     */
    public function repeatClosed(string $uuid): bool
    {
        $task = $this->list->task($uuid);
        if ($task === null || $task->recurrence === null || !self::repeatsWhen($task->status)) {
            return false;
        }
        try {
            // Taken off as whoever closed it (its last change), as when the copy is made straight away:
            // the bookkeeping doesn't make the requester's own close look like someone else's change.
            return $this->repeat($task->uuid, $task->version, null, $task->updatedBy) !== null;
        } catch (\DomainException $e) {
            // Only a lasting refusal ends the series: nothing to copy, no patient to copy it for, a
            // task now owned outside the practice, or one now part of another task.
            // A queue or owner gone since it was read is left for the next run, which routes around it.
            $patientGone = $task->patientId !== null && $this->list->patientName($task->patientId) === null;
            if ($task->description === null || $task->isSubtask || $patientGone || !$task->isStaffTask() || $this->nextDueOf($task) === null) {
                $this->tasks->update($task->uuid, ['recurrence' => null], $task->updatedBy, $task->version);
            }
            throw $e;
        }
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
            || $this->isReferralsOwn($task, true)
            || !$task->status->isOpen()
            // Kept in task_note.text, whose TEXT column holds 65,535 bytes.
            || ($reason !== null && mb_strlen($reason) > FhirTaskWriteRules::MAX_TEXT)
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
        // Awake, too, whatever its status, when it leaves the person who had it for the queue: their
        // snooze kept it out of their own inbox, and would keep it from the members who now take it.
        if ($owner === null && $task->ownerUserId !== null && $task->snoozedUntil !== null) {
            $fields['snoozed_until'] = null;
        }
        return $this->update($task, $fields, $actor, $version, self::text($reason));
    }

    /**
     * Puts a task someone has taken back in its queue, for another member to take.
     */
    public function putBack(string $uuid, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        if (!$task->canPutBack() || $task->queue === null) {
            return TaskWriteOutcome::NotAllowed;
        }
        return $this->assign($uuid, null, $task->queue, $actor, $access, $version, null);
    }

    /**
     * Sends an open staff task back to the user who asked for it, with why, to be looked at again.
     * It waits for them as a new request, awake if it was snoozed.
     */
    public function returnToRequester(string $uuid, TaskActor $actor, TaskAccess $access, int $version, string $reason): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        $reason = self::text($reason);
        $requester = $task->requesterUserId === null ? null : $this->list->actor($task->requesterUserId);
        if (
            !$access->mayChange($task->patientId)
            || !$task->canReturnToRequester()
            // Back with the requester, it has an owner.
            || $this->isReferralsOwn($task, true)
            || $requester === null
            || $reason === null
            || mb_strlen($reason) > FhirTaskWriteRules::MAX_SYSTEM
        ) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        return $this->update($task, [
            'owner_type' => 'Practitioner',
            'owner_uuid' => $requester->uuid,
            'status' => TaskStatus::Requested->value,
            'status_reason' => null,
            'snoozed_until' => null,
        ], $actor, $version, $reason);
    }

    /**
     * Snoozes an open staff task until a time to come, keeping it out of inboxes until then, or
     * wakes it with null. Its status doesn't change.
     */
    public function snooze(string $uuid, ?\DateTimeImmutable $until, TaskActor $actor, TaskAccess $access, int $version, ?string $reason): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        $reason = self::text($reason);
        if (
            !$access->mayChange($task->patientId)
            || !$task->isStaffTask()
            || !$task->status->isOpen()
            || ($until !== null && $until <= $this->clock->now())
            || ($until === null && $task->snoozedUntil === null)
            || ($reason !== null && mb_strlen($reason) > FhirTaskWriteRules::MAX_SYSTEM)
        ) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        return $this->update($task, ['snoozed_until' => $until?->format(self::DB_FORMAT)], $actor, $version, $reason);
    }

    /**
     * Rewrites what an open staff task asks for, as when it was mistyped. The old wording stays in
     * its history.
     */
    public function describe(string $uuid, string $description, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome
    {
        $task = $this->visible($uuid, $access);
        if ($task === null) {
            return TaskWriteOutcome::NotFound;
        }
        $description = self::text($description);
        if (
            !$access->mayChange($task->patientId)
            || !$task->isStaffTask()
            || !$task->status->isOpen()
            || $description === null
            || mb_strlen($description) > FhirTaskWriteRules::MAX_TEXT
        ) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        if ($description === $task->description) {
            return TaskWriteOutcome::Done;
        }
        return $this->update($task, ['description' => $description], $actor, $version, null);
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
        if (
            !$access->mayChange($task->patientId)
            || !$task->isStaffTask()
            || !$task->status->isOpen()
            // A task without a description (one an API client made) has nothing to copy; one that is
            // part of another task belongs to that task's work, so it doesn't repeat on its own.
            || ($recurrence !== null && ($task->description === null || $task->isSubtask))
            || ($due !== null && !NewTask::storable($due))
        ) {
            return TaskWriteOutcome::NotAllowed;
        }
        if ($version !== $task->version) {
            return TaskWriteOutcome::Conflict;
        }
        // The series' day is the due date's, unless the day is unchanged on a task that already
        // repeats by months: then it is the day the series is on (seriesDay()), so a copy due on a
        // short month's last day keeps the day its series started on, and one from before the day
        // was kept, on a month's last day, stays there. A task starting to repeat takes its own day.
        $day = self::dayOf($due);
        if ($due !== null && $task->due !== null && $due->format('Y-m-d') === $task->due->format('Y-m-d')) {
            $due = $task->due;
            if ($task->recurrence?->byMonths() === true) {
                $day = $recurrence?->seriesDay($task->due, $task->recurrenceDay) ?? $day;
            }
        }
        return $this->update($task, [
            'priority' => $priority->value,
            'due_date' => $due?->format(self::DB_FORMAT),
            'recurrence' => $recurrence?->value,
            'recurrence_day' => self::seriesDay($recurrence, $day),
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
        $told = $this->tell(
            new TaskChangedEvent($task->uuid, $task->patientId, $status, $status, $actor->userId),
            TaskChangedEvent::EVENT_NAME
        );
        return $told ? TaskWriteOutcome::Done : TaskWriteOutcome::DoneListenerFailed;
    }

    /**
     * Stores a new task and tells listeners. With no actor, OpenEMR made it on its own: it has no
     * requester.
     *
     * @param ?string $source what it was opened for, when OpenEMR or a module opened it
     * @param ?TaskActor $requester who asked for it, when not the actor (a repeat's copy keeps its series' requester)
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     * @throws SqlQueryException when the database refuses it, as for a source that has its task already
     */
    private function insert(NewTask $task, ?TaskActor $actor, ?string $source = null, ?TaskActor $requester = null): TaskCreated
    {
        $created = $this->store($task, $actor, $source, $requester);
        $told = $this->tell($created, TaskCreatedEvent::EVENT_NAME);
        return new TaskCreated($created->taskUuid, $told ? TaskWriteOutcome::Done : TaskWriteOutcome::DoneListenerFailed);
    }

    /**
     * Stores a new task, as insert() does, without telling listeners: the caller tells them once it
     * is committed. Returns the event to tell them with.
     *
     * @param ?string $source what it was opened for, when OpenEMR or a module opened it
     * @param ?TaskActor $requester who asked for it, when not the actor
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     * @throws SqlQueryException when the database refuses it, as for a source that has its task already
     */
    private function store(NewTask $task, ?TaskActor $actor, ?string $source, ?TaskActor $requester): TaskCreatedEvent
    {
        $requester ??= $actor;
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
            'requester_type' => $requester === null ? null : 'Practitioner',
            'requester_uuid' => $requester?->uuid,
            'authored_on' => $this->clock->now()->format(self::DB_FORMAT),
            'due_date' => $task->due?->format(self::DB_FORMAT),
            'recurrence' => $task->recurrence?->value,
            'recurrence_day' => self::seriesDay($task->recurrence, $task->recurrenceDay ?? self::dayOf($task->due)),
            'source' => $source,
        ], $task->patientId, $actor?->userId);
        return new TaskCreatedEvent($uuid, $task->patientId, $owner?->userId, $task->queue, $actor?->userId);
    }

    /**
     * The day of the month a series is due on, as stored (task.recurrence_day): only for a calendar-month
     * repeat, which goes back to it after a shorter month.
     */
    private static function seriesDay(?TaskRecurrence $recurrence, ?int $day): ?string
    {
        return $recurrence !== null && $recurrence->byMonths() && $day !== null ? (string)$day : null;
    }

    /** A no-due series' day: the day of the month it was closed on, for a series repeating by months. */
    private static function noDueDay(TaskRecurrence $recurrence, \DateTimeImmutable $closedAt): ?int
    {
        return $recurrence->byMonths() ? (int)$closedAt->format('j') : null;
    }

    /** The day of the month of a due date, or null for none. */
    private static function dayOf(?\DateTimeImmutable $due): ?int
    {
        return $due === null ? null : (int)$due->format('j');
    }

    /**
     * Whether this is the task a referral keeps for its recipient: who has it changes only from the
     * referral's Refer To, so the task list doesn't hand it on. An unowned task shaped like one
     * becomes one once it has an owner, so a change that would give it one ($takesOwner) is judged
     * by what it would make, and can't leave a task no one may work.
     */
    private function isReferralsOwn(TaskSummary $task, bool $takesOwner = false): bool
    {
        return ($task->ownerType !== null || $takesOwner) && $task->isReferralTask() && $task->focusUuid !== null && $this->list->isReferral($task->focusUuid);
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
        return $this->changed($task, $fields['status'] ?? $task->status->value, $actor)
            ? TaskWriteOutcome::Done
            : TaskWriteOutcome::DoneListenerFailed;
    }

    /** Tells listeners about a saved change: false when one of them failed. */
    private function changed(TaskSummary $task, string $newStatus, ?TaskActor $actor): bool
    {
        return $this->tell(
            new TaskChangedEvent($task->uuid, $task->patientId, $task->status->value, $newStatus, $actor?->userId),
            TaskChangedEvent::EVENT_NAME
        );
    }

    /** Whether a task closed in this status makes its next copy: done or cancelled, not a draft or a refusal. */
    private static function repeatsWhen(TaskStatus $status): bool
    {
        return $status === TaskStatus::Completed || $status === TaskStatus::Cancelled;
    }

    /**
     * Makes the next copy of a closed repeating task and takes the repeat off it, together, at the
     * version it has after closing. The copy is made from the task as committed at that version,
     * not as read before it closed, so a correction saved in between is in it; one saved after this
     * read moves the version on, the version-checked clear misses, and the copy is rolled back with
     * it, for the sweep to make from the task as it is then. The copy is keyed to the closed task
     * (task.source repeat:{uuid}), so it is made once. Listeners are told of the copy after the
     * commit; the outcome says whether one of them failed (nothing to tell when an earlier run made
     * the copy). Null when it isn't to be repeated now: it changed meanwhile, or another request
     * made the copy first.
     *
     * The repeat is taken off as $closedBy, whoever closed it, so the close stays theirs and not OpenEMR's.
     *
     * @throws \DomainException when the copy can't be made, as for a patient who is gone
     * @throws SqlQueryException when the database refuses the copy for another reason
     */
    private function repeat(string $uuid, int $version, ?TaskActor $actor, ?int $closedBy): ?TaskWriteOutcome
    {
        $closed = $this->list->task($uuid);
        if ($closed === null || $closed->version !== $version || $closed->recurrence === null || !self::repeatsWhen($closed->status)) {
            return null;
        }
        $source = self::REPEAT_PREFIX . $closed->uuid;
        // Made by an earlier run whose clear then failed: found, not made again.
        [$copy, $requester] = $this->list->taskForSource($source) === null ? $this->next($closed) : [null, null];
        try {
            $created = $this->tasks->atomically(function () use ($closed, $copy, $requester, $actor, $source, $closedBy, $version): ?TaskCreatedEvent {
                $created = $copy === null ? null : $this->store($copy, $actor, $source, $requester);
                if (!$this->tasks->update($closed->uuid, ['recurrence' => null], $closedBy, $version)) {
                    throw new TaskOvertakenException('The task changed before its repeat was handed on');
                }
                return $created;
            });
        } catch (TaskOvertakenException) {
            return null;
        } catch (SqlQueryException $e) {
            // Another request stored the copy first (task.source is unique); it takes the repeat off.
            if ($this->list->taskForSource($source) !== null) {
                return null;
            }
            throw $e;
        }
        if ($created === null || $this->tell($created, TaskCreatedEvent::EVENT_NAME)) {
            return TaskWriteOutcome::Done;
        }
        return TaskWriteOutcome::DoneListenerFailed;
    }

    /**
     * Inserts a task keyed by its source; when another request stored the same key first, the
     * unique task.source refuses this one, and the task already there is the answer. A task found
     * rather than made was told about when it was made, so its outcome is Done.
     *
     * @throws \DomainException when the patient, owner or queue named doesn't exist
     * @throws SqlQueryException when the database refuses it and no task holds the source
     */
    private function insertOnce(NewTask $task, ?TaskActor $actor, string $source, ?TaskActor $requester = null): TaskCreated
    {
        // Made by an earlier run that then failed to take the repeat off: found, not inserted again.
        $existing = $this->list->taskForSource($source);
        if ($existing !== null) {
            return new TaskCreated($existing, TaskWriteOutcome::Done);
        }
        try {
            return $this->insert($task, $actor, $source, $requester);
        } catch (SqlQueryException $e) {
            return new TaskCreated($this->list->taskForSource($source) ?? throw $e, TaskWriteOutcome::Done);
        }
    }

    /**
     * The next copy of a repeating task just closed: the same work for the same patient, person
     * and queue, due one interval on, keyed to the closed one so it is made once. A task made
     * through the API without a description isn't repeated.
     *
     * @return array{NewTask, ?TaskActor} the copy, and who it is asked for by
     * @throws \DomainException when the copy can't be made, as for a patient who is gone
     */
    private function next(TaskSummary $closed): array
    {
        if ($closed->recurrence === null) {
            throw new \DomainException('A task that does not repeat has no next copy');
        }
        if ($closed->description === null) {
            // An API client cleared it: there is nothing to copy, and the sweep says so in the log.
            throw new \DomainException('A repeating task without a description has nothing to copy');
        }
        if ($closed->isSubtask) {
            // Made part of another task (through the API) after it was set to repeat: a copy would
            // stand alone, outside the task it belongs to, so the series ends.
            throw new \DomainException('A task that is part of another is not repeated');
        }
        if (!$closed->isStaffTask()) {
            // Handed outside the practice, to the patient or an outside organization, through the
            // API: a copy with no owner would turn their task into staff work, so the series ends.
            throw new \DomainException('A repeating task owned outside the practice is not copied');
        }
        // The sweep's escalation describes this occurrence's lateness, not the series: the copy gets
        // the priority, queue and owner the task had before it, and keeps any a person set.
        $base = $this->list->beforeEscalation($closed->uuid);
        // An escalation from no priority at all started from Routine, as the sweep reads it.
        $priority = array_key_exists('priority', $base) ? (TaskPriority::tryFrom($base['priority'] ?? '') ?? TaskPriority::Routine) : $closed->priority;
        $queue = array_key_exists('queue', $base) ? $base['queue'] : $closed->queue;
        $ownerUserId = array_key_exists('ownerUserId', $base) ? $base['ownerUserId'] : $closed->ownerUserId;
        $owner = $ownerUserId === null ? null : $this->list->actor($ownerUserId);
        // Asked for by whoever asked for the series, so it stays in their "I asked for" and can go
        // back to them; the closer, when that person isn't a user here who signs in. The closer is
        // read from the close itself, so a copy the sweep makes later, with no one acting, still
        // goes back to them, and one edited since doesn't go to whoever edited it.
        $closing = $this->list->closing($closed->uuid);
        // When it was closed, read once, so the copy's due date and its series day agree on the day
        // even when there is no close to read and midnight passes between them.
        $closedAt = $closing->at ?? $this->clock->now();
        $requester = $closed->requesterUserId === null ? null : $this->list->actor($closed->requesterUserId);
        $requester ??= $closing?->byUserId === null ? null : $this->list->actor($closing->byUserId);
        return [new NewTask(
            $closed->description,
            $closed->patientId,
            $priority,
            $this->nextDueOf($closed, $closedAt) ?? throw new \DomainException('The next one would be due past the year 9999'),
            // Someone who has left can't be given the next one, nor can a queue since retired.
            $owner?->userId,
            $queue === null ? null : $this->activeQueue($queue),
            // The record it follows up on, such as a result, goes with it.
            $closed->focusType !== null && $closed->focusUuid !== null ? $closed->focusType : null,
            $closed->focusType !== null && $closed->focusUuid !== null ? $closed->focusUuid : null,
            recurrence: $closed->recurrence,
            // Worked out from the closed task, so a copy of a task from before the day was kept, or
            // one whose due date was moved, doesn't take the shortened day it lands on. A task with no
            // due date is on the day it was closed, as that day's number (April 30 is the 30th, not
            // month-end), not the copy's shortened one.
            recurrenceDay: $closed->due === null
                ? self::noDueDay($closed->recurrence, $closedAt)
                : $closed->recurrence->seriesDay($closed->due, $closed->recurrenceDay),
        ), $requester];
    }

    /**
     * When a repeating task's next copy is due, or null when it has no repeat or that day is past
     * what a datetime column holds (the year 9999), so the series ends there.
     */
    private function nextDueOf(TaskSummary $task, ?\DateTimeImmutable $closedAt = null): ?\DateTimeImmutable
    {
        if ($task->recurrence === null) {
            return null;
        }
        $now = $this->clock->now();
        // A task with no due date repeats from when it was closed, on that day of the month, so a copy
        // made later (by the sweep, or just after midnight) is due as one made at the close would be;
        // still never already overdue.
        $due = $task->due === null
            ? $task->recurrence->nextDue($closedAt ?? $now, $now, self::noDueDay($task->recurrence, $closedAt ?? $now))
            : $task->recurrence->nextDue($task->due, $now, $task->recurrence->seriesDay($task->due, $task->recurrenceDay));
        return (int)$due->format('Y') > 9999 ? null : $due;
    }

    /**
     * A stored queue id as Lists has it now, matched without case as the inbox's join matches it,
     * so a task in Lab still has its queue after Lab is renamed lab; null for a queue since retired.
     */
    private function activeQueue(string $queue): ?string
    {
        return $this->list->activeQueueId($queue);
    }

    /**
     * Tells listeners about a change already saved, and says whether they all took it. Each
     * listener runs on its own through FailOpenEventDispatch, so one that fails doesn't stop the
     * others or make the saved change look failed: the person would make it again, and a second
     * create would make a second task. The failure is logged, and the caller reports the change as
     * saved with a listener's failure (TaskWriteOutcome::DoneListenerFailed), so it is seen. A
     * listener's LogicException or \Error is a defect and propagates.
     *
     * @throws \LogicException when called inside a transaction, before the change has committed
     */
    private function tell(object $event, string $name): bool
    {
        return FailOpenEventDispatch::dispatch($this->dispatcher, $this->logger, $event, $name, ['component' => 'tasks']);
    }

    /** Text as the person typed it, trimmed, or null for none. */
    private static function text(?string $text): ?string
    {
        $text = $text === null ? '' : trim($text);
        return $text === '' ? null : $text;
    }
}
