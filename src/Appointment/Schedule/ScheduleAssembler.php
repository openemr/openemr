<?php

/**
 * Puts a schedule together from what ScheduleLoader read: the calendar's events for the
 * providers and dates, their Visit Lists, and the patients' details and next appointments.
 * No database access, so the ordering is unit-testable.
 *
 * Each provider gets a day for every date in the range, empty or not. Only patient
 * appointments are listed: In, Out, Lunch and other events with no patient are left out, as
 * are therapy group appointments. A Visit List block is listed with its patients in Order #,
 * at its start time, after the timed appointments that start then (as on the Flow Board). A
 * Visit List patient no block claims is listed at its stored time, as the calendar shows it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DateInterval;
use DateTimeImmutable;
use OpenEMR\Appointment\VisitList\VisitList;
use OpenEMR\Appointment\VisitList\VisitListSchedule;

/**
 * @phpstan-type StatusInfo array{title: string, color: string}
 */
final readonly class ScheduleAssembler
{
    /**
     * @param array<int, string>                        $providers        provider names by ID, in the order to show them
     * @param list<array<mixed>>                        $events           fetchEvents() rows for those providers and dates,
     *                                                                    repeating events expanded to each date
     * @param array<int, SchedulePatient>               $patients         by pid
     * @param array<int, ScheduleNextAppointment>       $nextAppointments by pid
     * @param array<string, StatusInfo>                 $statuses         appointment statuses by code
     * @param callable(string): string                  $category         a category name as the user reads it
     * @param bool                                      $withComments     whether the user may see appointment comments
     *                                                                    (they may read demographics); else each comment is null
     */
    public function assemble(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        array $providers,
        array $events,
        VisitListSchedule $visitLists,
        array $patients,
        array $nextAppointments,
        array $statuses,
        callable $category,
        bool $withComments,
    ): ScheduleDataset {
        $titles = [];
        $appointments = [];
        foreach ($events as $event) {
            $eventId = self::positiveInt($event['pc_eid'] ?? null);
            $start = self::start($event);
            if ($eventId === null || $start === null) {
                continue;
            }
            $pid = self::positiveInt($event['pid'] ?? null);
            if ($pid === null) {
                $titles[$eventId . '|' . $start->format('Y-m-d')] = self::string($event['pc_title'] ?? null);
                continue;
            }
            $providerId = self::positiveInt($event['uprovider_id'] ?? null);
            $patient = $patients[$pid] ?? null;
            if ($providerId === null || $patient === null || self::positiveInt($event['pc_gid'] ?? null) !== null) {
                continue;
            }
            $statusCode = self::string($event['pc_apptstatus'] ?? null);
            $status = $statuses[$statusCode] ?? ['title' => $statusCode, 'color' => ''];
            // A repeating appointment keeps its event ID on every date.
            $appointments[$eventId . '|' . $start->format('Y-m-d')] = [
                'providerId' => $providerId,
                'appointment' => new ScheduleAppointment(
                    $eventId,
                    $start,
                    null,
                    $category(self::string($event['pc_catname'] ?? null)),
                    new ScheduleStatus($statusCode, $status['title'], $status['color']),
                    $withComments ? self::string($event['pc_hometext'] ?? null) : null,
                    $patient,
                    $nextAppointments[$pid] ?? null,
                ),
            ];
        }

        $providerDays = [];
        for ($date = $from; $date <= $to; $date = $date->add(new DateInterval('P1D'))) {
            foreach ($providers as $providerId => $providerName) {
                $providerDays[] = self::providerDay($date, $providerId, $providerName, $appointments, $visitLists, $titles);
            }
        }
        return new ScheduleDataset($from, $to, $providerDays);
    }

    /**
     * @param array<string, array{providerId: int, appointment: ScheduleAppointment}> $appointments by "event ID|Y-m-d"; those
     *        taken onto a Visit List of this day are removed
     * @param array<string, string> $titles block titles by "event ID|Y-m-d"
     */
    private static function providerDay(
        DateTimeImmutable $date,
        int $providerId,
        string $providerName,
        array &$appointments,
        VisitListSchedule $visitLists,
        array $titles,
    ): ScheduleProviderDay {
        $dateYmd = $date->format('Y-m-d');

        // [start, kind (0 timed, 1 Visit List), index, item], sorted on the first three.
        $rows = [];
        foreach ($visitLists->lists as $list) {
            if ($list->block->providerId !== $providerId || $list->block->date() !== $dateYmd) {
                continue;
            }
            $visitList = self::visitList($list, $appointments, $titles);
            $rows[] = [$visitList->start->format('H:i:s'), 1, count($rows), $visitList];
        }
        foreach ($appointments as $entry) {
            $appointment = $entry['appointment'];
            if ($entry['providerId'] === $providerId && $appointment->start->format('Y-m-d') === $dateYmd) {
                $rows[] = [$appointment->start->format('H:i:s'), 0, count($rows), $appointment];
            }
        }
        usort($rows, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return new ScheduleProviderDay(
            $date,
            $providerId,
            $providerName,
            array_map(static fn(array $row): ScheduleVisitList|ScheduleAppointment => $row[3], $rows)
        );
    }

    /**
     * The block with its patients in list order. Each patient found is taken out of
     * $appointments, so it isn't listed again as a timed appointment.
     *
     * @param array<string, array{providerId: int, appointment: ScheduleAppointment}> $appointments
     * @param array<string, string> $titles
     */
    private static function visitList(VisitList $list, array &$appointments, array $titles): ScheduleVisitList
    {
        $block = $list->block;
        $onList = [];
        foreach ($list->entries as $entry) {
            $key = $entry->eventId . '|' . $block->date();
            $found = $appointments[$key] ?? null;
            // An appointment moved to another provider between the two reads stays with the
            // provider the appointment read found it under.
            if ($found === null || $found['providerId'] !== $block->providerId) {
                continue;
            }
            unset($appointments[$key]);
            $appointment = $found['appointment'];
            $onList[] = new ScheduleAppointment(
                $appointment->eventId,
                $block->start,
                $entry->sequence,
                $appointment->category,
                $appointment->status,
                $appointment->comment,
                $appointment->patient,
                $appointment->nextAppointment,
            );
        }
        return new ScheduleVisitList(
            $block->eventId,
            $titles[$block->eventId . '|' . $block->date()] ?? '',
            $block->start,
            $block->end,
            $onList,
        );
    }

    /**
     * @param array<mixed> $event
     */
    private static function start(array $event): ?DateTimeImmutable
    {
        $date = self::string($event['pc_eventDate'] ?? null);
        $time = self::string($event['pc_startTime'] ?? null);
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $time);
        return $start === false ? null : $start;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        $number = (int) $value;
        return $number > 0 ? $number : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
