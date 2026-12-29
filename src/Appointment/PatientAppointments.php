<?php

/**
 * A patient's upcoming and past appointments, as the patient dashboard and the portal home
 * page list them. The two lists split at the present time, not at the present day: an
 * appointment earlier today moves from the upcoming list to the past one once it is over.
 *
 * Database access and the clock are injected, so the split is unit-testable without a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Gabriel Barbosa <https://github.com/gabebarbosa>
 * @copyright Copyright (c) 2026 Gabriel Barbosa <https://github.com/gabebarbosa>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\AppointmentService;
use Psr\Clock\ClockInterface;

final readonly class PatientAppointments
{
    /** How far back each search for past appointments goes before the next one. */
    private const SEARCH_WINDOW = '-26 weeks';

    /**
     * @param Closure(string, ?string, int, int): list<array<string, mixed>> $fetchAppointments
     *        a patient's appointments from one date to another (Y-m-d, null for no end), given the
     *        pid and the most dates to take from each repeating appointment (0 for all of them)
     * @param Closure(int, string): ?string $firstDate
     *        a patient's earliest appointment date up to a date (Y-m-d), or null when there is none
     */
    public function __construct(
        private Closure $fetchAppointments,
        private Closure $firstDate,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The lists as stored in the calendar, split at the site's current time.
     */
    public static function fromCalendar(): self
    {
        return new self(self::fetchFromCalendar(...), self::firstCalendarDate(...), ServiceContainer::getClock());
    }

    /**
     * The patient's next appointments that are not over yet, soonest first.
     *
     * @return list<array<string, mixed>>
     */
    public function upcoming(int $pid, int $limit): array
    {
        // Without a patient the calendar would return every patient's appointments.
        if ($pid < 1 || $limit < 1) {
            return [];
        }
        $now = $this->now();
        // A repeating appointment has at most one date today, so one more than the limit
        // still fills the list when that one is over.
        $appointments = ($this->fetchAppointments)(
            $now->format('Y-m-d'),
            null,
            $pid,
            $limit + 1
        );
        $upcoming = array_values(array_filter(
            $appointments,
            static fn(array $appointment): bool => !self::isOver($appointment, $now)
        ));
        usort($upcoming, static fn(array $a, array $b): int => self::startKey($a) <=> self::startKey($b));
        return array_slice($upcoming, 0, $limit);
    }

    /**
     * The patient's latest appointments that are over: oldest first, or newest day first with
     * each day's appointments in time order.
     *
     * @return list<array<string, mixed>>
     */
    public function past(int $pid, int $limit, bool $newestDayFirst = false): array
    {
        if ($pid < 1 || $limit < 1) {
            return [];
        }
        $now = $this->now();
        $first = ($this->firstDate)($pid, $now->format('Y-m-d'));
        if ($first === null) {
            return [];
        }

        $past = [];
        $to = $now;
        while ($to->format('Y-m-d') >= $first && count($past) < $limit) {
            $from = $to->modify(self::SEARCH_WINDOW);
            $found = ($this->fetchAppointments)($from->format('Y-m-d'), $to->format('Y-m-d'), $pid, 0);
            foreach ($found as $appointment) {
                if (self::isOver($appointment, $now)) {
                    $past[] = $appointment;
                }
            }
            $to = $from->modify('-1 day');
        }

        usort($past, static fn(array $a, array $b): int => self::startKey($a) <=> self::startKey($b));
        if (!$newestDayFirst) {
            return array_slice($past, -$limit);
        }
        usort($past, static fn(array $a, array $b): int => self::text($b, 'pc_eventDate') <=> self::text($a, 'pc_eventDate'));
        return array_slice($past, 0, $limit);
    }

    /**
     * Whether an appointment has ended. One that is under way is not over. An untimed patient
     * on a visit list has no end time, and so is not over before the day is.
     *
     * @param array<string, mixed> $appointment
     */
    private static function isOver(array $appointment, DateTimeImmutable $now): bool
    {
        $date = self::text($appointment, 'pc_eventDate');
        $today = $now->format('Y-m-d');
        if ($date !== $today) {
            return $date < $today;
        }
        if (self::number($appointment, 'pc_visit_list') === 1) {
            return false;
        }
        // The duration also covers an all day event and one that runs past midnight, where
        // the stored end time is empty or earlier than the start.
        $end = max(
            self::secondOfDay(self::text($appointment, 'pc_startTime')) + self::number($appointment, 'pc_duration'),
            self::secondOfDay(self::text($appointment, 'pc_endTime'))
        );
        return self::secondOfDay($now->format('H:i:s')) >= $end;
    }

    /**
     * What appointments are ordered by: date, start time, then category.
     *
     * @param array<string, mixed> $appointment
     * @return array{string, string, int}
     */
    private static function startKey(array $appointment): array
    {
        return [
            self::text($appointment, 'pc_eventDate'),
            self::text($appointment, 'pc_startTime'),
            self::number($appointment, 'pc_catid'),
        ];
    }

    private static function secondOfDay(string $time): int
    {
        $parts = array_map(intval(...), explode(':', $time));
        return $parts[0] * 3600 + ($parts[1] ?? 0) * 60 + ($parts[2] ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function number(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * The present time in the time zone the calendar's dates and times are in.
     */
    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function fetchFromCalendar(string $from, ?string $to, int $pid, int $perSeries): array
    {
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/appointments.inc.php';
        $appointments = [];
        foreach (fetchAppointments($from, $to, $pid, nextX: $perSeries) as $appointment) {
            if (is_array($appointment)) {
                $appointments[] = array_filter($appointment, is_string(...), ARRAY_FILTER_USE_KEY);
            }
        }
        return $appointments;
    }

    private static function firstCalendarDate(int $pid, string $upTo): ?string
    {
        $date = QueryUtils::fetchSingleValue(
            'SELECT MIN(pc_eventDate) AS first_date FROM openemr_postcalendar_events WHERE pc_pid = ? AND pc_eventDate <= ?',
            'first_date',
            [AppointmentService::calendarPid($pid), $upTo]
        );
        return is_string($date) ? $date : null;
    }
}
