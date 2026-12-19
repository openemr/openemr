<?php

/**
 * A patient's next appointment after the schedule's last date, with any provider.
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

/**
 * @phpstan-type NextAppointmentData array{date: string, time: string, timeLabel: string, provider: string}
 */
final readonly class ScheduleNextAppointment
{
    public function __construct(
        public DateTimeImmutable $start,
        public string $providerName,
    ) {
    }

    /**
     * @return NextAppointmentData
     */
    public function toArray(bool $twelveHourTime): array
    {
        return [
            'date' => $this->start->format('Y-m-d'),
            'time' => $this->start->format('H:i'),
            'timeLabel' => ScheduleTime::label($this->start, $twelveHourTime),
            'provider' => $this->providerName,
        ];
    }
}
