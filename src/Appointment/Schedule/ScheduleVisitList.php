<?php

/**
 * A Visit List block on a schedule: its title and time window, and its patients in Order #.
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
 * @phpstan-import-type AppointmentData from ScheduleAppointment
 * @phpstan-type VisitListData array{
 *     eventId: int,
 *     title: string,
 *     start: string,
 *     end: string,
 *     startLabel: string,
 *     endLabel: string,
 *     appointments: list<AppointmentData>
 * }
 */
final readonly class ScheduleVisitList
{
    /**
     * @param int                       $eventId      pc_eid of the block
     * @param list<ScheduleAppointment> $appointments in Order #
     */
    public function __construct(
        public int $eventId,
        public string $title,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public array $appointments,
    ) {
    }

    /**
     * @return VisitListData
     */
    public function toArray(bool $twelveHourTime): array
    {
        return [
            'eventId' => $this->eventId,
            'title' => $this->title,
            'start' => $this->start->format('H:i'),
            'end' => $this->end->format('H:i'),
            'startLabel' => ScheduleTime::label($this->start, $twelveHourTime),
            'endLabel' => ScheduleTime::label($this->end, $twelveHourTime),
            'appointments' => array_map(
                static fn(ScheduleAppointment $appointment): array => $appointment->toArray($twelveHourTime),
                $this->appointments
            ),
        ];
    }
}
