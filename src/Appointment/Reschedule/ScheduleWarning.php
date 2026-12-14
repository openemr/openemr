<?php

/**
 * ScheduleWarning
 *
 * Why the calendar would ask before an appointment is put on a date or time, as the appointment
 * dialog asks ("use it anyway?"): the box saves it only when told to anyway.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

enum ScheduleWarning
{
    /** The date is a holiday or a day the clinic is closed. */
    case Holiday;

    /** The provider isn't in the office then (no In Office event before it, or an Out of Office one). */
    case ProviderUnavailable;

    /** The provider is in the office, but the time is booked already. */
    case SlotTaken;

    public function result(): RescheduleResult
    {
        return match ($this) {
            self::Holiday => RescheduleResult::Holiday,
            self::ProviderUnavailable => RescheduleResult::ProviderUnavailable,
            self::SlotTaken => RescheduleResult::SlotTaken,
        };
    }
}
