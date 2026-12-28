<?php

/**
 * ScheduleCheck as the appointment dialog checks: a holiday or closed date (HolidayService),
 * then the provider's time as the dialog's "Find Available" check reads it
 * (find_appt_popup.php with cktime). A provider is in the office from an In Office event until
 * an Out of Office one; every other event of theirs takes its own time. The appointment must
 * start and end inside the calendar's hours, in the office, in time nobody else has.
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
use OpenEMR\Common\Calendar\ConfiguredScheduleHours;
use OpenEMR\Services\HolidayService;

final readonly class LegacyScheduleCheck implements ScheduleCheck
{
    /** The In Office category (openemr_postcalendar_categories). */
    private const IN_OFFICE = 2;

    /** The Out of Office category. */
    private const OUT_OF_OFFICE = 3;

    private const IN = 1;
    private const OUT = 2;
    private const TAKEN = 4;

    /**
     * @param int $interval  minutes between start times (calendar_interval)
     * @param int $dayStart  the calendar's first hour (schedule_start)
     * @param int $dayEnd    the hour it ends (schedule_end)
     */
    public function __construct(
        private HolidayService $holidays,
        private int $interval,
        private int $dayStart,
        private int $dayEnd,
    ) {
    }

    public function warning(RescheduleAppointment $appointment, DateTimeImmutable $date, string $startTime, int $providerId): ?ScheduleWarning
    {
        $ymd = $date->format('Y-m-d');
        // The date it is on already was asked about when it was put there.
        if ($ymd !== $appointment->date->format('Y-m-d') && $this->holidays->getHolidaysByDateRange($ymd, $ymd) !== []) {
            return ScheduleWarning::Holiday;
        }
        // The dialog checks no time for a Visit List patient (it has no slot of its own) or an
        // all-day appointment.
        if ($appointment->onVisitList || $appointment->allDay || $providerId <= 0) {
            return null;
        }
        return $this->slotWarning($appointment, $ymd, $startTime, $providerId);
    }

    /**
     * As the dialog tells them apart: out of the office (or outside the calendar's hours) at
     * any of its time, or else booked.
     */
    private function slotWarning(RescheduleAppointment $appointment, string $ymd, string $startTime, int $providerId): ?ScheduleWarning
    {
        $slotSeconds = max(1, $this->interval) * 60;
        $slotCount = intdiv(86400, $slotSeconds);
        $start = self::seconds($startTime);
        if ($start === null) {
            return ScheduleWarning::ProviderUnavailable;
        }
        $first = intdiv($start, $slotSeconds);
        // Every slot it touches, to the one its end falls in: a start between two slots reaches
        // one slot further than its length alone would.
        $length = max(1, intdiv($start + $appointment->duration + $slotSeconds - 1, $slotSeconds) - $first);
        if (!ConfiguredScheduleHours::containsSlot(mktime(0, 0, $start, 1, 1, 2000) ?: 0, $length, $slotSeconds, $this->dayStart, $this->dayEnd)) {
            return ScheduleWarning::ProviderUnavailable;
        }

        // The provider's other events that day, repeating ones included, as the dialog reads
        // them. Visit List patients take no time of their own (their block does).
        $events = fetchEvents(
            $ymd,
            $ymd,
            null,
            null,
            false,
            0,
            [(string) $providerId, (string) $appointment->eventId, $ymd, $ymd, $ymd, $ymd],
            'SELECT pc_eventDate, pc_endDate, pc_startTime, pc_duration, pc_recurrtype, pc_recurrspec, pc_alldayevent,'
            . ' pc_catid, pc_prefcatid FROM openemr_postcalendar_events'
            . ' WHERE pc_aid = ? AND pc_eid != ? AND pc_visit_list = 0'
            . ' AND ((pc_endDate >= ? AND pc_eventDate <= ?) OR (pc_endDate IS NULL AND pc_eventDate >= ? AND pc_eventDate <= ?))'
        );

        $slots = array_fill(0, $slotCount, 0);
        foreach ($events as $event) {
            if (!is_array($event) || self::text($event['pc_eventDate'] ?? null) !== $ymd) {
                continue;
            }
            $at = self::seconds(self::text($event['pc_startTime'] ?? null));
            if ($at === null) {
                continue;
            }
            $slot = intdiv($at, $slotSeconds);
            $category = self::number($event['pc_catid'] ?? null);
            if ($category === self::IN_OFFICE) {
                // An In Office event for another category counts as out of the office for this one.
                $preferred = self::number($event['pc_prefcatid'] ?? null);
                $slots[$slot] |= $preferred === 0 || $preferred === $appointment->categoryId ? self::IN : self::OUT;
                continue;
            }
            if ($category === self::OUT_OF_OFFICE) {
                $slots[$slot] |= self::OUT;
                continue;
            }
            $end = min($slotCount, max($slot + 1, intdiv($at + self::number($event['pc_duration'] ?? null) + $slotSeconds - 1, $slotSeconds)));
            for ($i = $slot; $i < $end; $i++) {
                $slots[$i] |= self::TAKEN;
            }
        }

        $inOffice = false;
        $away = [];
        for ($i = 0; $i < $slotCount; $i++) {
            if (($slots[$i] & self::IN) !== 0) {
                $inOffice = true;
            }
            if (($slots[$i] & self::OUT) !== 0) {
                $inOffice = false;
            }
            $away[$i] = !$inOffice;
        }

        $taken = false;
        for ($i = $first; $i < $first + $length; $i++) {
            if ($i >= $slotCount || $away[$i]) {
                return ScheduleWarning::ProviderUnavailable;
            }
            $taken = $taken || ($slots[$i] & self::TAKEN) !== 0;
        }
        return $taken ? ScheduleWarning::SlotTaken : null;
    }

    /**
     * Seconds since midnight of an H:i or H:i:s time, or null.
     */
    private static function seconds(string $time): ?int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $time, $m) !== 1) {
            return null;
        }
        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ($m[3] ?? 0);
    }

    private static function number(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
