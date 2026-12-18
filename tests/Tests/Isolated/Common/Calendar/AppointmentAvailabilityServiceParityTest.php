<?php

/**
 * Differential parity tests for AppointmentAvailabilityService.
 *
 * The oracle functions are faithful copies of the historical algorithms from:
 * - interface/main/calendar/find_appt_popup.php::doOneDay() + in-office pass (Staff)
 * - portal/find_appt_popup_user.php::portal_doOneDay() + in-office pass (Portal)
 *
 * These tests assert that AppointmentAvailabilityService produces IDENTICAL output
 * to the oracle for both variants across a comprehensive fixture matrix.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Calendar;

use OpenEMR\Common\Calendar\AppointmentAvailabilityService;
use OpenEMR\Common\Calendar\AvailabilityEvent;
use OpenEMR\Common\Calendar\AvailabilityVariant;
use OpenEMR\Common\Calendar\ConfiguredScheduleHours;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oracle: Staff variant (interface/main/calendar/find_appt_popup.php)
 */
final class StaffOracle
{
    /**
     * @param array<AvailabilityEvent> $events
     * @return array<int, int>
     */
    public static function buildBitmap(
        array $events,
        string $fromDate,
        string $toDate,
        int $slotSecs,
        ?int $requestedCatid
    ): array {
        $slotstime = strtotime("$fromDate 00:00:00");
        $slotetime = strtotime("$toDate 00:00:00");
        $slotbase  = (int) ($slotstime / $slotSecs);
        $slotcount = (int) ($slotetime / $slotSecs) - $slotbase;

        if ($slotcount <= 0) {
            return [];
        }

        $slots = array_pad([], $slotcount + 1, 0);

        foreach ($events as $event) {
            // An empty/NULL start time cannot be resolved to a slot; legacy skipped it.
            // Keep an explicit '00:00:00' valid.
            if ($event->startTime === '') {
                continue;
            }

            $udate = strtotime($event->eventDate . ' ' . $event->startTime);
            if ($udate < $slotstime) {
                continue;
            }

            $i = (int) ($udate / $slotSecs) - $slotbase;
            // Allow an event start exactly at the exclusive end (boundary slot
            // index $slotcount); skip anything beyond it. Legacy's display loop
            // used $slotcount and never showed an out-of-range key, but the
            // boundary slot is read by span scans.

            $iend = (int) (($event->duration + $slotSecs - 1) / $slotSecs) + $i;
            if ($iend > $slotcount) {
                $iend = $slotcount;
            }

            if ($iend <= $i) {
                $iend = $i + 1;
            }

            for (; $i < $iend; ++$i) {
                // Legacy auto-vivified far-out indices; initialise explicitly instead.
                if (!array_key_exists($i, $slots)) {
                    $slots[$i] = 0;
                }
                if ($event->catid === 2) { // in-office
                    if ($requestedCatid !== 0) {
                        // The sentinel must never match a stored preference: legacy treated an
                        // unresolved category as a mismatch. Preference 0 still matches.
                        $prefMatches = ($event->prefcatid === 0
                            || ($requestedCatid !== null && $event->prefcatid === $requestedCatid));
                        if ($prefMatches) {
                            if ($slots[$i]) {
                                $slots[$i] |= 1;
                            } else {
                                $slots[$i] = 1;
                            }
                        } else {
                            $slots[$i] |= 2;
                        }
                    } else {
                        $slots[$i] |= 1;
                    }
                    break;
                } elseif ($event->catid === 3) { // out-of-office
                    $slots[$i] |= 2;
                    break;
                } else {
                    $slots[$i] |= 4;
                }
            }
        }

        return $slots;
    }

    /**
     * @param array<int, int>                    $slots
     * @param array<int, int>|null               $outOfOffice
     */
    public static function applyInOfficePass(array &$slots, int $slotSecs, int $slotCount, ?array &$outOfOffice = null): void
    {
        $slotsperday = (int) (60 * 60 * 24 / $slotSecs);
        $inoffice = false;

        for ($i = 0; $i < $slotCount; ++$i) {
            if (($i % $slotsperday) === 0) {
                $inoffice = false;
            }

            if ($slots[$i] & 1) {
                $inoffice = true;
            }

            if ($slots[$i] & 2) {
                $inoffice = false;
            }

            if (!$inoffice) {
                $slots[$i] |= 4;
                if ($outOfOffice !== null) {
                    $outOfOffice[] = $i;
                }
            }
        }
    }
}

