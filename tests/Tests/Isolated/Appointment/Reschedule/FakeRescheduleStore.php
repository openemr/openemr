<?php

/**
 * A RescheduleStore holding at most one appointment, recording the moves asked of it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use DateTimeImmutable;
use OpenEMR\Appointment\AppointmentReason;
use OpenEMR\Appointment\Reschedule\CalendarSlot;
use OpenEMR\Appointment\Reschedule\ChangeField;
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;
use OpenEMR\Appointment\Reschedule\RescheduleStore;

final class FakeRescheduleStore implements RescheduleStore
{
    /** @var list<string> each move as "kind eid from>to", a change as "field eid expect>value" */
    public array $moves = [];

    /**
     * @param array<string, string> $listStarts the block start (H:i) by "provider Y-m-d H:i"
     *                                          of a patient's start, for listStart()
     */
    public function __construct(
        private readonly ?RescheduleAppointment $appointment,
        private readonly bool $moveSucceeds = true,
        public array $listStarts = [],
        public int $categoryDuration = 1800,
    ) {
    }

    public static function single(
        int $patientId = 12,
        int $groupId = 0,
        string $date = '2026-03-09',
        bool $repeats = false,
        bool $hasCopies = false,
        bool $onVisitList = false,
        bool $moveSucceeds = true,
        bool $allDay = false,
        bool $isBlock = false,
        bool $seen = false,
        ?int $sequence = null,
        ?int $stop = null,
        int $duration = 900,
        string $status = '-',
        bool $checkedIn = false,
    ): self {
        return new self(
            new RescheduleAppointment(
                60,
                $patientId,
                $groupId,
                new DateTimeImmutable($date),
                $repeats,
                $hasCopies,
                $onVisitList,
                startTime: '09:30',
                duration: $duration,
                allDay: $allDay,
                providerId: 7,
                facilityId: 3,
                categoryId: 5,
                status: $status,
                comment: 'Call first',
                isBlock: $isBlock,
                seen: $seen,
                sequence: $sequence,
                stop: $stop,
                followupInterval: '4 wks',
                checkedIn: $checkedIn,
                reason: new AppointmentReason('Fever; Cough', 'SNOMED-CT:386661006;SNOMED-CT:49727002'),
            ),
            $moveSucceeds
        );
    }

    public function find(int $eventId): ?RescheduleAppointment
    {
        return $this->appointment !== null && $eventId === $this->appointment->eventId ? $this->appointment : null;
    }

    public function moveDate(RescheduleAppointment $appointment, DateTimeImmutable $to): bool
    {
        $this->moves[] = sprintf('date %d %s>%s', $appointment->eventId, $appointment->date->format('Y-m-d'), $to->format('Y-m-d'));
        return $this->moveSucceeds;
    }

    public function change(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool
    {
        $this->moves[] = sprintf('%s %d %s>%s%s', $field->value, $appointment->eventId, $expect, $value, $appointment->onVisitList ? ' visitList' : '');
        return $this->moveSucceeds;
    }

    public function moveBlock(RescheduleAppointment $appointment, DateTimeImmutable $to): bool
    {
        $this->moves[] = sprintf('block %d %s>%s', $appointment->eventId, $appointment->date->format('Y-m-d'), $to->format('Y-m-d'));
        return $this->moveSucceeds;
    }

    public function changeBlock(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool
    {
        $this->moves[] = sprintf('block %s %d %s>%s', $field->value, $appointment->eventId, $expect, $value);
        return $this->moveSucceeds;
    }

    public function moveVisitListPatient(RescheduleAppointment $appointment, DateTimeImmutable $to): bool
    {
        $this->moves[] = sprintf('visitList %d %s>%s', $appointment->eventId, $appointment->date->format('Y-m-d'), $to->format('Y-m-d'));
        return $this->moveSucceeds;
    }

    public function moveTimed(RescheduleAppointment $appointment, CalendarSlot $to): bool
    {
        $this->moves[] = 'timed ' . $appointment->eventId . ' ' . self::slot($appointment) . '>' . self::to($to);
        return $this->moveSucceeds;
    }

    public function placeOnList(RescheduleAppointment $appointment, CalendarSlot $to, int $position): bool
    {
        $this->moves[] = 'list ' . $appointment->eventId . ' ' . self::slot($appointment) . '>' . self::to($to) . ' #' . $position;
        return $this->moveSucceeds;
    }

    public function takeOffList(RescheduleAppointment $appointment, CalendarSlot $to, int $duration): bool
    {
        $this->moves[] = 'offList ' . $appointment->eventId . ' ' . self::slot($appointment) . '>' . self::to($to) . ' ' . $duration . 's';
        return $this->moveSucceeds;
    }

    public function moveBlockTo(RescheduleAppointment $appointment, CalendarSlot $to): bool
    {
        $this->moves[] = 'blockTo ' . $appointment->eventId . ' ' . self::slot($appointment) . '>' . self::to($to);
        return $this->moveSucceeds;
    }

    public function listStart(int $providerId, DateTimeImmutable $start): ?string
    {
        return $this->listStarts[$providerId . ' ' . $start->format('Y-m-d H:i')] ?? null;
    }

    public function defaultDuration(int $categoryId): int
    {
        return $this->categoryDuration;
    }

    private static function slot(RescheduleAppointment $appointment): string
    {
        return $appointment->date->format('Y-m-d') . ' ' . $appointment->startTime . ' ' . $appointment->providerId;
    }

    private static function to(CalendarSlot $slot): string
    {
        return $slot->date->format('Y-m-d') . ' ' . $slot->time . ' ' . $slot->providerId;
    }
}
