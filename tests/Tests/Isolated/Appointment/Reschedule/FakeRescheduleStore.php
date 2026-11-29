<?php

/**
 * FakeRescheduleStore
 *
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
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;
use OpenEMR\Appointment\Reschedule\RescheduleStore;

final class FakeRescheduleStore implements RescheduleStore
{
    /** @var list<string> each move as "kind eid from>to stop" */
    public array $moves = [];

    public function __construct(
        private readonly ?RescheduleAppointment $appointment,
        private readonly bool $moveSucceeds = true,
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
    ): self {
        return new self(
            new RescheduleAppointment(60, $patientId, $groupId, new DateTimeImmutable($date), $repeats, $hasCopies, $onVisitList, 3),
            $moveSucceeds
        );
    }

    public function find(int $eventId): ?RescheduleAppointment
    {
        return $this->appointment !== null && $eventId === $this->appointment->eventId ? $this->appointment : null;
    }

    public function moveDate(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        $this->moves[] = sprintf('date %d %s>%s', $eventId, $from->format('Y-m-d'), $to->format('Y-m-d'));
        return $this->moveSucceeds;
    }

    public function moveVisitListPatient(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to, ?int $stop): bool
    {
        $this->moves[] = sprintf('visitList %d %s>%s stop %s', $eventId, $from->format('Y-m-d'), $to->format('Y-m-d'), $stop ?? '-');
        return $this->moveSucceeds;
    }
}
