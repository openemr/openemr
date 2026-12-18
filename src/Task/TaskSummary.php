<?php

/**
 * One task as the task list shows it: what to do, for whom, who has it, how soon, and where it stands.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskSummary
{
    /**
     * @param ?string $description  Task.description; null for a task made through the API without one
     * @param ?string $code         Task.code's code, such as complete-questionnaire
     * @param ?int    $patientId    patient_data.pid
     * @param ?string $ownerType    the FHIR type of the owner: Practitioner for a user, or Organization, Patient...
     * @param ?int    $ownerUserId  users.id when the owner is a user here
     * @param ?string $ownerName    the owner's name, a user's or an organization's
     * @param ?string $queue        the task_queue option_id
     * @param ?string $queueTitle   that queue's title
     * @param ?string $focusType    what the task is about, by FHIR type
     * @param ?string $createdBy    the name of the user who made it
     * @param ?TaskRecurrence $recurrence how often the work repeats, or null for once
     * @param ?string $source       what OpenEMR or a module opened it for (task.source), such as result:12
     * @param ?int    $focusOrderId procedure_order.procedure_order_id, when it follows up on a result
     * @param bool    $focusIsReferral whether the focus is a referral (a transactions row), not a lab or imaging order
     * @param bool    $isSubtask    whether it is part of another task (FHIR Task.partOf)
     * @param ?\DateTimeImmutable $snoozedUntil when a snoozed task comes back to inboxes (Task.restriction.period.start)
     * @param ?int    $requesterUserId users.id of who asked for it, when that is a user here who signs in
     * @param ?string $requesterName  that user's name
     * @param ?int    $updatedBy    users.id of who last changed it (task.updated_by); null for an API client or OpenEMR
     * @param bool    $queueActive  whether its queue is still in use (not turned off or deleted in Lists)
     * @param ?int    $recurrenceDay the day of the month its series is due on (task.recurrence_day)
     */
    public function __construct(
        public string $uuid,
        public ?string $description,
        public ?string $code,
        public TaskStatus $status,
        public TaskPriority $priority,
        public ?\DateTimeImmutable $due,
        public ?int $patientId,
        public ?string $patientName,
        public ?string $patientPubpid,
        public ?string $ownerType,
        public ?int $ownerUserId,
        public ?string $ownerName,
        public ?string $queue,
        public ?string $queueTitle,
        public ?string $focusType,
        public ?string $focusUuid,
        public ?string $createdBy,
        public ?\DateTimeImmutable $authoredOn,
        public ?string $statusReason,
        public int $version,
        public ?TaskRecurrence $recurrence = null,
        public ?string $source = null,
        public ?int $focusOrderId = null,
        public bool $focusIsReferral = false,
        public bool $isSubtask = false,
        public ?\DateTimeImmutable $snoozedUntil = null,
        public ?int $requesterUserId = null,
        public ?string $requesterName = null,
        public ?int $updatedBy = null,
        public bool $queueActive = true,
        public ?int $recurrenceDay = null,
    ) {
    }

    /** Whether the task is snoozed: out of inboxes until a time still to come. */
    public function isSnoozed(\DateTimeImmutable $now): bool
    {
        return $this->snoozedUntil !== null && $this->snoozedUntil > $now;
    }

    /**
     * Whether the task can go back to who asked for it: an open staff task that a user here asked
     * for and someone else now has, or that waits in a queue.
     */
    public function canReturnToRequester(): bool
    {
        return $this->status->isOpen() && $this->isStaffTask() && $this->mayReassign()
            && $this->requesterUserId !== null && $this->ownerUserId !== $this->requesterUserId;
    }

    /**
     * Whether a task someone has taken can be put back in its queue for another member to take: not
     * into a retired queue, which assign() refuses (reassigning to an active one is still offered).
     */
    public function canPutBack(): bool
    {
        return $this->status->isOpen() && $this->ownerUserId !== null && $this->queue !== null && $this->queueActive
            && $this->mayReassign();
    }

    /** Whether the task is still open and its due time has passed. */
    public function isOverdue(\DateTimeImmutable $now): bool
    {
        return $this->status->isOpen() && $this->due !== null && $this->due < $now;
    }

    /**
     * Whether staff work this task from the task list: no one has it, or a user here does. A task
     * owned by an outside organization (a referral) or by the patient (a questionnaire to fill in)
     * is theirs to move along; the list shows it, and takes notes on it, but doesn't change its status.
     */
    public function isStaffTask(): bool
    {
        return $this->ownerType === null || $this->ownerUserId !== null;
    }

    /**
     * Whether the task has the shape of the one a referral (a ServiceRequest) keeps for its
     * recipient, whose owner changes only from the referral's Refer To. A lab order's task has the
     * same shape, so TaskList::isReferral() says which its focus is.
     */
    public function isReferralTask(): bool
    {
        return $this->code === 'fulfill' && $this->focusType === 'ServiceRequest' && $this->focusUuid !== null;
    }

    /**
     * Whether this is the task a referral keeps for its recipient, owned by them: its status moves
     * with the referral (its reply completes it), not from the task list. A task made part of it
     * through the API isn't one the reply completes, so it is worked here.
     */
    public function followsReferral(): bool
    {
        return $this->ownerType !== null && !$this->isSubtask && $this->isReferralTask() && $this->focusIsReferral;
    }

    /**
     * Whether the task can be handed to someone else from the list: not a task a referral's
     * recipient owns, or one made part of it, since the referral names who does the work; nor one
     * shaped like it with no owner yet, which an owner would make the referral's own.
     */
    public function mayReassign(): bool
    {
        return !($this->isReferralTask() && $this->focusIsReferral);
    }

    /**
     * What the person can do to the task from the list. A task shaped like a referral's own with no
     * owner yet isn't taken, started or resumed: each would give it an owner and make it the referral's.
     *
     * @return list<TaskAction>
     */
    public function actions(): array
    {
        if (!$this->isStaffTask() || $this->followsReferral()) {
            return [];
        }
        $actions = TaskAction::availableFor($this->status);
        if ($this->ownerType === null && !$this->isSubtask && $this->isReferralTask() && $this->focusIsReferral) {
            $actions = array_values(array_filter($actions, static fn(TaskAction $action): bool => !$action->takesOwner()));
        }
        return $actions;
    }
}