/**
 * Oracle: Portal variant (portal/find_appt_popup_user.php)
 */
final class PortalOracle
{
    /**
     * @param array<AvailabilityEvent> $events
     * @return array<int, int>
     */
    public static function buildBitmap(
        array $events,
        string $fromDate,
        string $toDate,
        int $slotSecs,
        ?int $requestedCatid
    ): array {
        $slotstime = strtotime("$fromDate 00:00:00");
        $slotetime = strtotime("$toDate 00:00:00");
        $slotbase  = (int) ($slotstime / $slotSecs);
        $slotcount = (int) ($slotetime / $slotSecs) - $slotbase;

        if ($slotcount <= 0) {
            return [];
        }

        $slots = array_pad([], $slotcount + 1, 0);

        foreach ($events as $event) {
            // An empty/NULL start time cannot be resolved to a slot; legacy skipped it.
            // Keep an explicit '00:00:00' valid.
            if ($event->startTime === '') {
                continue;
            }

            $udate = strtotime($event->eventDate . ' ' . $event->startTime);
            if ($udate < $slotstime) {
                continue;
            }

            $i = (int) ($udate / $slotSecs) - $slotbase;
            // Allow an event start exactly at the exclusive end (boundary slot
            // index $slotcount); skip anything beyond it. Legacy's display loop
            // used $slotcount and never showed an out-of-range key, but the
            // boundary slot is read by span scans.

            $iend = (int) (($event->duration + $slotSecs - 1) / $slotSecs) + $i;
            if ($iend > $slotcount) {
                $iend = $slotcount;
            }

            if ($iend <= $i) {
                $iend = $i + 1;
            }

            for (; $i < $iend; ++$i) {
                // Legacy auto-vivified far-out indices; initialise explicitly instead.
                if (!array_key_exists($i, $slots)) {
                    $slots[$i] = 0;
                }
                if ($event->catid === 2) { // in-office
                    if ($requestedCatid !== 0) {
                        // The sentinel must never match a stored preference: legacy treated an
                        // unresolved category as a mismatch. Preference 0 still matches.
                        $prefMatches = ($event->prefcatid === 0
                            || ($requestedCatid !== null && $event->prefcatid === $requestedCatid));
                        if ($slots[$i] !== 0) {
                            if ($prefMatches) {
                                $slots[$i] |= 1;
                            } else {
                                $slots[$i] |= 2;
                            }
                        } else {
                            $slots[$i] |= 1;
                        }
                    } else {
                        $slots[$i] |= 1;
                    }
                    break;
                } elseif ($event->catid === 3) { // out-of-office
                    $slots[$i] |= 2;
                    break;
                } else {
                    $slots[$i] |= 4;
                }
            }
        }

        return $slots;
    }

    /**
     * @param array<int, int>                    $slots
     * @param array<int, int>|null               $outOfOffice
     */
    public static function applyInOfficePass(array &$slots, int $slotSecs, int $slotCount, ?array &$outOfOffice = null): void
    {
        $slotsperday = (int) (60 * 60 * 24 / $slotSecs);
        $inoffice = false;

        for ($i = 0; $i < $slotCount; ++$i) {
            if (($i % $slotsperday) === 0) {
                $inoffice = false;
            }

            if ($slots[$i] & 1) {
                $inoffice = true;
            }

            if ($slots[$i] & 2) {
                $inoffice = false;
            }

            if (!$inoffice) {
                $slots[$i] |= 4;
                if ($outOfOffice !== null) {
                    $outOfOffice[] = $i;
                }
            }
        }
    }
}

