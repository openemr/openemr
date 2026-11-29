<?php

/**
 * Isolated CalendarHoverCard Test
 *
 * The hover box of a calendar event: what each kind of event (patient appointment, group
 * session, other event, Visit List patient and block) shows, as plain text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PostCalendar\ViewModel;

use DateTimeImmutable;
use OpenEMR\Appointment\VisitList\VisitListEntry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PostCalendar\ViewModel\CalendarHoverCard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('postcalendar')]
final class CalendarHoverCardTest extends TestCase
{
    private const STATUSES = [
        '@' => ['title' => '@ Arrived', 'color' => '#FF2414'],
        '-' => ['title' => '- None', 'color' => '#FEFDCF'],
    ];

    private bool $disableTranslation = false;

    protected function setUp(): void
    {
        // xl() returns its input, without a database, while translation is off.
        $this->disableTranslation = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->disableTranslation);
    }

    /**
     * A patient appointment as the calendar loads it, with the details CalendarHoverDetails adds.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function appointment(array $changes = []): array
    {
        return $changes + [
            'eid' => '60',
            'catid' => '9',
            'catname' => 'Office Visit',
            'pid' => '12',
            'patient_name' => 'Park, Sam',
            'patient_dob' => '03/04/1950',
            'patient_age' => '76',
            'patient_address' => '1 Main St, ',
            'provider_name' => 'Alex Rivera',
            'facility_row' => ['id' => 3, 'name' => 'Main Clinic'],
            'tooltip_date_prefix' => 'Monday, March 9, 2026',
            'startTime' => '13:30:00',
            'duration' => '1800',
            'apptstatus' => '@',
            'hometext' => 'Bring &quot;list&quot; <b>&amp;</b> meds',
            'hover_room' => 'Room 2',
            'hover_phone_cell' => '555-0101',
            'hover_phone_home' => '',
            'recurrtype' => '0',
        ];
    }

    public function testAPatientAppointmentShowsItsDetailsAsPlainText(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(self::appointment());

        $this->assertSame('patient', $card['kind']);
        $this->assertSame('Park, Sam', $card['heading']);
        $this->assertSame(12, $card['pid']);
        $this->assertSame(0, $card['gid']);
        $this->assertSame([
            'date' => 'Monday, March 9, 2026',
            'time' => '13:30–14:00',
            'provider' => 'Alex Rivera',
            'facility' => 'Main Clinic',
            'category' => 'Office Visit',
            'status' => '@ Arrived',
            'room' => 'Room 2',
            'born' => '03/04/1950 (76)',
            'phoneCell' => '555-0101',
            'address' => '1 Main St',
            'comment' => 'Bring "list" & meds',
        ], $card['fields']);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function timeProvider(): array
    {
        return [
            '24-hour' => [[], false, '13:30–14:00'],
            '12-hour' => [[], true, '1:30pm–2:00pm'],
            'no duration' => [['duration' => '0'], false, '13:30'],
            'all day' => [['alldayevent' => '1'], false, 'All day'],
            'unreadable start' => [['startTime' => 'noon'], false, ''],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('timeProvider')]
    public function testTheTimeIsTheStartAndEnd(array $changes, bool $twelveHour, string $expected): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, $twelveHour))->forEvent(self::appointment($changes));

        $this->assertSame($expected, $card['fields']['time'] ?? '');
    }

    public function testNoStatusAndAnUnknownStatus(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);

        $this->assertArrayNotHasKey('status', $cards->forEvent(self::appointment(['apptstatus' => '-']))['fields']);
        $this->assertSame('x', $cards->forEvent(self::appointment(['apptstatus' => 'x']))['fields']['status'] ?? null);
    }

    public function testARepeatingAppointmentSaysSo(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(self::appointment(['recurrtype' => '1']));

        $this->assertSame('Repeating appointment', $card['fields']['repeats'] ?? null);
    }

    public function testAGroupSessionShowsTheGroupNotAPatient(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['gid' => '5', 'group_name' => 'Tuesday Group', 'pid' => '0'])
        );

        $this->assertSame('group', $card['kind']);
        $this->assertSame('Tuesday Group', $card['heading']);
        $this->assertSame(0, $card['pid']);
        $this->assertSame(5, $card['gid']);
        $this->assertArrayNotHasKey('born', $card['fields']);
        $this->assertArrayNotHasKey('phoneCell', $card['fields']);
    }

    public function testAnEventWithoutAPatientIsHeadedByItsCategory(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);
        $lunch = $cards->forEvent(['eid' => '70', 'catid' => '8', 'catname' => 'Lunch', 'title' => 'Lunch break', 'pid' => '0', 'startTime' => '12:00:00', 'duration' => '3600']);
        $closed = $cards->forEvent(['eid' => '71', 'catid' => '7', 'catname' => 'Closed', 'title' => 'Staff meeting', 'startTime' => '08:00:00']);

        $this->assertSame('event', $lunch['kind']);
        $this->assertSame('Lunch', $lunch['heading']);
        $this->assertSame(['time' => '12:00–13:00'], $lunch['fields']);
        $this->assertSame('Staff meeting', $closed['heading']);
    }

    public function testTheDateComesFromTheEventDateWhenNotGiven(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['tooltip_date_prefix' => null, 'eventDate' => '2026-03-09'])
        );

        $this->assertStringContainsString('2026', $card['fields']['date'] ?? '');
    }

    public function testAVisitListPatientShowsItsListAndPlaceInsteadOfATime(): void
    {
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListPatient(
            self::appointment(['patient_name' => 'Hollis, Margaret', 'duration' => '0']),
            $entry,
            'Visit List 09:00–12:00'
        );

        $this->assertSame('patient', $card['kind']);
        $this->assertSame('Hollis, Margaret', $card['heading']);
        $this->assertSame(541, $card['pid']);
        $this->assertSame('Visit List 09:00–12:00', $card['fields']['visitList'] ?? null);
        $this->assertSame('2', $card['fields']['order'] ?? null);
        $this->assertSame('1', $card['fields']['stop'] ?? null);
        $this->assertArrayNotHasKey('time', $card['fields']);
    }

    public function testAVisitListPatientWithoutANumberOrStop(): void
    {
        $entry = new VisitListEntry(42, 542, 7, new DateTimeImmutable('2026-03-09 09:00'), null, null);
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListPatient(self::appointment(), $entry, 'List');

        $this->assertArrayNotHasKey('order', $card['fields']);
        $this->assertArrayNotHasKey('stop', $card['fields']);
    }

    public function testAVisitListBlockShowsItsRangeAndPatientCount(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListBlock(
            ['eid' => '40', 'provider_name' => 'Alex Rivera', 'pid' => '0', 'hometext' => '', 'eventDate' => 'not a date'],
            'Home Visits',
            '09:00–12:00',
            3
        );

        $this->assertSame([
            'kind' => 'block',
            'heading' => 'Home Visits',
            'pid' => 0,
            'gid' => 0,
            'fields' => ['time' => '09:00–12:00', 'provider' => 'Alex Rivera', 'patients' => '3'],
        ], $card);
    }

    public function testADateOfBirthAsStoredIsFormatted(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['patient_dob' => '1950-03-04', 'patient_age' => ''])
        );

        $this->assertSame(oeFormatShortDate('1950-03-04'), $card['fields']['born'] ?? null);
    }
}
