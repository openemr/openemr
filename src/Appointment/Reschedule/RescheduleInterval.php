<?php

/**
 * RescheduleInterval
 *
 * The preset intervals the calendar's hover box offers for moving an appointment: R/S 1 week,
 * 2 weeks, 4 weeks and 2 months, counted from the date the appointment is on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use DateTimeImmutable;

enum RescheduleInterval
{
    case OneWeek;
    case TwoWeeks;
    case FourWeeks;
    case TwoMonths;

    /**
     * The date this interval after $from. Months keep the day of the month, or take the
     * month's last day when it is shorter (December 31 + 2 months is the end of February).
     */
    public function after(DateTimeImmutable $from): DateTimeImmutable
    {
        return match ($this) {
            self::OneWeek => $from->modify('+7 days'),
            self::TwoWeeks => $from->modify('+14 days'),
            self::FourWeeks => $from->modify('+28 days'),
            self::TwoMonths => self::addMonths($from, 2),
        };
    }

    /**
     * The menu label, untranslated.
     *
     * @return literal-string
     */
    public function label(): string
    {
        return match ($this) {
            self::OneWeek => 'R/S 1 week',
            self::TwoWeeks => 'R/S 2 weeks',
            self::FourWeeks => 'R/S 4 weeks',
            self::TwoMonths => 'R/S 2 months',
        };
    }

    private static function addMonths(DateTimeImmutable $from, int $months): DateTimeImmutable
    {
        $first = $from->modify('first day of this month')->modify('+' . $months . ' months');
        $day = min((int) $from->format('j'), (int) $first->format('t'));
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
    }
}
