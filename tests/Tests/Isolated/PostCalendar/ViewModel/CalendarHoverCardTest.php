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
    /** The date the tests show their events on; the appointment's series starts a week earlier. */
    private const SHOWN = '2026-03-09';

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
            'aid' => '7',
            'facility_row' => ['id' => 3, 'name' => 'Main Clinic'],
            'eventDate' => '2026-03-02',
            'startTime' => '13:30:00',
            'duration' => '1800',
            'apptstatus' => '@',
            'hometext' => 'Bring &quot;list&quot; <b>&amp;</b> meds',
            'comment_raw' => 'Bring "list" <b>&</b> meds',
            'hover_room' => 'Room 2',
            'hover_followup' => '4 wks',
            'hover_phone_cell' => '555-0101',
            'hover_phone_home' => '',
            'recurrtype' => '0',
        ];
    }

    private static function shownDate(): string
    {
        return dateformat((new DateTimeImmutable('2026-03-09'))->getTimestamp(), true);
    }

    public function testAPatientAppointmentShowsItsDetailsAsPlainText(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(self::appointment(), self::SHOWN);

        $this->assertSame('patient', $card['kind']);
        $this->assertSame('Park, Sam', $card['heading']);
        $this->assertSame(12, $card['pid']);
        $this->assertSame(0, $card['gid']);
        $this->assertSame([
            'date' => self::shownDate(),
            'time' => '13:30–14:00',
            'provider' => 'Alex Rivera',
            'facility' => 'Main Clinic',
            'category' => 'Office Visit',
            'status' => '@ Arrived',
            'room' => 'Room 2',
            'born' => "03/04/1950\u{00A0}\u{00A0} (76 years old)",
            'address' => '1 Main St',
            'phoneCell' => '555-0101',
            'comment' => 'Bring "list" & meds',
            'followup' => '4 wks',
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
        $card = (new CalendarHoverCard(self::STATUSES, $twelveHour))->forEvent(self::appointment($changes), self::SHOWN);

        $this->assertSame($expected, $card['fields']['time'] ?? '');
    }

    public function testNoStatusAndAnUnknownStatus(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);

        $this->assertArrayNotHasKey('status', $cards->forEvent(self::appointment(['apptstatus' => '-']), self::SHOWN)['fields']);
        $this->assertSame('x', $cards->forEvent(self::appointment(['apptstatus' => 'x']), self::SHOWN)['fields']['status'] ?? null);
    }

    public function testARepeatingAppointmentSaysSo(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(self::appointment(['recurrtype' => '1']), self::SHOWN);

        $this->assertSame('Repeating appointment', $card['fields']['repeats'] ?? null);
    }

    public function testAGroupSessionShowsTheGroupNotAPatient(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['gid' => '5', 'group_name' => 'Tuesday Group', 'pid' => '0']),
            self::SHOWN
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
        $lunch = $cards->forEvent(['eid' => '70', 'catid' => '8', 'catname' => 'Lunch', 'title' => 'Lunch break', 'pid' => '0', 'startTime' => '12:00:00', 'duration' => '3600'], self::SHOWN);
        $closed = $cards->forEvent(['eid' => '71', 'catid' => '7', 'catname' => 'Closed', 'title' => 'Staff &amp; family', 'startTime' => '08:00:00'], self::SHOWN);

        $this->assertSame('event', $lunch['kind']);
        $this->assertSame('Lunch', $lunch['heading']);
        $this->assertSame(['date' => self::shownDate(), 'time' => '12:00–13:00'], $lunch['fields']);
        $this->assertSame('Staff & family', $closed['heading']);
    }

    public function testARepeatingAppointmentShowsTheDateItIsShownOn(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['recurrtype' => '1', 'eventDate' => '2026-03-02']),
            self::SHOWN
        );

        $this->assertSame(self::shownDate(), $card['fields']['date'] ?? null);
    }

    public function testABusyOnlyEventShowsNothingAboutItsPatient(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['busy_only' => true, 'title' => 'Busy', 'hometext' => 'I am busy']),
            self::SHOWN
        );

        $this->assertSame([
            'kind' => 'event',
            'heading' => 'Busy',
            'pid' => 0,
            'gid' => 0,
            'fields' => [
                'date' => self::shownDate(),
                'time' => '13:30–14:00',
                'provider' => 'Alex Rivera',
                'facility' => 'Main Clinic',
            ],
        ], $card);
    }

    public function testAVisitListPatientShowsItsListAndPlaceInsteadOfATime(): void
    {
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListPatient(
            self::appointment(['patient_name' => 'Hollis, Margaret', 'duration' => '0']),
            $entry,
            'Visit List 09:00–12:00',
            self::SHOWN
        );

        $this->assertSame('patient', $card['kind']);
        $this->assertSame('Hollis, Margaret', $card['heading']);
        $this->assertSame(541, $card['pid']);
        $this->assertSame('Visit List 09:00–12:00', $card['fields']['visitList'] ?? null);
        $this->assertSame('2', $card['fields']['order'] ?? null);
        $this->assertSame('1', $card['fields']['stop'] ?? null);
        $this->assertArrayNotHasKey('time', $card['fields']);
    }

    public function testABusyOnlyVisitListPatientShowsNothingAboutItsPatient(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);
        $busy = self::appointment(['busy_only' => true, 'title' => 'Busy', 'hometext' => 'I am busy']);
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);

        $this->assertSame(
            $cards->forEvent($busy, self::SHOWN),
            $cards->forVisitListPatient($busy, $entry, 'Visit List 09:00–12:00', self::SHOWN)
        );
    }

    public function testAVisitListPatientWithoutANumberOrStop(): void
    {
        $entry = new VisitListEntry(42, 542, 7, new DateTimeImmutable('2026-03-09 09:00'), null, null);
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListPatient(self::appointment(), $entry, 'List', self::SHOWN);

        $this->assertArrayNotHasKey('order', $card['fields']);
        $this->assertArrayNotHasKey('stop', $card['fields']);
    }

    public function testAVisitListBlockShowsItsRangeAndPatientCount(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListBlock(
            ['eid' => '40', 'provider_name' => 'Alex Rivera', 'pid' => '0', 'hometext' => ''],
            'Home Visits',
            '09:00–12:00',
            3,
            'not a date'
        );

        $this->assertSame([
            'kind' => 'block',
            'heading' => 'Home Visits',
            'pid' => 0,
            'gid' => 0,
            'fields' => ['time' => '09:00–12:00', 'provider' => 'Alex Rivera', 'patients' => '3'],
        ], $card);
    }

    public function testASingleVisitListBlockChangesItsDateTimeProviderAndFacility(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListBlock(
            [
                'eid' => '40', 'provider_name' => 'Alex Rivera', 'pid' => '0', 'hometext' => '', 'recurrtype' => '0',
                'startTime' => '09:00:00', 'aid' => '7', 'facility_row' => ['id' => '3'], 'catid' => '16', 'apptstatus' => '-',
            ],
            'Home Visits',
            '09:00–12:00',
            3,
            self::SHOWN
        );

        $this->assertSame(40, $card['reschedule']['eid'] ?? null);
        $this->assertSame(['time' => '09:00', 'provider' => '7', 'facility' => '3'], $card['change'] ?? null);
    }

    public function testARepeatingVisitListBlockIsChangedFromTheDialog(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListBlock(
            ['eid' => '40', 'provider_name' => 'Alex Rivera', 'pid' => '0', 'recurrtype' => '1', 'startTime' => '09:00:00'],
            'Home Visits',
            '09:00–12:00',
            3,
            self::SHOWN
        );

        $this->assertArrayNotHasKey('reschedule', $card);
        $this->assertArrayNotHasKey('change', $card);
    }

    public function testAPatientAppointmentOffersTheRescheduleDatesFromTheDateItIsShownOn(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(self::appointment(), self::SHOWN);

        $offer = $card['reschedule'] ?? null;
        $this->assertNotNull($offer);
        $this->assertSame(60, $offer['eid']);
        $this->assertSame('2026-03-09', $offer['from']);
        $this->assertSame(
            ['1 week' => '2026-03-16', '2 weeks' => '2026-03-23', '4 weeks' => '2026-04-06', '2 months' => '2026-05-09'],
            array_column($offer['options'], 'date', 'label')
        );
        $shortDate = oeFormatShortDate('2026-03-16');
        $this->assertIsString($shortDate);
        $this->assertSame('Mon ' . $shortDate, $offer['options'][0]['dateText']);
    }

    public function testAVisitListPatientOffersReschedule(): void
    {
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);
        $card = (new CalendarHoverCard(self::STATUSES, false))->forVisitListPatient(self::appointment(), $entry, 'List', self::SHOWN);

        $this->assertSame('2026-03-09', $card['reschedule']['from'] ?? null);
    }

    public function testAPatientAppointmentCarriesTheValuesItsLinesChangeFrom(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);

        $this->assertSame(
            ['time' => '13:30', 'provider' => '7', 'facility' => '3', 'category' => '9', 'status' => '@', 'comment' => 'Bring "list" <b>&</b> meds', 'followup' => '4 wks', 'duration' => '1800'],
            $cards->forEvent(self::appointment(), self::SHOWN)['change'] ?? null
        );
        $this->assertSame('', $cards->forEvent(self::appointment(['alldayevent' => '1']), self::SHOWN)['change']['time'] ?? null);
        $this->assertSame(
            ['order' => '2', 'stop' => '1', 'time' => '', 'provider' => '7', 'facility' => '3', 'category' => '9', 'status' => '@', 'comment' => 'Bring "list" <b>&</b> meds', 'followup' => '4 wks', 'duration' => '1800'],
            $cards->forVisitListPatient(self::appointment(), $entry, 'List', self::SHOWN)['change'] ?? null
        );
        // A patient the list hasn't numbered yet changes from no Order #.
        $unnumbered = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), null, null);
        $this->assertSame('', $cards->forVisitListPatient(self::appointment(), $unnumbered, 'List', self::SHOWN)['change']['order'] ?? null);
        $this->assertSame('', $cards->forVisitListPatient(self::appointment(), $unnumbered, 'List', self::SHOWN)['change']['stop'] ?? null);
        // Stored as 0, which the save reads as none too.
        $zero = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 0, 0);
        $this->assertSame('', $cards->forVisitListPatient(self::appointment(), $zero, 'List', self::SHOWN)['change']['order'] ?? null);
        $this->assertSame('', $cards->forVisitListPatient(self::appointment(), $zero, 'List', self::SHOWN)['change']['stop'] ?? null);
        $this->assertArrayNotHasKey('change', $cards->forEvent(self::appointment(['recurrtype' => '1']), self::SHOWN));
    }

    public function testAHiddenFollowUpIntervalIsNeitherShownNorOfferedToChange(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);
        $hidden = self::appointment(['hover_followup_hidden' => true]);
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);

        $event = $cards->forEvent($hidden, self::SHOWN);
        $this->assertArrayNotHasKey('followup', $event['fields']);
        $this->assertArrayNotHasKey('followup', $event['change'] ?? []);
        $this->assertSame('Bring "list" <b>&</b> meds', $event['change']['comment'] ?? null);

        $patient = $cards->forVisitListPatient($hidden, $entry, 'List', self::SHOWN);
        $this->assertArrayNotHasKey('followup', $patient['fields']);
        $this->assertArrayNotHasKey('followup', $patient['change'] ?? []);
    }

    public function testReasonsAreALineOnlyWhenTheyWereLoaded(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);
        $entry = new VisitListEntry(41, 541, 7, new DateTimeImmutable('2026-03-09 09:00'), 2, 1);

        $with = self::appointment(['hover_reason' => 'Fever; Cough']);
        foreach ([$cards->forEvent($with, self::SHOWN), $cards->forVisitListPatient($with, $entry, 'List', self::SHOWN)] as $card) {
            $this->assertSame('Fever; Cough', $card['fields']['reason'] ?? null);
            $this->assertSame('Fever; Cough', $card['change']['reason'] ?? null);
        }

        // None yet: nothing to show, but it can be given one.
        $none = $cards->forEvent(self::appointment(['hover_reason' => '']), self::SHOWN);
        $this->assertArrayNotHasKey('reason', $none['fields']);
        $this->assertSame('', $none['change']['reason'] ?? null);

        $off = $cards->forEvent(self::appointment(), self::SHOWN);
        $this->assertArrayNotHasKey('reason', $off['fields']);
        $this->assertArrayNotHasKey('reason', $off['change'] ?? []);
    }

    public function testOnlyASinglePatientAppointmentOffersReschedule(): void
    {
        $cards = new CalendarHoverCard(self::STATUSES, false);

        $this->assertArrayNotHasKey('reschedule', $cards->forEvent(self::appointment(['recurrtype' => '1']), self::SHOWN));
        $this->assertArrayNotHasKey('reschedule', $cards->forEvent(self::appointment(['gid' => '5', 'pid' => '0']), self::SHOWN));
        $this->assertArrayNotHasKey('reschedule', $cards->forEvent(self::appointment(['busy_only' => true]), self::SHOWN));
        $this->assertArrayNotHasKey('reschedule', $cards->forEvent(['eid' => '70', 'catid' => '8', 'pid' => '0'], self::SHOWN));
    }

    public function testADateOfBirthAsStoredIsFormatted(): void
    {
        $card = (new CalendarHoverCard(self::STATUSES, false))->forEvent(
            self::appointment(['patient_dob' => '1950-03-04', 'patient_age' => '']),
            self::SHOWN
        );

        $this->assertSame(oeFormatShortDate('1950-03-04'), $card['fields']['born'] ?? null);
    }
}
