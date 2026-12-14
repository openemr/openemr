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
     * The day of the month a series due on $due goes on with, given the day stored for it ($day,
     * task.recurrence_day): that day while the due date is on it, or on a short month's last day
     * short of it. Otherwise (none stored, as for a task from before the day was kept, or a due date
     * since moved off it, as an API change can) the due date's own day, or 31 for a month's last
     * day, so a series that was on the last day stays there. Null for a repeat by days or no due date.
     */
    public function seriesDay(?\DateTimeImmutable $due, ?int $day): ?int
    {
        if (!$this->byMonths() || $due === null) {
            return null;
        }
        $own = (int)$due->format('j');
        $monthEnd = $own === (int)$due->format('t');
        if ($day !== null && $day >= 1 && $day <= 31 && ($own === $day || ($monthEnd && $day > $own))) {
            return $day;
        }
        return $monthEnd ? 31 : $own;
    }

    /**
     * When the next copy is due: one interval after this one's due date, stepped on past now so a
     * task closed late isn't followed by one already overdue. A task with no due date repeats from now.
     *
     * Months are calendar months, so none is skipped: a day the target month doesn't have becomes its
     * last day (Jan 31 to Feb 28). With the series' own day ($day, task.recurrence_day), it goes back
     * to that day once a month has it (Jan 30, Feb 28, Mar 30). Without one, or when the due date
     * has since been moved off it, a due date on the last day of its month stays on the last day
     * (Feb 28 to Mar 31), so the series doesn't drift toward the start of the month.
     *
     * @param ?int $day the day of the month the series is due on, 1 to 31; only calendar-month repeats use it
     */
    public function nextDue(?\DateTimeImmutable $due, \DateTimeImmutable $now, ?int $day = null): \DateTimeImmutable
    {
        $from = $due ?? $now;
        // A due date long past (the form takes any date) is jumped to within an interval of now
        // rather than stepped through one repeat at a time; the loop then finds the first after now.
        for ($steps = $this->stepsBefore($from, $now);; $steps++) {
            $next = $this->after($from, $steps, $due === null ? null : $day);
            if ($next > $now) {
                return $next;
            }
        }
    }

    /**
     * A number of repeats from $from that still falls on or before $now, close to the last one that
     * does: at least 1, and at most a few short of the first repeat after $now.
     */
    private function stepsBefore(\DateTimeImmutable $from, \DateTimeImmutable $now): int
    {
        if ($from >= $now) {
            return 1;
        }
        $days = $from->diff($now)->days;
        $months = ((int)$now->format('Y') - (int)$from->format('Y')) * 12 + (int)$now->format('n') - (int)$from->format('n');
        $estimate = match ($this) {
            self::Daily => $days,
            self::Weekly => intdiv($days, 7),
            self::EveryTwoWeeks => intdiv($days, 14),
            self::Monthly => $months,
            self::Quarterly => intdiv($months, 3),
            self::Yearly => intdiv($months, 12),
        };
        // One short, so a daylight saving hour or a month-end clamp can't put the start past now.
        return max(1, $estimate - 1);
    }

    /** Whether it repeats by calendar months (monthly, quarterly, yearly), so a day of the month matters. */
    public function byMonths(): bool
    {
        return match ($this) {
            self::Daily, self::Weekly, self::EveryTwoWeeks => false,
            self::Monthly, self::Quarterly, self::Yearly => true,
        };
    }

    /** The date this many repeats after $from, on the series' own day when $from is still on it. */
    private function after(\DateTimeImmutable $from, int $steps, ?int $seriesDay): \DateTimeImmutable
    {
        // Each repeat is a number of days or of calendar months, never both.
        [$days, $months] = match ($this) {
            self::Daily => [1, 0],
            self::Weekly => [7, 0],
            self::EveryTwoWeeks => [14, 0],
            self::Monthly => [0, 1],
            self::Quarterly => [0, 3],
            self::Yearly => [0, 12],
        };
        if ($months === 0) {
            return $from->modify('+' . ($days * $steps) . ' days');
        }
        $index = (int)$from->format('Y') * 12 + (int)$from->format('n') - 1 + $months * $steps;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $lastDay = (int)$from->setDate($year, $month, 1)->format('t');
        $own = (int)$from->format('j');
        $monthEnd = $own === (int)$from->format('t');
        // Still on the series' day, or on a short month's last day short of it: the series' day.
        if ($seriesDay !== null && $seriesDay >= 1 && $seriesDay <= 31 && ($own === $seriesDay || ($monthEnd && $seriesDay > $own))) {
            return $from->setDate($year, $month, min($seriesDay, $lastDay));
        }
        $day = $monthEnd ? $lastDay : min($own, $lastDay);
        return $from->setDate($year, $month, $day);
    }
}
