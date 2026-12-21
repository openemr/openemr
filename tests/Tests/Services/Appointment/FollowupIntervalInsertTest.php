<?php

/**
 * Database test: InsertEvent() stores the follow-up interval posted by the appointment editor,
 * or the one a repeating appointment being split keeps (also on a payment check-in).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment;

use OpenEMR\Appointment\AppointmentSharing;
use OpenEMR\Appointment\FollowupInterval;
use OpenEMR\Appointment\RecurringCheckIn;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FollowupIntervalInsertTest extends TestCase
{
    private const TITLE = 'FollowupIntervalInsertTest';

    /** Every week from Monday 2026-12-14 until 2027-03-01, as the dialog saves a repeat. */
    private const WEEKLY = [
        'form_repeat' => '1',
        'recurrspec' => [
            'event_repeat_freq' => '1',
            'event_repeat_freq_type' => '1',
            'event_repeat_on_num' => '1',
            'event_repeat_on_day' => '0',
            'event_repeat_on_freq' => '0',
            'exdate' => '',
        ],
        'form_enddate' => '2027-03-01',
    ];

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/appointments.inc.php';
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM openemr_postcalendar_events WHERE pc_title = ?',
            [self::TITLE]
        );
        CurrentRequest::reset();
    }

    /**
     * @param array<string, string> $form
     */
    #[DataProvider('forms')]
    public function testStoresThePostedInterval(array $form, ?string $expected): void
    {
        $request = new HttpRestRequest([], $form);

        $this->assertSame($expected, $this->storedInterval(self::insert(['followup_interval' => FollowupInterval::posted($request->request)])));
    }

    public function testAnIntervalTheCallerLeftOutIsNotReadFromTheForm(): void
    {
        // InsertEvent() stores only what its caller passes, never the posted form.
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '4 wks']));
        $this->assertNull($this->storedInterval(self::insert([])));

        // The dialog passes null when Show Appointment Follow-up is off and nothing is stored;
        // what was posted anyway is neither saved nor, at this length, refused after a split began.
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => str_repeat('a', 65)]));

        $this->assertNull($this->storedInterval(self::insert(['followup_interval' => null])));
    }

    public function testASplitKeepsTheSeriesIntervalWhenTheFormHasNone(): void
    {
        $series = self::insert(['followup_interval' => '4 wks']);

        $noField = new HttpRestRequest([], ['form_action' => 'save']);
        $cleared = new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '']);
        $typed = new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '6 wks']);
        $this->assertSame('4 wks', FollowupInterval::kept($noField->request, $series));
        $this->assertSame('', FollowupInterval::kept($cleared->request, $series));
        $this->assertSame('6 wks', FollowupInterval::kept($typed->request, $series));

        CurrentRequest::set($noField);
        $split = self::insert(['followup_interval' => FollowupInterval::kept($noField->request, $series)]);
        $this->assertSame('4 wks', $this->storedInterval($split));

        CurrentRequest::set($cleared);
        $split = self::insert(['followup_interval' => FollowupInterval::kept($cleared->request, $series)]);
        $this->assertNull($this->storedInterval($split));
    }

    public function testADuplicateWithoutTheFieldKeepsItsSourceInterval(): void
    {
        $source = self::insert(['followup_interval' => '4 wks']);

        // The dialog has no field when Show Appointment Follow-up is off; the copy keeps the source's.
        $noField = new HttpRestRequest([], ['form_action' => 'duplicate']);
        CurrentRequest::set($noField);
        $copy = self::insert(['followup_interval' => FollowupInterval::kept($noField->request, $source)]);
        $this->assertSame('4 wks', $this->storedInterval($copy));

        // A blank field still clears it on the copy.
        $cleared = new HttpRestRequest([], ['form_action' => 'duplicate', 'form_followup_interval' => '']);
        CurrentRequest::set($cleared);
        $copy = self::insert(['followup_interval' => FollowupInterval::kept($cleared->request, $source)]);
        $this->assertNull($this->storedInterval($copy));
    }

    public function testASaveForAnotherPatientWithoutTheFieldDropsTheInterval(): void
    {
        $source = self::insert(['followup_interval' => '4 wks']);
        // Set the patient directly: InsertEvent() would also add a Flow Board row for one.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = 1 WHERE pc_eid = ?', [$source]);

        // A follow-up is about one patient: staff who can't see it don't copy or move it to another.
        $samePatient = new HttpRestRequest([], ['form_action' => 'duplicate', 'form_pid' => '1']);
        $otherPatient = new HttpRestRequest([], ['form_action' => 'duplicate', 'form_pid' => '2']);
        $typed = new HttpRestRequest([], ['form_action' => 'duplicate', 'form_pid' => '2', 'form_followup_interval' => '6 wks']);
        $this->assertSame('4 wks', FollowupInterval::kept($samePatient->request, $source));
        $this->assertSame('', FollowupInterval::kept($otherPatient->request, $source));
        $this->assertSame('6 wks', FollowupInterval::kept($typed->request, $source));
    }

    public function testASaveWithoutTheFieldDoesNotMakeAPrivateFollowUpPublic(): void
    {
        $noField = new HttpRestRequest([], ['form_action' => 'save']);
        $typed = new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '6 wks']);
        // The rows the dialog inserts are public, so a stored follow-up that wasn't is not copied.
        foreach ([0 => '', 1 => '4 wks', 2 => '', 3 => '4 wks'] as $sharing => $kept) {
            $source = self::insert(['followup_interval' => '4 wks']);
            QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_sharing = ? WHERE pc_eid = ?', [$sharing, $source]);
            $this->assertSame($kept, FollowupInterval::kept($noField->request, $source), "sharing $sharing");
            // A row that replaces part of it is shared as it is, so it keeps the follow-up.
            $this->assertSame('4 wks', FollowupInterval::kept($noField->request, $source, true), "sharing $sharing");
            // What staff type is theirs to save.
            $this->assertSame('6 wks', FollowupInterval::kept($typed->request, $source), "sharing $sharing");
        }
    }

    public function testARowThatReplacesPartOfAnAppointmentIsSharedAsItIs(): void
    {
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'save']));
        $private = self::insert(['sharing' => 0]);
        $busy = self::insert(['sharing' => '2']);
        $new = self::insert([]);
        $sharing = static fn(int $eventId): mixed => QueryUtils::fetchSingleValue('SELECT pc_sharing FROM openemr_postcalendar_events WHERE pc_eid = ?', 'pc_sharing', [$eventId]);
        $this->assertSame(0, AppointmentSharing::of($sharing($private)));
        $this->assertSame(2, AppointmentSharing::of($sharing($busy)));
        $this->assertSame(AppointmentSharing::PUBLIC, AppointmentSharing::of($sharing($new)));
    }

    public function testACopyIsInsertedSharedAsItsSourceAndARestrictedOneForItsAuthor(): void
    {
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'duplicate']));
        foreach ([0 => '7', 1 => null, 2 => '7', 3 => null] as $sharing => $author) {
            $source = self::insert([]);
            QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_sharing = ?, pc_informant = '7' WHERE pc_eid = ?", [$sharing, $source]);

            $read = FollowupInterval::stored($source);
            $this->assertNotNull($read);
            $copy = AppointmentSharing::copyFrom($read);
            $this->assertSame(['sharing' => $sharing, 'informant' => $author], $copy, "sharing $sharing");

            // Inserted so from the start: never public, nor the copier's, in between.
            $copyId = self::insert(['sharing' => $copy['sharing']], $copy['informant']);
            $this->assertEquals(
                ['pc_sharing' => $sharing, 'pc_informant' => $author ?? ''],
                QueryUtils::querySingleRow('SELECT pc_sharing, COALESCE(pc_informant, \'\') AS pc_informant FROM openemr_postcalendar_events WHERE pc_eid = ?', [$copyId]),
                "sharing $sharing"
            );
        }

        // Its source deleted since the dialog opened: none to copy, so the dialog refuses it.
        $this->assertNull(FollowupInterval::stored(PHP_INT_MAX));
    }

    public function testTheFieldOffersTheActiveFollowUpsASaveTakesInOrder(): void
    {
        // Rows of its own, so options a site has added or turned off don't matter.
        $tag = bin2hex(random_bytes(4));
        $rows = [
            ["later_$tag", "later $tag", 99998, 1],
            ["sooner_$tag", "sooner $tag", 99997, 1],
            ["off_$tag", "off $tag", 99996, 0],
            // Longer than a save takes, so picking it would only be refused.
            ["long_$tag", str_repeat('x', 57) . " $tag", 99995, 1],
            ["longest_$tag", str_repeat('y', FollowupInterval::MAX_LENGTH - 9) . " $tag", 99994, 1],
        ];
        foreach ($rows as [$optionId, $title, $seq, $active]) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('appt_followup_intervals', ?, ?, ?, ?)",
                [$optionId, $title, $seq, $active]
            );
        }
        try {
            $choices = FollowupInterval::choices();
            $this->assertSame([str_repeat('y', FollowupInterval::MAX_LENGTH - 9) . " $tag", "sooner $tag", "later $tag"], array_values(array_filter(
                $choices,
                static fn(string $choice): bool => str_ends_with($choice, $tag)
            )));
        } finally {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM list_options WHERE list_id = 'appt_followup_intervals' AND option_id IN (?, ?, ?, ?, ?)",
                array_column($rows, 0)
            );
        }
    }

    public function testAPaymentCheckInOfARepeatingAppointmentKeepsItsCommentAndInterval(): void
    {
        $series = self::insert(['followup_interval' => '4 wks', 'form_comments' => 'Bring the list', ...self::WEEKLY]);

        update_event($series, new \DateTimeImmutable('2026-12-21'));

        $this->assertSame(
            [['pc_hometext' => 'Bring the list', 'pc_followup_interval' => '4 wks']],
            QueryUtils::fetchRecords(
                'SELECT pc_hometext, pc_followup_interval FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?',
                [self::TITLE, $series]
            )
        );
    }

    public function testAPaymentCheckInOfARestrictedAppointmentKeepsItsTextRestricted(): void
    {
        foreach ([0, 2] as $sharing) {
            $series = self::insert(['followup_interval' => '4 wks', 'form_comments' => 'Bring the list', ...self::WEEKLY]);
            QueryUtils::sqlStatementThrowException(
                "UPDATE openemr_postcalendar_events SET pc_sharing = ?, pc_informant = '7' WHERE pc_eid = ?",
                [$sharing, $series]
            );

            update_event($series, new \DateTimeImmutable('2026-12-21'));

            // The checked-in day is shared as the series is, for the same author, so it keeps
            // its text without showing it to anyone the series hides it from.
            $this->assertSame(
                [['pc_hometext' => 'Bring the list', 'pc_followup_interval' => '4 wks', 'pc_sharing' => $sharing, 'pc_informant' => '7']],
                QueryUtils::fetchRecords(
                    'SELECT pc_hometext, pc_followup_interval, pc_sharing, pc_informant FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ? AND pc_apptstatus = ?',
                    [self::TITLE, $series, '@']
                ),
                "sharing $sharing"
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title = ?', [self::TITLE]);
        }
    }

    public function testTheFieldIsShownAndTakenOnlyForAnAppointmentWhoseDetailsTheUserSees(): void
    {
        $eventId = self::insert([]);
        $setSharing = static fn(int $sharing): mixed => QueryUtils::sqlStatementThrowException(
            "UPDATE openemr_postcalendar_events SET pc_sharing = ?, pc_informant = '7' WHERE pc_eid = ?",
            [$sharing, $eventId]
        );

        $this->assertTrue(FollowupInterval::shownFor(true, 0, '8'), 'a new appointment');
        $this->assertFalse(FollowupInterval::shownFor(false, 0, '8'), 'the setting off');
        $setSharing(1);
        $this->assertTrue(FollowupInterval::shownFor(true, $eventId, '8'), 'public, someone else\'s');
        $this->assertFalse(FollowupInterval::shownFor(false, $eventId, '8'), 'the setting off');
        $setSharing(0);
        $this->assertTrue(FollowupInterval::shownFor(true, $eventId, '7'), 'private, their own');
        $this->assertFalse(FollowupInterval::shownFor(true, $eventId, '8'), 'private, someone else\'s');
        $setSharing(2);
        $this->assertFalse(FollowupInterval::shownFor(true, $eventId, '8'), 'busy-only, someone else\'s');
        $this->assertFalse(FollowupInterval::shownFor(true, PHP_INT_MAX, '7'), 'gone');
        // As read once: a new one (no row), and a row seen or not.
        $this->assertTrue(FollowupInterval::shownForRow(true, null, '8'), 'new, as read');
        $this->assertTrue(FollowupInterval::shownForRow(true, ['pc_sharing' => '0', 'pc_informant' => '7'], '7'), 'private, their own, as read');
        $this->assertFalse(FollowupInterval::shownForRow(true, ['pc_sharing' => '0', 'pc_informant' => '7'], '8'), 'private, someone else\'s, as read');
        $this->assertFalse(FollowupInterval::shownForRow(false, null, '8'), 'the setting off, as read');

        // Not shown, so not taken: a save keeps the stored follow-up whatever was posted.
        $post = FollowupInterval::form(new \Symfony\Component\HttpFoundation\ParameterBag(['form_followup_interval' => 'changed']), false);
        $this->assertFalse($post->has('form_followup_interval'));
    }

    public function testAPaymentCheckInForAnotherPatientDoesNotSplitTheSeries(): void
    {
        $series = self::insert(['followup_interval' => '4 wks', ...self::WEEKLY]);
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = 1 WHERE pc_eid = ?', [$series]);

        // The series was given to another patient after the one checking in chose it.
        update_event($series, new \DateTimeImmutable('2026-12-21'), 2);

        $this->assertSame(
            [],
            QueryUtils::fetchRecords('SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?', [self::TITLE, $series])
        );
    }

    public function testAPaymentCheckInOfADayNoLongerInTheSeriesAddsNoAppointment(): void
    {
        // Already checked in (excluded) on the 21st, and ended on the 28th by a Future save.
        $series = self::insert(['followup_interval' => '4 wks', ...self::WEEKLY, 'recurrspec' => ['exdate' => '20261221'] + self::WEEKLY['recurrspec'], 'form_enddate' => '2026-12-28']);
        $checkedIns = 'SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?';

        update_event($series, new \DateTimeImmutable('2026-12-21'));
        update_event($series, new \DateTimeImmutable('2027-01-04'));
        update_event($series, new \DateTimeImmutable('2026-12-07'));
        $this->assertCount(0, QueryUtils::fetchRecords($checkedIns, [self::TITLE, $series]));

        // A day still in it is checked in.
        update_event($series, new \DateTimeImmutable('2026-12-28'));
        $this->assertCount(1, QueryUtils::fetchRecords($checkedIns, [self::TITLE, $series]));
    }

    public function testAPaymentCheckInOfADayItsRepeatPatternNoLongerHasAddsNoAppointment(): void
    {
        // Saved as every other week after the 21st was chosen: still within its dates, not one of its days.
        $series = self::insert(['followup_interval' => '4 wks', ...self::WEEKLY, 'recurrspec' => ['event_repeat_freq' => '2'] + self::WEEKLY['recurrspec']]);
        $checkedIns = 'SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?';

        update_event($series, new \DateTimeImmutable('2026-12-21'));
        $this->assertCount(0, QueryUtils::fetchRecords($checkedIns, [self::TITLE, $series]));

        update_event($series, new \DateTimeImmutable('2026-12-28'));
        $this->assertCount(1, QueryUtils::fetchRecords($checkedIns, [self::TITLE, $series]));
    }

    public function testAPaymentCheckInOfASeriesSavedAsASingleAppointmentAddsNoAppointment(): void
    {
        // An All save turned its repeat off after the day was chosen.
        $series = self::insert(['followup_interval' => '4 wks', ...self::WEEKLY]);
        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_recurrtype = 0, pc_eventDate = '2026-12-21' WHERE pc_eid = ?", [$series]);

        update_event($series, new \DateTimeImmutable('2026-12-21'));
        $this->assertCount(0, QueryUtils::fetchRecords('SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?', [self::TITLE, $series]));
        $this->assertEquals(0, QueryUtils::fetchSingleValue('SELECT pc_recurrtype FROM openemr_postcalendar_events WHERE pc_eid = ?', 'pc_recurrtype', [$series]));
    }

    public function testAPaymentCheckInLeavesASeriesSavedMeanwhileAlone(): void
    {
        $series = self::insert(['followup_interval' => '4 wks', ...self::WEEKLY]);
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = 1 WHERE pc_eid = ?', [$series]);
        $read = QueryUtils::querySingleRow('SELECT * FROM openemr_postcalendar_events WHERE pc_eid = ?', [$series]);
        self::assertIsArray($read);
        $recurrspec = QueryUtils::fetchSingleValue('SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ?', 'pc_recurrspec', [$series]);

        // Saved for another patient, or with other repeat settings, after the check-in read it.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = 2 WHERE pc_eid = ?', [$series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = 1, pc_recurrspec = ? WHERE pc_eid = ?', ['changed', $series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        $this->assertSame('changed', QueryUtils::fetchSingleValue('SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ?', 'pc_recurrspec', [$series]));

        // A same-patient save that changed only what the check-in copies.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_recurrspec = ?, pc_followup_interval = ? WHERE pc_eid = ?', [$recurrspec, '6 wks', $series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_followup_interval = '4 wks', pc_informant = '9' WHERE pc_eid = ?", [$series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_informant = ? WHERE pc_eid = ?', [$read['pc_informant'], $series]);
        // Only the case of the follow-up, or only the provider, changed.
        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_followup_interval = '4 WKS' WHERE pc_eid = ?", [$series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_followup_interval = '4 wks', pc_aid = 2 WHERE pc_eid = ?", [$series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_aid = ?, pc_multiple = 999999 WHERE pc_eid = ?', [$read['pc_aid'], $series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_multiple = ? WHERE pc_eid = ?', [$read['pc_multiple'], $series]);
        // Ended by a Future save after the check-in read it.
        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_endDate = '2026-12-20' WHERE pc_eid = ?", [$series]);
        $this->assertFalse(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_endDate = ? WHERE pc_eid = ?', [$read['pc_endDate'], $series]);

        // As it was read: the day is excluded.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE pc_eid = ?', [$recurrspec, $series]);
        $this->assertTrue(RecurringCheckIn::excludeDay($series, $read, 'excluded'));
        $this->assertSame('excluded', QueryUtils::fetchSingleValue('SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ?', 'pc_recurrspec', [$series]));
    }

    private function storedInterval(int $eventId): ?string
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT pc_title, pc_followup_interval FROM openemr_postcalendar_events WHERE pc_eid = ?',
            [$eventId]
        );
        $this->assertCount(1, $rows);
        $this->assertSame(self::TITLE, $rows[0]['pc_title']);
        $interval = $rows[0]['pc_followup_interval'];
        $this->assertTrue($interval === null || is_string($interval));
        return $interval;
    }

    /**
     * @param array<string, int|string|array<string, string>|null> $extra
     */
    private static function insert(array $extra, ?string $informant = null): int
    {
        return InsertEvent([
            'form_category' => 5,
            'form_provider' => 1,
            'form_title' => self::TITLE,
            'form_comments' => '',
            'form_enddate' => null,
            'form_allday' => 0,
            'form_apptstatus' => '-',
            'form_prefcat' => 0,
            'event_date' => '2026-12-14',
            'duration' => 900,
            'recurrspec' => [],
            'starttime' => '09:00:00',
            'endtime' => '09:15:00',
            'locationspec' => '',
            'facility' => 0,
            'billing_facility' => 0,
            ...$extra,
        ], 'general', $informant);
    }

    /**
     * @return array<string, array{array<string, string>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function forms(): array
    {
        return [
            'typed' => [['form_action' => 'save', 'form_followup_interval' => '4 wks'], '4 wks'],
            'blank' => [['form_action' => 'save', 'form_followup_interval' => ''], null],
            'no field' => [['form_action' => 'save'], null],
            'duplicated' => [['form_action' => 'duplicate', 'form_followup_interval' => '4 wks'], '4 wks'],
        ];
    }
}