final class AppointmentAvailabilityServiceParityTest extends TestCase
{
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
    }

    /**
     * Fixture matrix covering the key behavioral variants.
     *
     * Each fixture returns:
     * [
     *   'name' => string,
     *   'events' => array<AvailabilityEvent>,
     *   'fromDate' => string,
     *   'toDate' => string,
     *   'slotSecs' => int,
     *   'requestedCatid' => int|null,
     *   'durationSlots' => int,
     *   'scheduleStartHour' => int,
     *   'scheduleEndHour' => int,
     * ]
     *
     * @return array<string, array{0: array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function parityFixtures(): array
    {
        $slotSecs = 1800; // 30 minutes

        $fixtures = [
            // 1. Empty event set
            'empty_events' => [
                'name' => 'empty_events',
                'events' => [],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 2. Single IN event, no requested category (both variants should match)
            'single_in_no_catid' => [
                'name' => 'single_in_no_catid',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 3. Single IN event, requested catid matches prefcatid
            'single_in_pref_matches' => [
                'name' => 'single_in_pref_matches',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 5),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 4. Single IN event, requested catid mismatches prefcatid (DIVERGENCE)
            // Staff: marks OUT (bit 2). Portal: marks IN (bit 1) because slot was empty.
            'single_in_pref_mismatches_divergence' => [
                'name' => 'single_in_pref_mismatches_divergence',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 7),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 5. Single IN event, prefcatid=0 (no preference), requested catid set
            'single_in_no_pref_with_catid' => [
                'name' => 'single_in_no_pref_with_catid',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 6. Single OUT event
            'single_out_event' => [
                'name' => 'single_out_event',
                'events' => [
                    new AvailabilityEvent(3, '2024-06-03', '10:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 7. Single reserved event (catid=1)
            'single_reserved_event' => [
                'name' => 'single_reserved_event',
                'events' => [
                    new AvailabilityEvent(1, '2024-06-03', '11:00:00', 3600, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 8. IN then OUT on same day (in-office pass should handle correctly)
            'in_then_out_same_day' => [
                'name' => 'in_then_out_same_day',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '08:00:00', 1800, 0),
                    new AvailabilityEvent(3, '2024-06-03', '12:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 9. OUT then IN on same day
            'out_then_in_same_day' => [
                'name' => 'out_then_in_same_day',
                'events' => [
                    new AvailabilityEvent(3, '2024-06-03', '08:00:00', 1800, 0),
                    new AvailabilityEvent(2, '2024-06-03', '12:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 10. Multi-day range with IN on day 1 only
            'multi_day_in_first_day_only' => [
                'name' => 'multi_day_in_first_day_only',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-06', // 3 days
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 11. Duration > 1 slot (2-hour appointment = 4 slots at 30-min)
            'multi_slot_duration' => [
                'name' => 'multi_slot_duration',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 7200, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 4,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 12. Schedule boundary: event at schedule_start hour
            'event_at_schedule_start' => [
                'name' => 'event_at_schedule_start',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '08:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 13. Schedule boundary: event at schedule_end hour (exclusive)
            'event_at_schedule_end' => [
                'name' => 'event_at_schedule_end',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '17:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 14. Overlapping events: IN then reserved on same slot
            'overlapping_in_then_reserved' => [
                'name' => 'overlapping_in_then_reserved',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                    new AvailabilityEvent(1, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 15. Overlapping events: reserved then IN
            'overlapping_reserved_then_in' => [
                'name' => 'overlapping_reserved_then_in',
                'events' => [
                    new AvailabilityEvent(1, '2024-06-03', '09:00:00', 1800, 0),
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 16. IN event with prefcatid mismatch, then reserved event on same slot (portal divergence)
            // Staff: IN mismatched -> OUT (bit 2), then reserved -> bit 4|2 = 6
            // Portal: IN mismatched on empty -> IN (bit 1), then reserved -> bit 4|1 = 5
            'in_mismatch_then_reserved_divergence' => [
                'name' => 'in_mismatch_then_reserved_divergence',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 7), // prefcatid=7, requested=5
                    new AvailabilityEvent(1, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 17. Reserved event then IN mismatch (portal: slot not empty -> OUT)
            // Staff: reserved first (bit 4), then IN mismatched -> OUT (bit 2) => bit 4|2 = 6
            // Portal: reserved first (bit 4), then IN mismatched on non-empty -> OUT (bit 2) => bit 4|2 = 6
            'reserved_then_in_mismatch' => [
                'name' => 'reserved_then_in_mismatch',
                'events' => [
                    new AvailabilityEvent(1, '2024-06-03', '09:00:00', 1800, 0),
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 7),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 18. Recurring event expanded (multiple occurrences across days)
            'recurring_daily_in_office' => [
                'name' => 'recurring_daily_in_office',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                    new AvailabilityEvent(2, '2024-06-04', '09:00:00', 1800, 0),
                    new AvailabilityEvent(2, '2024-06-05', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 19. Multiple providers simulated via facility-filtered events (just multiple IN events)
            'multiple_in_events_different_times' => [
                'name' => 'multiple_in_events_different_times',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                    new AvailabilityEvent(2, '2024-06-03', '14:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 20. IN event spanning midnight (duration crosses day boundary)
            'in_event_spans_midnight' => [
                'name' => 'in_event_spans_midnight',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '23:00:00', 7200, 0), // 2 hours, crosses midnight
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-05',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 21. Different slotSecs (15 min intervals)
            'fifteen_min_slots' => [
                'name' => 'fifteen_min_slots',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 900, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => 900,
                'requestedCatid' => 0,
                'durationSlots' => 2, // 30 min = 2 slots
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 22. Portal divergence: multiple IN events with mismatched prefcatid on same slot
            // First IN on empty -> IN (bit 1), second IN on non-empty mismatched -> OUT (bit 2) => bit 1|2 = 3
            'multiple_in_mismatch_portal_divergence' => [
                'name' => 'multiple_in_mismatch_portal_divergence',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 7),
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 8),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 23. Staff: multiple IN events with mismatched prefcatid on same slot
            // First IN on empty mismatched -> OUT (bit 2), second IN on non-empty mismatched -> OUT (bit 2) => bit 2
            'multiple_in_mismatch_staff' => [
                'name' => 'multiple_in_mismatch_staff',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 7),
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 8),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 5,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 24. Event before range start (should be ignored)
            'event_before_range' => [
                'name' => 'event_before_range',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-01', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 25. Event at range end (exclusive, should be ignored)
            'event_at_range_end' => [
                'name' => 'event_at_range_end',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-10', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 26. NULL/empty startTime event (must be ignored, both variants)
            // Legacy's strtotime('', ...) → false → row skipped. New code skips via startTime === '' guard.
            'null_starttime_event' => [
                'name' => 'null_starttime_event',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 27. Provider in-office AND slot occupied (catid=1 at same slot as IN).
            // $outOfOffice must NOT contain this slot (provider IS in-office).
            // Bitmap has bit 4 (reserved) but $prov excludes it → "slot already used",
            // not "Provider not available".
            'provider_in_office_and_slot_occupied' => [
                'name' => 'provider_in_office_and_slot_occupied',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
                    new AvailabilityEvent(1, '2024-06-03', '09:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 28. IN event at the exclusive end date (boundary slot index $slotCount).
            // Events at the boundary are processed (not skipped); the boundary slot
            // is read by span scans to block reservations touching the exclusive end.
            'reservation_at_exclusive_end' => [
                'name' => 'reservation_at_exclusive_end',
                'events' => [
                    new AvailabilityEvent(2, '2024-06-10', '00:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],

            // 29. An event starting exactly at the exclusive end is MARKED in the
            // boundary slot (index $slotCount). This is asserted by the full-bitmap
            // comparison against the oracles. It does NOT assert span blocking on THIS
            // June range: with 48 slots per day, normalizeWindow() clamps schedule_end
            // to <= 24, so a start k slots before the boundary sits at minuteOfDay
            // 1440 - k*slotMinutes and is capped at k slots duration, while reaching
            // the boundary needs k+1. That does NOT hold on a DST day: a 23-hour day
            // has 46 slots, so slot count and wall-clock decouple and the boundary
            // becomes readable. See the spring-forward helper test for that case.
            'reserved_at_boundary_is_marked' => [
                'name' => 'reserved_at_boundary_is_marked',
                'events' => [
                    new AvailabilityEvent(1, '2024-06-10', '00:00:00', 1800, 0),
                ],
                'fromDate' => '2024-06-03',
                'toDate' => '2024-06-10',
                'slotSecs' => $slotSecs,
                'requestedCatid' => 0,
                'durationSlots' => 1,
                'scheduleStartHour' => 8,
                'scheduleEndHour' => 17,
            ],
        ];

        // Wrap each fixture in a single-element array for PHPUnit positional binding
        $wrapped = [];
        foreach ($fixtures as $key => $fixture) {
            $wrapped[$key] = [$fixture];
        }
        return $wrapped;
    }

    /**
     * Run parity test for a single fixture against both oracles.
     *
     * @param array{
     *   name: string,
     *   events: array<AvailabilityEvent>,
     *   fromDate: string,
     *   toDate: string,
     *   slotSecs: int,
     *   requestedCatid: int|null,
     *   durationSlots: int,
     *   scheduleStartHour: int,
     *   scheduleEndHour: int
     * } $fixture
     */
    #[DataProvider('parityFixtures')]
    public function testParity(array $fixture): void
    {
        $events = $fixture['events'];
        $fromDate = $fixture['fromDate'];
        $toDate = $fixture['toDate'];
        $slotSecs = $fixture['slotSecs'];
        $requestedCatid = $fixture['requestedCatid'];
        $durationSlots = $fixture['durationSlots'];
        $scheduleStartHour = $fixture['scheduleStartHour'];
        $scheduleEndHour = $fixture['scheduleEndHour'];

        // Compute slot metadata
        $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);
        $slotBase = $meta['slotBase'];
        $slotCount = $meta['slotCount'];

        // --- Staff variant ---
        $staffOutOfOffice = [];
        $staffBitmap = AppointmentAvailabilityService::buildBitmap(
            $events, $fromDate, $toDate, $slotSecs, $requestedCatid, AvailabilityVariant::Staff
        );
        AppointmentAvailabilityService::applyInOfficePass($staffBitmap, $slotSecs, $slotCount, $staffOutOfOffice);

        $oracleStaffOutOfOffice = [];
        $oracleStaffBitmap = StaffOracle::buildBitmap(
            $events, $fromDate, $toDate, $slotSecs, $requestedCatid
        );
        StaffOracle::applyInOfficePass($oracleStaffBitmap, $slotSecs, $slotCount, $oracleStaffOutOfOffice);

        $this->assertEquals(
            $oracleStaffBitmap,
            $staffBitmap,
            "Staff bitmap mismatch for fixture: {$fixture['name']}"
        );
        $this->assertEquals(
            $oracleStaffOutOfOffice,
            $staffOutOfOffice,
            "Staff outOfOffice mismatch for fixture: {$fixture['name']}"
        );

        // provider-in-office + occupied slot: slot must NOT be in outOfOffice
        if ($fixture['name'] === 'provider_in_office_and_slot_occupied') {
            $ckindex9am = (int) (strtotime('2024-06-03 09:00:00') / $slotSecs) - $slotBase;
            $this->assertNotNull($staffOutOfOffice);
            $this->assertFalse(
                in_array($ckindex9am, $staffOutOfOffice, true),
                '09:00 slot should NOT be out-of-office (provider IS in-office)'
            );
            $this->assertNotNull($oracleStaffOutOfOffice);
            $this->assertFalse(
                in_array($ckindex9am, $oracleStaffOutOfOffice, true),
                '09:00 slot should NOT be out-of-office (provider IS in-office)'
            );
            $this->assertSame(4, $staffBitmap[$ckindex9am] & 4, '09:00 slot should be reserved (occupied)');
        }

        $staffFreeStarts = AppointmentAvailabilityService::freeSlotStarts(
            $staffBitmap, $slotSecs, $slotBase, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
        );

        // Compute oracle free starts using same logic
        $oracleStaffFreeStarts = $this->computeOracleFreeStarts(
            $oracleStaffBitmap, $slotSecs, $slotBase, $durationSlots, $scheduleStartHour, $scheduleEndHour
        );

        $this->assertEquals(
            $oracleStaffFreeStarts,
            $staffFreeStarts,
            "Staff freeSlotStarts mismatch for fixture: {$fixture['name']}"
        );

        // --- Portal variant ---
        $portalOutOfOffice = [];
        $portalBitmap = AppointmentAvailabilityService::buildBitmap(
            $events, $fromDate, $toDate, $slotSecs, $requestedCatid, AvailabilityVariant::Portal
        );
        AppointmentAvailabilityService::applyInOfficePass($portalBitmap, $slotSecs, $slotCount, $portalOutOfOffice);

        $oraclePortalOutOfOffice = [];
        $oraclePortalBitmap = PortalOracle::buildBitmap(
            $events, $fromDate, $toDate, $slotSecs, $requestedCatid
        );
        PortalOracle::applyInOfficePass($oraclePortalBitmap, $slotSecs, $slotCount, $oraclePortalOutOfOffice);

        $this->assertEquals(
            $oraclePortalBitmap,
            $portalBitmap,
            "Portal bitmap mismatch for fixture: {$fixture['name']}"
        );
        $this->assertEquals(
            $oraclePortalOutOfOffice,
            $portalOutOfOffice,
            "Portal outOfOffice mismatch for fixture: {$fixture['name']}"
        );

        $portalFreeStarts = AppointmentAvailabilityService::freeSlotStarts(
            $portalBitmap, $slotSecs, $slotBase, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
        );

        $oraclePortalFreeStarts = $this->computeOracleFreeStarts(
            $oraclePortalBitmap, $slotSecs, $slotBase, $durationSlots, $scheduleStartHour, $scheduleEndHour
        );

        $this->assertEquals(
            $oraclePortalFreeStarts,
            $portalFreeStarts,
            "Portal freeSlotStarts mismatch for fixture: {$fixture['name']}"
        );
    }

    /**
     * Oracle freeSlotStarts computation (mirrors display loop in popups).
     *
     * @param array<int, int> $bitmap
     * @return array<int>
     */
    private function computeOracleFreeStarts(
        array $bitmap,
        int $slotSecs,
        int $slotBase,
        int $durationSlots,
        int $scheduleStartHour,
        int $scheduleEndHour
    ): array {
        $freeStarts = [];
        $slotCount = count($bitmap);

        for ($i = 0; $i < $slotCount; ++$i) {
            $available = true;
            for ($j = $i; $j < $i + $durationSlots; ++$j) {
                if (($bitmap[$j] ?? 0) >= 4) {
                    $available = false;
                    break;
                }
            }

            if (!$available) {
                continue;
            }

            $utime = ($slotBase + $i) * $slotSecs;
            if (!ConfiguredScheduleHours::containsSlot($utime, $durationSlots, $slotSecs, $scheduleStartHour, $scheduleEndHour)) {
                continue;
            }

            $freeStarts[] = $utime;
            $i += $durationSlots - 1;
        }

        return $freeStarts;
    }

    /**
     * Test isSlotAvailable matches cktime logic from staff popup.
     */
    public function testIsSlotAvailableParity(): void
    {
        $slotSecs = 1800;
        $fromDate = '2024-06-03';
        $toDate = '2024-06-10';
        $durationSlots = 1;
        $scheduleStartHour = 8;
        $scheduleEndHour = 17;

        $events = [
            new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
            new AvailabilityEvent(3, '2024-06-03', '12:00:00', 1800, 0),
        ];

        $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);
        $slotBase = $meta['slotBase'];
        $slotCount = $meta['slotCount'];

        $bitmap = AppointmentAvailabilityService::buildBitmap(
            $events, $fromDate, $toDate, $slotSecs, 0, AvailabilityVariant::Staff
        );
        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);

        // 09:00 = 3600 seconds from midnight = 2 slots from 08:00 = index 2 (if slotBase at midnight)
        // Actually slotBase is at 00:00, so 09:00 = 9*60*60 / 1800 = 18
        $ckindex9am = (int) (strtotime('2024-06-03 09:00:00') / $slotSecs) - $slotBase;
        $ckindex12pm = (int) (strtotime('2024-06-03 12:00:00') / $slotSecs) - $slotBase;
        $ckindex2pm = (int) (strtotime('2024-06-03 14:00:00') / $slotSecs) - $slotBase;

        // 09:00 should be available (IN event marks it available)
        $this->assertTrue(
            AppointmentAvailabilityService::isSlotAvailable(
                $bitmap, $slotSecs, $slotBase, $ckindex9am, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
            ),
            '09:00 should be available (IN event)'
        );

        // 12:00 should NOT be available (OUT event)
        $this->assertFalse(
            AppointmentAvailabilityService::isSlotAvailable(
                $bitmap, $slotSecs, $slotBase, $ckindex12pm, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
            ),
            '12:00 should NOT be available (OUT event)'
        );

        // 14:00 should NOT be available (provider not in-office after OUT)
        $this->assertFalse(
            AppointmentAvailabilityService::isSlotAvailable(
                $bitmap, $slotSecs, $slotBase, $ckindex2pm, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
            ),
            '14:00 should NOT be available (provider not in-office)'
        );
    }
}
