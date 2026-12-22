<?php

/**
 * A time of day as a schedule shows it: "9:30 AM" in 12-hour form, "09:30" in 24-hour form
 * (Administration > Config > Calendar > Time Display Format).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DateTimeImmutable;

final class ScheduleTime
{
    public static function label(DateTimeImmutable $time, bool $twelveHourTime): string
    {
        return $time->format($twelveHourTime ? 'g:i A' : 'H:i');
    }
}
