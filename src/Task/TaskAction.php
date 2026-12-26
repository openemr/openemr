<?php

/**
 * What a person can do to a task from the task list, and the status each one moves it to.
 *
 * The moves keep to FHIR's Task state machine as FhirTaskWriteRules::transitionProblem() enforces
 * it: only open tasks are acted on, so a task never leaves a final status here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskAction: string
{
    /** Take the task on: it becomes the person's own if no one has it yet. */
    case Accept = 'accept';
    /** Begin the work. */
    case Start = 'start';
    /** Stop for now, saying why: waiting on a payer, the patient, a result. */
    case Hold = 'hold';
    /** Carry on after a hold. */
    case Resume = 'resume';
    /** The work is done. */
    case Complete = 'complete';
    /** The work won't be done, saying why. */
    case Cancel = 'cancel';

    /** The status the task moves to. */
    public function target(): TaskStatus
    {
        return match ($this) {
            self::Accept => TaskStatus::Accepted,
            self::Start, self::Resume => TaskStatus::InProgress,
            self::Hold => TaskStatus::OnHold,
            self::Complete => TaskStatus::Completed,
            self::Cancel => TaskStatus::Cancelled,
        };
    }

    /** Whether the action can be taken on a task in this status. */
    public function allowedFrom(TaskStatus $status): bool
    {
        if (!$status->isOpen()) {
            return false;
        }
        return match ($this) {
            self::Accept => in_array($status, [TaskStatus::Requested, TaskStatus::Received, TaskStatus::Ready], true),
            self::Start => in_array($status, [TaskStatus::Requested, TaskStatus::Received, TaskStatus::Ready, TaskStatus::Accepted], true),
            self::Hold => $status !== TaskStatus::OnHold,
            self::Resume => $status === TaskStatus::OnHold,
            self::Complete, self::Cancel => true,
        };
    }

    /** Whether the person has to say why: a hold or a cancellation without a reason leaves the next person guessing. */
    public function needsReason(): bool
    {
        return match ($this) {
            self::Hold, self::Cancel => true,
            self::Accept, self::Start, self::Resume, self::Complete => false,
        };
    }

    /**
     * Whether the action gives an unowned task an owner: taking or starting it, or resuming one no
     * one has, which would otherwise sit in progress with no one to take it.
     */
    public function takesOwner(): bool
    {
        return $this->claims() || $this === self::Resume;
    }

    /** Whether taking the action makes an unowned task the person's own. */
    public function claims(): bool
    {
        return match ($this) {
            self::Accept, self::Start => true,
            self::Hold, self::Resume, self::Complete, self::Cancel => false,
        };
    }

    /**
     * The actions open to a task in this status, in the order the list shows them.
     *
     * @return list<self>
     */
    public static function availableFor(TaskStatus $status): array
    {
        return array_values(array_filter(self::cases(), static fn(self $action): bool => $action->allowedFrom($status)));
    }
}
