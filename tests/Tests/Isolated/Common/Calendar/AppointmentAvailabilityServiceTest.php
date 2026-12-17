<?php

/**
 * Isolated unit tests for AppointmentAvailabilityService.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppointmentAvailabilityServiceTest extends TestCase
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
     * @return iterable<string, array{string, string, int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function computeSlotMetaProvider(): iterable
    {
        yield '30min 1 week' => ['2024-06-03', '2024-06-10', 1800, 336]; // 7 days * 48 slots
        yield '15min 1 day' => ['2024-06-03', '2024-06-04', 900, 96];
        yield '60min 3 days' => ['2024-06-03', '2024-06-06', 3600, 72];
    }

    #[DataProvider('computeSlotMetaProvider')]
    public function testComputeSlotMeta(
        string $fromDate,
        string $toDate,
        int $slotSecs,
        int $expectedSlotCount
    ): void {
        $previous = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);

            // Independent UTC expectation, computed here not read from the service.
            $expectedBase = intdiv((int) strtotime($fromDate . ' 00:00:00 UTC'), $slotSecs);
            $this->assertSame($expectedBase, $meta['slotBase']);
            $this->assertSame($expectedSlotCount, $meta['slotCount']);
            $this->assertSame(intdiv(86400, $slotSecs), $meta['slotsPerDay']);
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /**
     * @return iterable<string, array{string, string, int, int, AvailabilityVariant, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function buildBitmapProvider(): iterable
    {
        $slotSecs = 1800;
        $fromDate = '2024-06-03';
        $toDate = '2024-06-10';

        yield 'empty_events' => [
            $fromDate, $toDate, $slotSecs, 0,
            AvailabilityVariant::Staff,
            'empty',
        ];
        yield 'single_in_staff' => [
            $fromDate, $toDate, $slotSecs, 0,
            AvailabilityVariant::Staff,
            'single_in',
        ];
        yield 'single_out_staff' => [
            $fromDate, $toDate, $slotSecs, 0,
            AvailabilityVariant::Staff,
            'single_out',
        ];
        yield 'single_reserved_staff' => [
            $fromDate, $toDate, $slotSecs, 0,
            AvailabilityVariant::Staff,
            'single_reserved',
        ];
    }

    #[DataProvider('buildBitmapProvider')]
    /**
     * @param string $fromDate
     * @param string $toDate
     * @param int $slotSecs
     * @param int $requestedCatid
     * @param AvailabilityVariant $variant
     * @param string $caseName
     */
    public function testBuildBitmapBasic(
        string $fromDate,
        string $toDate,
        int $slotSecs,
        int $requestedCatid,
        AvailabilityVariant $variant,
        string $caseName
    ): void {
        // This test is more of a smoke test; detailed parity is in ParityTest
        $events = match ($caseName) {
            'empty' => [],
            'single_in' => [
                new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0),
            ],
            'single_out' => [
                new AvailabilityEvent(3, '2024-06-03', '10:00:00', 1800, 0),
            ],
            'single_reserved' => [
                new AvailabilityEvent(1, '2024-06-03', '11:00:00', 3600, 0),
            ],
            default => [],
        };

        $bitmap = AppointmentAvailabilityService::buildBitmap(
            $events, $fromDate, $toDate, $slotSecs, $requestedCatid, $variant
        );

        $this->assertGreaterThan(0, count($bitmap));
    }

    /**
     * @return iterable<string, array{string, int, int, int, int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function freeSlotStartsProvider(): iterable
    {
        // The provider runs before setUp() pins UTC; pin it here (and restore)
        // so computeSlotMeta uses a stable zone regardless of ambient timezone.
        $original = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $slotSecs = 1800;
            $fromDate = '2024-06-03';
            $toDate = '2024-06-10';
            $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);
            $slotBase = $meta['slotBase'];
            $slotCount = $meta['slotCount'];

            yield 'empty_bitmap_30min' => [
                'empty', $slotSecs, $slotBase, $slotCount, 1, 8, 17,
            ];
            yield 'in_out_bitmap_30min' => [
                'in_out', $slotSecs, $slotBase, $slotCount, 1, 8, 17,
            ];
            yield 'empty_bitmap_60min_duration' => [
                'empty', $slotSecs, $slotBase, $slotCount, 2, 8, 17,
            ];
            yield 'zero_duration' => [
                'empty', $slotSecs, $slotBase, $slotCount, 0, 8, 17,
            ];
            yield 'span_beyond_bitmap' => [
                'empty', $slotSecs, $slotBase, $slotCount, 1000, 8, 17,
            ];
        } finally {
            date_default_timezone_set($original);
        }
    }

    #[DataProvider('freeSlotStartsProvider')]
    /**
     * @param string $caseName
     * @param int $slotSecs
     * @param int $slotBase
     * @param int $slotCount
     * @param int $durationSlots
     * @param int $scheduleStartHour
     * @param int $scheduleEndHour
     */
    public function testFreeSlotStarts(
        string $caseName,
        int $slotSecs,
        int $slotBase,
        int $slotCount,
        int $durationSlots,
        int $scheduleStartHour,
        int $scheduleEndHour
    ): void {
        $fromDate = '2024-06-03';
        $toDate = '2024-06-10';
        $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);
        $slotCount = $meta['slotCount'];

        // Construct bitmap based on case name
        $bitmap = array_pad([], $slotCount, 0);
        if ($caseName === 'in_out') {
            $bitmap[18] = 1;  // IN at 09:00
            $bitmap[24] = 2;  // OUT at 12:00
            AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);
        }

        $freeStarts = AppointmentAvailabilityService::freeSlotStarts(
            $bitmap, $slotSecs, $slotBase, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
        );

        // Assert exact expected start timestamps in UTC (the pinned zone). A
        // base shift from an unpinned timezone changes these values and must fail.
        $expected = self::expectedFreeStartsUtc($caseName, $slotSecs, $durationSlots, $scheduleStartHour, $scheduleEndHour);
        $this->assertSame(
            $expected,
            $freeStarts,
            "Free slot starts mismatch for case: $caseName"
        );
    }

    /**
     * Expected free-slot starts in UTC for the fixed fixture dates (2024-06-03..09).
     *
     * Computed independently of $slotBase so that a base shift (ambient timezone)
     * changes the actual output but not this expectation, making the assertion fail.
     *
     * @return array<int>
     */
    private static function expectedFreeStartsUtc(
        string $caseName,
        int $slotSecs,
        int $durationSlots,
        int $scheduleStartHour,
        int $scheduleEndHour
    ): array {
        $original = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $expected = [];
            $slotDurationMin = (int) ($slotSecs / 60);
            $durMin = $durationSlots * $slotDurationMin;

            // Determine which days have free slots and which start minutes within each day.
            // empty cases: applyInOfficePass is NOT called, so all slots are 0 (free).
            //   All 7 days have free slots within schedule hours.
            // in_out case: applyInOfficePass IS called. Day 1 has IN at 09:00 (slot 18),
            //   OUT at 12:00 (slot 24). After the pass: slots before 09:00 reserved,
            //   slots 09:00-11:30 free, slots after 12:00 reserved. Days 2-7 have no
            //   IN event, so all slots are reserved (provider never in-office).
            $daysWithFreeSlots = range(0, 6);
            $freeStartMinutesPerDay = [];

            // Zero/negative duration: service returns [] — no free starts.
            if ($durMin <= 0) {
                $daysWithFreeSlots = [];
            } elseif ($caseName === 'in_out') {
                $daysWithFreeSlots = [0];
                $freeStartMinutesPerDay[0] = [];
                for (
                    $minute = 9 * 60;
                    $minute + $durMin <= 12 * 60;
                    $minute += $durMin
                ) {
                    $freeStartMinutesPerDay[0][] = $minute;
                }
            } else {
                foreach ($daysWithFreeSlots as $day) {
                    $freeStartMinutesPerDay[$day] = [];
                    for (
                        $minute = $scheduleStartHour * 60;
                        $minute + $durMin <= $scheduleEndHour * 60;
                        $minute += $durMin
                    ) {
                        $freeStartMinutesPerDay[$day][] = $minute;
                    }
                }
            }

            foreach ($daysWithFreeSlots as $day) {
                $dayStart = mktime(0, 0, 0, 6, 3 + $day, 2024);
                foreach ($freeStartMinutesPerDay[$day] ?? [] as $minute) {
                    $utime = $dayStart + $minute * 60;
                    $expected[] = $utime;
                }
            }

            return $expected;
        } finally {
            date_default_timezone_set($original);
        }
    }

    /**
     * @return iterable<string, array{string, int, string, int, int, int, int, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function isSlotAvailableProvider(): iterable
    {
        $slotSecs = 1800;
        $fromDate = '2024-06-03';
        $toDate = '2024-06-10';
        $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);
        $slotBase = $meta['slotBase'];
        $slotCount = $meta['slotCount'];

        $ckindex9am = (int) (strtotime('2024-06-03 09:00:00') / $slotSecs) - $slotBase;
        $ckindex12pm = (int) (strtotime('2024-06-03 12:00:00') / $slotSecs) - $slotBase;
        $ckindex2pm = (int) (strtotime('2024-06-03 14:00:00') / $slotSecs) - $slotBase;
        $ckindex7am = (int) (strtotime('2024-06-03 07:00:00') / $slotSecs) - $slotBase;
        $ckindex5pm = (int) (strtotime('2024-06-03 17:00:00') / $slotSecs) - $slotBase;

        yield 'available_in_slot' => [
            'available_in_slot', $slotSecs, '2024-06-03 09:00:00', $ckindex9am, $slotCount, 1, 8, 17, true,
        ];
        yield 'unavailable_out_slot' => [
            'unavailable_out_slot', $slotSecs, '2024-06-03 12:00:00', $ckindex12pm, $slotCount, 1, 8, 17, false,
        ];
        yield 'unavailable_not_in_office' => [
            'unavailable_not_in_office', $slotSecs, '2024-06-03 14:00:00', $ckindex2pm, $slotCount, 1, 8, 17, false,
        ];
        yield 'before_schedule_start' => [
            'before_schedule_start', $slotSecs, '2024-06-03 07:00:00', $ckindex7am, $slotCount, 1, 8, 17, false,
            // isSlotAvailable only checks bitmap/bounds; schedule-hour filtering
            // is done separately by the caller via ConfiguredScheduleHours.
        ];
        yield 'at_schedule_end_excluded' => [
            'at_schedule_end_excluded', $slotSecs, '2024-06-03 17:00:00', $ckindex5pm, $slotCount, 1, 8, 17, false,
            // Same: bitmap slot is free; schedule-hour filtering is caller-side.
        ];
        yield 'zero_duration' => [
            'zero_duration', $slotSecs, '2024-06-03 09:00:00', $ckindex9am, $slotCount, 0, 8, 17, false,
        ];
    }

    #[DataProvider('isSlotAvailableProvider')]
    /**
     * @param string $caseName
     * @param int $slotSecs
     * @param string $ckDateTime
     * @param int $ckindex
     * @param int $slotCount
     * @param int $durationSlots
     * @param int $scheduleStartHour
     * @param int $scheduleEndHour
     * @param bool $expected
     */
    public function testIsSlotAvailable(
        string $caseName,
        int $slotSecs,
        string $ckDateTime,
        int $ckindex,
        int $slotCount,
        int $durationSlots,
        int $scheduleStartHour,
        int $scheduleEndHour,
        bool $expected
    ): void {
        $fromDate = '2024-06-03';
        $toDate = '2024-06-10';
        $meta = AppointmentAvailabilityService::computeSlotMeta($fromDate, $toDate, $slotSecs);
        $slotBase = $meta['slotBase'];
        $slotCount = $meta['slotCount'];

        // Construct bitmap based on case name
        $bitmap = array_pad([], $slotCount, 0);
        if ($caseName !== 'before_schedule_start' && $caseName !== 'at_schedule_end_excluded') {
            $bitmap[18] = 1; // IN at 09:00
            $bitmap[24] = 2; // OUT at 12:00
            AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);
        }

        $result = AppointmentAvailabilityService::isSlotAvailable(
            $bitmap, $slotSecs, $slotBase, $ckindex, $slotCount, $durationSlots, $scheduleStartHour, $scheduleEndHour
        );

        $this->assertSame($expected, $result);
    }

    /**
     * Test the in-office pass correctly marks slots outside IN/OUT as reserved.
     */
    public function testApplyInOfficePass(): void
    {
        $slotSecs = 1800;
        $slotCount = 48; // 1 day

        // IN at 09:00 (slot 18), OUT at 12:00 (slot 24)
        $bitmap = array_pad([], $slotCount, 0);
        $bitmap[18] = 1;
        $bitmap[24] = 2;

        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);

        // Before 09:00: not in-office -> reserved (bit 4)
        for ($i = 0; $i < 18; ++$i) {
            $this->assertEquals(4, $bitmap[$i] & 4, "Slot $i should be reserved before IN");
        }

        // 09:00 to 11:30: in-office -> not reserved
        for ($i = 18; $i < 24; ++$i) {
            $this->assertEquals(0, $bitmap[$i] & 4, "Slot $i should NOT be reserved during in-office");
        }

        // 12:00 onwards: not in-office -> reserved
        for ($i = 24; $i < 48; ++$i) {
            $this->assertEquals(4, $bitmap[$i] & 4, "Slot $i should be reserved after OUT");
        }
    }

    /**
     * Test multi-day in-office pass resets at midnight.
     */
    public function testApplyInOfficePassMultiDay(): void
    {
        $slotSecs = 1800;
        $slotCount = 96; // 2 days

        // Day 1: IN at 09:00 (18), OUT at 12:00 (24)
        // Day 2: IN at 10:00 (66 = 48+18), no OUT
        $bitmap = array_pad([], $slotCount, 0);
        $bitmap[18] = 1;
        $bitmap[24] = 2;
        $bitmap[66] = 1; // Day 2 10:00

        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);

        // Day 1 before 09:00: reserved
        for ($i = 0; $i < 18; ++$i) {
            $this->assertEquals(4, $bitmap[$i] & 4);
        }
        // Day 1 09:00-11:30: not reserved
        for ($i = 18; $i < 24; ++$i) {
            $this->assertEquals(0, $bitmap[$i] & 4);
        }
        // Day 1 after 12:00: reserved
        for ($i = 24; $i < 48; ++$i) {
            $this->assertEquals(4, $bitmap[$i] & 4);
        }

        // Day 2 before 10:00: reserved (midnight reset)
        for ($i = 48; $i < 66; ++$i) {
            $this->assertEquals(4, $bitmap[$i] & 4, "Day 2 slot $i should be reserved before IN");
        }
        // Day 2 10:00 onwards: not reserved
        for ($i = 66; $i < 96; ++$i) {
            $this->assertEquals(0, $bitmap[$i] & 4, "Day 2 slot $i should NOT be reserved after IN");
        }
    }

    /**
     * Test AvailabilityEvent::fromFetchEventsRow creates correct object.
     */
    public function testAvailabilityEventFromFetchEventsRow(): void
    {
        $row = [
            'pc_catid' => '2',
            'pc_eventDate' => '2024-06-03',
            'pc_startTime' => '09:00:00',
            'pc_duration' => '1800',
            'pc_prefcatid' => '5',
        ];

        $event = AvailabilityEvent::fromFetchEventsRow($row);

        $this->assertSame(2, $event->catid);
        $this->assertSame('2024-06-03', $event->eventDate);
        $this->assertSame('09:00:00', $event->startTime);
        $this->assertSame(1800, $event->duration);
        $this->assertSame(5, $event->prefcatid);
    }

    /**
     * Test AvailabilityEvent::fromFetchEventsRow handles missing prefcatid.
     */
    public function testAvailabilityEventFromFetchEventsRowMissingPrefcatid(): void
    {
        $row = [
            'pc_catid' => '2',
            'pc_eventDate' => '2024-06-03',
            'pc_startTime' => '09:00:00',
            'pc_duration' => '1800',
            // pc_prefcatid missing
        ];

        $event = AvailabilityEvent::fromFetchEventsRow($row);

        $this->assertSame(0, $event->prefcatid);
    }

    /**
     * Test that applyInOfficePass only collects out-of-office indices (provider not in-office),
     * not slots merely occupied by appointments while the provider IS in-office.
     */
    public function testApplyInOfficePassCollectsOutOfOfficeOnly(): void
    {
        $slotSecs = 1800;
        $slotCount = 48; // 1 day

        // IN at 09:00 (slot 18), OUT at 12:00 (slot 24), reserved at 09:00 (same slot as IN)
        $bitmap = array_pad([], $slotCount, 0);
        $bitmap[18] = 1;   // IN at 09:00
        $bitmap[24] = 2;   // OUT at 12:00
        $bitmap[18] |= 4;  // Reserved at same slot → bitmap[18] = 5

        $outOfOffice = [];
        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount, $outOfOffice);

        $this->assertNotNull($outOfOffice);

        // Slot 18: provider IS in-office (bit 1 set) → NOT out-of-office, even though occupied
        $this->assertFalse(
            in_array(18, $outOfOffice, true),
            'Slot with IN + occupied must NOT be in outOfOffice (provider IS in-office)'
        );

        // Slots before 09:00: no IN event → out-of-office
        for ($i = 0; $i < 18; ++$i) {
            $this->assertContains($i, $outOfOffice, "Slot $i should be out-of-office before IN");
        }

        // Slots 09:00-11:30: IN → not out-of-office (even if occupied)
        for ($i = 18; $i < 24; ++$i) {
            $this->assertNotContains($i, $outOfOffice, "Slot $i should NOT be out-of-office during in-office");
        }

        // Slots after 12:00: OUT → provider not in-office → out-of-office
        for ($i = 24; $i < 48; ++$i) {
            $this->assertContains($i, $outOfOffice, "Slot $i should be out-of-office after OUT");
        }
    }

    /**
     * @return iterable<string, array{mixed, int|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function zeroPaddedCatidProvider(): iterable
    {
        yield 'zero-padded 05' => ['05', 5];
        yield 'zero-padded 007' => ['007', 7];
        yield 'no leading zero 5' => ['5', 5];
        yield 'all zeros 000' => ['000', null]; // truthy, integral 0 -> sentinel
        yield 'float zero 0.0' => ['0.0', null]; // truthy, integral 0 -> sentinel
        yield 'negative zero -0' => ['-0', null]; // truthy, integral 0 -> sentinel
        yield 'plain zero 0' => ['0', 0]; // falsy -> 0 (filtering off)
        yield 'empty string' => ['', 0]; // falsy -> 0 (filtering off)
        yield 'null' => [null, 0]; // falsy -> 0 (filtering off)
        yield 'float 5.0' => ['5.0', 5]; // integral float string -> 5
        yield 'float 5.5' => ['5.5', null]; // non-integral float string -> sentinel
        yield 'non-numeric abc' => ['abc', null]; // non-numeric -> sentinel
        yield 'big int beyond float precision' => ['9007199254740993', 9007199254740993];
    }

    /**
     * Test zero-padded category ID normalization via resolveRequestedCatid():
     * zero-padded decimal strings such as '05' behave as 5 (matching legacy
     * loose ==), without loosening ValidationUtils::validateInt itself.
     */
    #[DataProvider('zeroPaddedCatidProvider')]
    public function testZeroPaddedCatidNormalization(mixed $raw, ?int $expected): void
    {
        $this->assertSame($expected, AppointmentAvailabilityService::resolveRequestedCatid($raw));
    }

    /**
     * $prov must be keyed by SLOT INDEX, not list offset: cktime uses isset($prov[$j]).
     * Calls the production conversion the staff popup uses, so a regression there fails here.
     */
    public function testProvIsKeyedBySlotIndex(): void
    {
        $slotSecs = 1800;
        $slotCount = 48;
        $bitmap = array_pad([], $slotCount, 0);
        $bitmap[18] = 1 | 4; // IN at 09:00 AND occupied
        $bitmap[24] = 2;     // OUT at noon
        $outOfOffice = [];
        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount, $outOfOffice);
        $this->assertNotNull($outOfOffice);

        $prov = AppointmentAvailabilityService::providerUnavailableKeys($outOfOffice);

        // Occupied but in-office: must NOT be keyed, so cktime says "slot already used".
        $this->assertFalse(array_key_exists(18, $prov), 'Occupied in-office slot must not be a prov key');
        $this->assertTrue(array_key_exists(17, $prov), 'Slot before IN must be a prov key');
        $this->assertTrue(array_key_exists(24, $prov), 'Slot after OUT must be a prov key');

        // The trap: a plain list has offset 18 even though slot 18 is NOT out-of-office.
        $naive = $outOfOffice;
        $this->assertTrue(array_key_exists(18, $naive), 'List offsets collide with slot indices - keying is required');
    }

    /**
     * On a NON-DST range, no emitted start has a span that reaches the boundary slot.
     *
     * With 48 slots per day, normalizeWindow() clamps schedule_end to <= 24, so
     * containsSlot() requires minuteOfDay + durationMinutes <= 1440. A start k slots
     * before the boundary sits at minuteOfDay 1440 - k*slotMinutes, capping duration
     * at k slots, while reaching the boundary needs k+1. This does NOT hold on a DST
     * day: a 23-hour day has 46 slots, so slot count and wall-clock decouple and the
     * boundary becomes readable. Guards against widening the window past midnight or
     * dropping the clinic-hours gate on ordinary ranges.
     */
    public function testNoEmittedStartReadsTheBoundarySlot(): void
    {
        $slotSecs = 1800;
        $meta = AppointmentAvailabilityService::computeSlotMeta('2024-06-03', '2024-06-10', $slotSecs);
        $slotBase = $meta['slotBase'];
        $slotCount = $meta['slotCount'];

        // Whole range in office, nothing reserved.
        $bitmap = array_pad([], $slotCount + 1, 0);
        for ($i = 0; $i < $slotCount; ++$i) {
            $bitmap[$i] = 1;
        }
        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);

        foreach ([1, 2, 4, 8, 16, 32, 48] as $durationSlots) {
            $starts = AppointmentAvailabilityService::freeSlotStarts(
                $bitmap,
                $slotSecs,
                $slotBase,
                $slotCount,
                $durationSlots,
                0,
                24
            );
            $this->assertNotEmpty($starts, "duration {$durationSlots} must yield at least one start");
            foreach ($starts as $utime) {
                $i = intdiv($utime, $slotSecs) - $slotBase;
                $lastRead = $i + $durationSlots - 1;
                $this->assertLessThan(
                    $slotCount,
                    $lastRead,
                    "duration {$durationSlots}: start {$i} reads {$lastRead}, boundary is {$slotCount}"
                );
            }
        }
    }

    /**
     * The unresolved-category sentinel must never match a stored pc_prefcatid.
     * Legacy treated an unresolvable category as a mismatch, not as a match for -1.
     */
    public function testUnresolvedRequestNeverMatchesStoredPreference(): void
    {
        $stored = -1;
        $unresolved = null;
        $events = [new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, $stored)];

        $staff = AppointmentAvailabilityService::buildBitmap(
            $events,
            '2024-06-03',
            '2024-06-04',
            1800,
            $unresolved,
            AvailabilityVariant::Staff
        );
        $this->assertSame(2, $staff[18] & 2, 'Sentinel must not match a stored sentinel preference (staff)');

        // Portal on an EMPTY slot marks IN regardless of preference - the preserved
        // divergence tracked in #16443. The sentinel guard is not observable here.
        $portalEmpty = AppointmentAvailabilityService::buildBitmap(
            $events,
            '2024-06-03',
            '2024-06-04',
            1800,
            $unresolved,
            AvailabilityVariant::Portal
        );
        $this->assertSame(1, $portalEmpty[18], 'Portal empty slot marks IN (preserved divergence)');

        // Portal on an OCCUPIED slot reaches the preference path: the sentinel must
        // mismatch, setting bit 2 and leaving bit 1 clear. Without the guard this
        // would be 4|1 = 5 instead of 4|2 = 6.
        $occupied = [
            new AvailabilityEvent(1, '2024-06-03', '09:00:00', 1800, 0),
            new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, $stored),
        ];
        $portalOccupied = AppointmentAvailabilityService::buildBitmap(
            $occupied,
            '2024-06-03',
            '2024-06-04',
            1800,
            $unresolved,
            AvailabilityVariant::Portal
        );
        $this->assertSame(2, $portalOccupied[18] & 2, 'Sentinel must mismatch on an occupied portal slot');
        $this->assertSame(0, $portalOccupied[18] & 1, 'Sentinel must not set the IN bit on an occupied portal slot');

        // A real category still matches its own preference, and preference 0 always matches.
        $match = AppointmentAvailabilityService::buildBitmap(
            [new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 7)],
            '2024-06-03',
            '2024-06-04',
            1800,
            7,
            AvailabilityVariant::Staff
        );
        $this->assertSame(1, $match[18] & 1, 'Real category must still match its preference');

        $zero = AppointmentAvailabilityService::buildBitmap(
            [new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, 0)],
            '2024-06-03',
            '2024-06-04',
            1800,
            $unresolved,
            AvailabilityVariant::Staff
        );
        $this->assertSame(1, $zero[18] & 1, 'Preference 0 must still match under the sentinel');
    }

    /**
     * On a spring-forward day the boundary slot IS reachable, and both helpers must
     * agree: the boundary is a valid last read, a span past it is not, and a start at
     * the boundary is not. The June fixtures cannot expose this (48 slots per day).
     */
    public function testHelpersAgreeOnBoundarySpanAcrossSpringForward(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $slotSecs = 1800;
            $meta = AppointmentAvailabilityService::computeSlotMeta('2024-03-10', '2024-03-11', $slotSecs);
            $slotBase = $meta['slotBase'];
            $slotCount = $meta['slotCount'];
            $this->assertSame(46, $slotCount, 'Spring-forward day has 46 half-hour slots');

            // In office from 00:30, nothing reserved, boundary left empty.
            $bitmap = array_pad([], $slotCount + 1, 0);
            for ($i = 1; $i < $slotCount; ++$i) {
                $bitmap[$i] = 1;
            }
            AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $slotCount);

            // Start 1 with 46 slots reads indices 1..46 - the boundary is the last read.
            $starts = AppointmentAvailabilityService::freeSlotStarts(
                $bitmap,
                $slotSecs,
                $slotBase,
                $slotCount,
                $slotCount,
                0,
                24
            );
            $this->assertContains(($slotBase + 1) * $slotSecs, $starts, 'freeSlotStarts accepts the boundary-reaching span');
            $this->assertTrue(
                AppointmentAvailabilityService::isSlotAvailable($bitmap, $slotSecs, $slotBase, 1, $slotCount, $slotCount, 0, 24),
                'isSlotAvailable must allow the boundary as the last read, matching freeSlotStarts'
            );

            // A span needing index 47 is still rejected.
            $this->assertFalse(
                AppointmentAvailabilityService::isSlotAvailable($bitmap, $slotSecs, $slotBase, 1, $slotCount, $slotCount + 1, 0, 24),
                'A span past the boundary must be rejected'
            );
            // A start at the boundary is still rejected.
            $this->assertFalse(
                AppointmentAvailabilityService::isSlotAvailable($bitmap, $slotSecs, $slotBase, $slotCount, $slotCount, 1, 0, 24),
                'A boundary start must be rejected'
            );
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /**
     * isSlotAvailable() must apply the supplied clinic-hours window, like staff cktime.
     * Without the gate it reports 07:00 and 17:00 available under an 08:00-17:00 window.
     */
    public function testIsSlotAvailableAppliesClinicHours(): void
    {
        $slotSecs = 1800;
        $meta = AppointmentAvailabilityService::computeSlotMeta('2024-06-03', '2024-06-04', $slotSecs);
        $events = [
            new AvailabilityEvent(2, '2024-06-03', '06:00:00', 1800, 0),
            new AvailabilityEvent(3, '2024-06-03', '18:00:00', 1800, 0),
        ];
        $bitmap = AppointmentAvailabilityService::buildBitmap(
            $events,
            '2024-06-03',
            '2024-06-04',
            $slotSecs,
            0,
            AvailabilityVariant::Staff
        );
        AppointmentAvailabilityService::applyInOfficePass($bitmap, $slotSecs, $meta['slotCount']);

        $at = static fn(string $h): int => (int) (strtotime('2024-06-03 ' . $h) / $slotSecs) - $meta['slotBase'];
        $call = static fn(int $i): bool => AppointmentAvailabilityService::isSlotAvailable($bitmap, $slotSecs, $meta['slotBase'], $i, $meta['slotCount'], 1, 8, 17);
        $this->assertFalse($call($at('07:00:00')), '07:00 is before the 08:00 window');
        $this->assertFalse($call($at('17:00:00')), '17:00 is at the exclusive window end');
        $this->assertTrue($call($at('09:00:00')), 'A free 09:00 slot must remain available');
    }

    /**
     * An explicit OUT at the boundary must be rejected by both helpers, while an
     * empty boundary stays readable. Uses a spring-forward day so the boundary is
     * reachable by an emitted start.
     */
    public function testBoundaryOutIsRejectedByBothHelpers(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $slotSecs = 1800;
            $meta = AppointmentAvailabilityService::computeSlotMeta('2024-03-10', '2024-03-11', $slotSecs);
            $slotBase = $meta['slotBase'];
            $slotCount = $meta['slotCount'];
            $this->assertSame(46, $slotCount, 'Spring-forward day has 46 half-hour slots');

            $in = new AvailabilityEvent(2, '2024-03-10', '00:30:00', 1800, 0);
            $outAtBoundary = new AvailabilityEvent(3, '2024-03-11', '00:00:00', 1800, 0);

            $withOut = AppointmentAvailabilityService::buildBitmap([$in, $outAtBoundary], '2024-03-10', '2024-03-11', $slotSecs, 0, AvailabilityVariant::Staff);
            AppointmentAvailabilityService::applyInOfficePass($withOut, $slotSecs, $slotCount);
            $this->assertSame(2, $withOut[$slotCount], 'Boundary holds a bare OUT bit');

            $starts = AppointmentAvailabilityService::freeSlotStarts($withOut, $slotSecs, $slotBase, $slotCount, $slotCount, 0, 24);
            $this->assertNotContains(($slotBase + 1) * $slotSecs, $starts, 'freeSlotStarts must reject a span touching a boundary OUT');
            $this->assertFalse(
                AppointmentAvailabilityService::isSlotAvailable($withOut, $slotSecs, $slotBase, 1, $slotCount, $slotCount, 0, 24),
                'isSlotAvailable must reject a span touching a boundary OUT'
            );

            // Control: an empty boundary stays readable.
            $noOut = AppointmentAvailabilityService::buildBitmap([$in], '2024-03-10', '2024-03-11', $slotSecs, 0, AvailabilityVariant::Staff);
            AppointmentAvailabilityService::applyInOfficePass($noOut, $slotSecs, $slotCount);
            $this->assertTrue(
                AppointmentAvailabilityService::isSlotAvailable($noOut, $slotSecs, $slotBase, 1, $slotCount, $slotCount, 0, 24),
                'An empty boundary must remain readable'
            );
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /**
     * A numeric -1 request is a REAL category and must match a stored -1 preference,
     * as legacy's loose == did. Only an unresolved request (null) mismatches.
     */
    public function testNumericMinusOneRequestMatchesStoredMinusOne(): void
    {
        $events = [new AvailabilityEvent(2, '2024-06-03', '09:00:00', 1800, -1)];
        $resolved = AppointmentAvailabilityService::buildBitmap(
            $events,
            '2024-06-03',
            '2024-06-04',
            1800,
            -1,
            AvailabilityVariant::Staff
        );
        $this->assertSame(1, $resolved[18] & 1, 'A numeric -1 request must match a stored -1 preference');

        $unresolved = AppointmentAvailabilityService::buildBitmap(
            $events,
            '2024-06-03',
            '2024-06-04',
            1800,
            null,
            AvailabilityVariant::Staff
        );
        $this->assertSame(2, $unresolved[18] & 2, 'An unresolved request must not match a stored -1');

        $this->assertSame(-1, AppointmentAvailabilityService::resolveRequestedCatid('-1'));
        $this->assertNull(AppointmentAvailabilityService::resolveRequestedCatid('abc'));
    }
}
