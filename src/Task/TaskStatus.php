<?php

/**
 * Where a task stands: the FHIR R4 Task.status codes, as task.status stores them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskStatus: string
{
    case Draft = 'draft';
    case Requested = 'requested';
    case Received = 'received';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Ready = 'ready';
    case Cancelled = 'cancelled';
    case InProgress = 'in-progress';
    case OnHold = 'on-hold';
    case Failed = 'failed';
    case Completed = 'completed';
    case EnteredInError = 'entered-in-error';

    /**
     * Whether someone still has work to do on the task: it is waiting, taken, under way or on hold.
     * A draft isn't anyone's work yet, and the final statuses (FhirTaskWriteRules::FINAL_STATUSES) are done.
     */
    public function isOpen(): bool
    {
        return match ($this) {
            self::Requested, self::Received, self::Accepted, self::Ready, self::InProgress, self::OnHold => true,
            self::Draft, self::Rejected, self::Cancelled, self::Failed, self::Completed, self::EnteredInError => false,
        };
    }

    /**
     * The open statuses, as task.status stores them, for a query.
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        return array_values(array_map(
            static fn(self $status): string => $status->value,
            array_filter(self::cases(), static fn(self $status): bool => $status->isOpen())
        ));
    }

    /**
     * The statuses of work that is over: done, turned down, cancelled or failed. Not a draft, which
     * isn't work yet, nor a task entered in error.
     *
     * @return list<string>
     */
    public static function finishedValues(): array
    {
        return [self::Completed->value, self::Cancelled->value, self::Rejected->value, self::Failed->value];
    }
}
