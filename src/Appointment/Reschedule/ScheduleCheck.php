<?php

/**
 * ScheduleCheck
 *
 * Whether the calendar would ask before an appointment is put on a date, at a time, with a
 * provider: the checks the appointment dialog makes before it saves.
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

interface ScheduleCheck
{
    /**
     * Why the appointment should not go on $date at $startTime (H:i) with $providerId, or null
     * when nothing stands in the way. The appointment itself is not counted as booked.
     */
    public function warning(RescheduleAppointment $appointment, DateTimeImmutable $date, string $startTime, int $providerId): ?ScheduleWarning;
}
