<?php

/**
 * The ranges the Total Schedule's range menu offers, in its order: today, tomorrow and yesterday,
 * then the last day, 3 days, 7 days or month, each ending today. The value is what the template's
 * menu sends and marks as chosen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DateInterval;
use DateTimeImmutable;

enum ScheduleRangePreset: string
{
    case Today = 'today';
    case Tomorrow = 'tomorrow';
    case Yesterday = 'yesterday';
    case LastDay = 'last1d';
    case Last3Days = 'last3d';
    case Last7Days = 'last7d';
    case LastMonth = 'last1m';

    /**
     * The first and last date of the range for a day. A single day for today, tomorrow and
     * yesterday; the others end on it, and a month back is the day after the same date a month
     * earlier (or after that month's last day, when it is shorter).
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    public function range(DateTimeImmutable $today): array
    {
        $day = $today->setTime(0, 0);
        $oneDay = new DateInterval('P1D');
        return match ($this) {
            self::Today, self::LastDay => [$day, $day],
            self::Tomorrow => [$day->add($oneDay), $day->add($oneDay)],
            self::Yesterday => [$day->sub($oneDay), $day->sub($oneDay)],
            self::Last3Days => [$day->sub(new DateInterval('P2D')), $day],
            self::Last7Days => [$day->sub(new DateInterval('P6D')), $day],
            self::LastMonth => [self::monthBefore($day)->add($oneDay), $day],
        };
    }

    /**
     * The menu's choices that fit in a page, with their dates (Y-m-d).
     *
     * @return list<array{value: string, from: string, to: string}>
     */
    public static function choices(DateTimeImmutable $today, int $maxDays): array
    {
        $choices = [];
        foreach (self::cases() as $preset) {
            [$from, $to] = $preset->range($today);
            if ($from->diff($to)->days + 1 <= $maxDays) {
                $choices[] = ['value' => $preset->value, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
            }
        }
        return $choices;
    }

    /**
     * The same date a month earlier, or that month's last day when it has no such date
     * (March 31 → February 28), rather than PHP's overflow into the next month.
     */
    private static function monthBefore(DateTimeImmutable $date): DateTimeImmutable
    {
        $firstOfLastMonth = $date->modify('first day of last month');
        $day = min((int) $date->format('j'), (int) $firstOfLastMonth->format('t'));
        return $firstOfLastMonth->setDate((int) $firstOfLastMonth->format('Y'), (int) $firstOfLastMonth->format('n'), $day);
    }
}
