<?php

/**
 * CalendarSlot
 *
 * Where an appointment is on the calendar's day and week grids: a date, a start time and a
 * provider. A drag moves an appointment from one slot to another.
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
use DomainException;

final readonly class CalendarSlot
{
    /**
     * The longest length (seconds) a slot where an appointment goes can give it: 838:59:59, the
     * most a MySQL TIME holds. pc_endTime is the start plus the length, so only a midnight start
     * can have it all: endFits() says whether a start and a length go together. The length shown
     * where an appointment was is only compared, so it has no such limit.
     */
    public const LONGEST_DURATION = 3020399;

    /**
     * @param string $time     the start time as H:i, or '' for an appointment that has none of
     *                         its own (a Visit List patient, whose list sets it, or an all-day one)
     * @param ?int   $duration seconds: where an appointment was, the length the calendar showed
     *                         (null: not compared); where it goes, the length a Visit List
     *                         patient gets there, up to LONGEST_DURATION (null: its category's)
     */
    public function __construct(
        public DateTimeImmutable $date,
        public string $time,
        public int $providerId,
        public ?int $duration = null,
    ) {
        if ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            throw new DomainException('Calendar slot time must be H:i');
        }
        if ($providerId <= 0) {
            throw new DomainException('Calendar slot provider must be positive');
        }
        if ($duration !== null && $duration < 0) {
            throw new DomainException('Calendar slot duration must not be negative');
        }
    }

    /**
     * The date and time as one moment; the date's midnight when the slot has no time.
     */
    public function start(): DateTimeImmutable
    {
        if ($this->time === '') {
            return $this->date->setTime(0, 0);
        }
        [$hour, $minute] = explode(':', $this->time);
        return $this->date->setTime((int) $hour, (int) $minute);
    }

    /**
     * Whether an appointment starting here, $duration seconds long, has an end that can be
     * stored: pc_endTime counts on from the start's midnight, up to LONGEST_DURATION. Counted
     * from the time as it is stored, not start(), which a daylight saving change can move.
     */
    public function endFits(int $duration): bool
    {
        [$hour, $minute] = explode(':', $this->time === '' ? '00:00' : $this->time);
        return (int) $hour * 3600 + (int) $minute * 60 + $duration <= self::LONGEST_DURATION;
    }

    public function sameDate(DateTimeImmutable $date): bool
    {
        return $this->date->format('Y-m-d') === $date->format('Y-m-d');
    }
}
