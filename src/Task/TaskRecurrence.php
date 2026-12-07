<?php

/**
 * How often a task's work repeats. Closing a repeating task (done or cancelled) makes the next
 * one, due one interval later, so there is never more than one open copy. Stored in task.recurrence.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskRecurrence: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case EveryTwoWeeks = 'every-2-weeks';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    /** One repeat's length. */
    public function interval(): \DateInterval
    {
        return new \DateInterval(match ($this) {
            self::Daily => 'P1D',
            self::Weekly => 'P1W',
            self::EveryTwoWeeks => 'P2W',
            self::Monthly => 'P1M',
            self::Quarterly => 'P3M',
            self::Yearly => 'P1Y',
        });
    }

    /**
     * When the next copy is due: one interval after this one's due date, stepped on past now so a
     * task closed late isn't followed by one already overdue. A task with no due date repeats from now.
     */
    public function nextDue(?\DateTimeImmutable $due, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $next = ($due ?? $now)->add($this->interval());
        while ($next <= $now) {
            $next = $next->add($this->interval());
        }
        return $next;
    }
}
