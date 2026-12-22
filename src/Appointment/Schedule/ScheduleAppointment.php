<?php

/**
 * One patient appointment on a schedule. A Visit List patient has an Order # and no time of
 * its own; it is listed under its Visit List (ScheduleVisitList).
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
use DomainException;

/**
 * @phpstan-import-type PatientData from SchedulePatient
 * @phpstan-import-type NextAppointmentData from ScheduleNextAppointment
 * @phpstan-type AppointmentData array{
 *     eventId: int,
 *     date: string,
 *     time: string,
 *     timeLabel: string,
 *     order: ?int,
 *     category: string,
 *     status: array{code: string, title: string, color: string},
 *     comment: ?string,
 *     patient: PatientData,
 *     nextAppointment: ?NextAppointmentData
 * }
 */
final readonly class ScheduleAppointment
{
    /**
     * @param int               $eventId pc_eid of the appointment
     * @param DateTimeImmutable $start   the date and stored start time (a Visit List patient's
     *                                   is its block's start)
     * @param ?int              $order   the Order # when it is on a Visit List, else null
     * @param ?string           $comment the appointment comment, or null when the user may not
     *                                   see it (no demographics access)
     */
    public function __construct(
        public int $eventId,
        public DateTimeImmutable $start,
        public ?int $order,
        public string $category,
        public ScheduleStatus $status,
        public ?string $comment,
        public SchedulePatient $patient,
        public ?ScheduleNextAppointment $nextAppointment,
    ) {
        if ($eventId <= 0) {
            throw new DomainException('Schedule appointment event ID must be positive');
        }
    }

    /**
     * @return AppointmentData
     */
    public function toArray(bool $twelveHourTime): array
    {
        return [
            'eventId' => $this->eventId,
            'date' => $this->start->format('Y-m-d'),
            'time' => $this->start->format('H:i'),
            'timeLabel' => ScheduleTime::label($this->start, $twelveHourTime),
            'order' => $this->order,
            'category' => $this->category,
            'status' => $this->status->toArray(),
            'comment' => $this->comment,
            'patient' => $this->patient->toArray(),
            'nextAppointment' => $this->nextAppointment?->toArray($twelveHourTime),
        ];
    }
}
