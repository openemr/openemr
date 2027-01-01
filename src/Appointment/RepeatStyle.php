<?php

/**
 * How an appointment repeats, read from its pc_recurrtype.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

enum RepeatStyle
{
    /** A single appointment. */
    case None;

    /** Every nth day, week, month or year, or an nth weekday of the month (pc_recurrtype 1 or 2). */
    case Regular;

    /** Chosen days of every week (pc_recurrtype 3). */
    case DaysOfWeek;

    /**
     * @param mixed $recurrType pc_recurrtype as stored (an int, or a numeric string from the database)
     */
    public static function fromRecurrType(mixed $recurrType): self
    {
        $type = match (true) {
            is_int($recurrType) => $recurrType,
            is_string($recurrType) && ctype_digit($recurrType) => intval($recurrType),
            default => 0,
        };
        return match ($type) {
            1, 2 => self::Regular,
            3 => self::DaysOfWeek,
            default => self::None,
        };
    }
}
