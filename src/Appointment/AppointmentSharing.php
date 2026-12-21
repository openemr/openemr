<?php

/**
 * AppointmentSharing
 *
 * Who sees an appointment's details (pc_sharing): private (0), only to its provider; public
 * (1); busy-only (2), others see the time as busy; global (3). The values are PostCalendar's
 * SHARING_* constants (interface/main/calendar/modules/PostCalendar/common.api.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use OpenEMR\Common\Database\QueryUtils;

final class AppointmentSharing
{
    /** What a new appointment is unless it replaces part of one: public. */
    public const PUBLIC = 1;

    /**
     * A stored or given pc_sharing as one of its four values; public when it is none of them
     * (not set, or not a number), as a new appointment is.
     */
    public static function of(mixed $sharing): int
    {
        return self::parse($sharing) ?? self::PUBLIC;
    }

    /**
     * Whether an appointment's text (comments, follow-up) is shared with everyone who sees it:
     * public or global, not private or busy-only (or unknown). Text from one that isn't must
     * not be copied into a row that is.
     */
    public static function isShared(mixed $sharing): bool
    {
        return in_array(self::parse($sharing), [1, 3], true);
    }

    /**
     * The stored appointment's sharing, so a copy of it (Create Duplicate) is shared as it is;
     * public when there is none (a new appointment).
     */
    public static function ofStored(int $eventId): int
    {
        return self::of(QueryUtils::fetchSingleValue(
            'SELECT pc_sharing FROM openemr_postcalendar_events WHERE pc_eid = ?',
            'pc_sharing',
            [$eventId]
        ));
    }

    /** One of the four values, or null when it is none of them. */
    private static function parse(mixed $sharing): ?int
    {
        if (is_string($sharing) && ctype_digit($sharing)) {
            $sharing = (int) $sharing;
        }
        return is_int($sharing) && in_array($sharing, [0, 1, 2, 3], true) ? $sharing : null;
    }
}
