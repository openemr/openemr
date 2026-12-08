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

    /**
     * When the next copy is due: one interval after this one's due date, stepped on past now so a
     * task closed late isn't followed by one already overdue. A task with no due date repeats from now.
     *
     * Months are calendar months, so none is skipped: a day the target month doesn't have becomes its
     * last day (Jan 31 to Feb 28), and a due date on the last day of its month stays on the last day
     * (Feb 28 to Mar 31), so the series doesn't drift toward the start of the month.
     */
    public function nextDue(?\DateTimeImmutable $due, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $from = $due ?? $now;
        for ($steps = 1;; $steps++) {
            $next = $this->after($from, $steps);
            if ($next > $now) {
                return $next;
            }
        }
    }

    /** The date this many repeats after $from. */
    private function after(\DateTimeImmutable $from, int $steps): \DateTimeImmutable
    {
        $months = match ($this) {
            self::Daily, self::Weekly, self::EveryTwoWeeks => 0,
            self::Monthly => 1,
            self::Quarterly => 3,
            self::Yearly => 12,
        };
        if ($months === 0) {
            $days = match ($this) {
                self::Daily => 1,
                self::Weekly => 7,
                default => 14,
            };
            return $from->modify('+' . ($days * $steps) . ' days');
        }
        $index = (int)$from->format('Y') * 12 + (int)$from->format('n') - 1 + $months * $steps;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $lastDay = (int)$from->setDate($year, $month, 1)->format('t');
        $day = (int)$from->format('j') === (int)$from->format('t') ? $lastDay : min((int)$from->format('j'), $lastDay);
        return $from->setDate($year, $month, $day);
    }
}
