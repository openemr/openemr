<?php

/**
 * LegacyRescheduleStore Database Test
 *
 * The store's writes against a real database: an appointment put on a Visit List and the
 * others moved down, a patient moved to another list of the same provider (the list it left
 * closes its gap), a place after whoever is on the list, a patient taken off its list, a
 * guarded write refused once the appointment changed after it was found, and a patient with
 * no Order # given one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment\Reschedule;

use DateTimeImmutable;
use DateTimeZone;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\Reschedule\CalendarSlot;
use OpenEMR\Appointment\Reschedule\ChangeField;
use OpenEMR\Appointment\Reschedule\LegacyRescheduleStore;
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;
use OpenEMR\Appointment\Reschedule\RescheduleStore;
use OpenEMR\Appointment\Reschedule\StatusTracker;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyRescheduleStoreTest extends TestCase
{
    private const MARKER = 'test-fixture-reschedule-store';
    private const DATE = '2031-03-10';
    /** An Office Visit, which none of these writes changes. */
    private const CATEGORY = 5;

    private VisitListService $visitLists;
    private LegacyRescheduleStore $store;
    private int $providerId;
    private int $otherProviderId;

    /** @var array<string, int> pc_eid of each seeded event, by name */
    private array $eids = [];

    protected function setUp(): void
    {
        // Before the fixture date, so no patient on it counts as past.
        $this->visitLists = new VisitListService(clock: new FrozenClock(new DateTimeImmutable('2031-01-01 12:00', new DateTimeZone('UTC'))));
        $listCategory = $this->visitLists->categoryId();
        $this->assertNotNull($listCategory, 'the Visit List category is installed');
        $this->store = new LegacyRescheduleStore('test', new class implements StatusTracker {
            public function track(int $eventId, string $status): void
            {
            }
        }, $this->visitLists);

        $this->providerId = $this->insertProvider('a');
        $this->otherProviderId = $this->insertProvider('b');

        // Two lists of one provider that day, and one of another provider's.
        $this->insertEvent($this->providerId, $listCategory, '', '09:00:00', 10800);
        $this->insertEvent($this->providerId, $listCategory, '', '13:00:00', 14400);
        $this->insertEvent($this->otherProviderId, $listCategory, '', '09:00:00', 28800);

        $this->eids['a'] = $this->insertEvent($this->providerId, self::CATEGORY, '1', '09:00:00', 0, ['seq' => 1, 'stop' => 1]);
        $this->eids['b'] = $this->insertEvent($this->providerId, self::CATEGORY, '1', '09:00:00', 0, ['seq' => 2, 'stop' => 2]);
        $this->eids['c'] = $this->insertEvent($this->providerId, self::CATEGORY, '1', '09:00:00', 0, ['seq' => 3]);
        // On the other provider's list, with no Order # yet.
        $this->eids['unnumbered'] = $this->insertEvent($this->otherProviderId, self::CATEGORY, '1', '09:00:00', 0, ['seq' => null]);
        // An hour-long appointment on the grid, after the lists.
        $this->eids['timed'] = $this->insertEvent($this->providerId, self::CATEGORY, '1', '18:00:00', 3600, ['visitList' => 0]);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE reason = ?', [self::MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_tracker_element WHERE user = ?', [self::MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_tracker WHERE original_user = ?', [self::MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title = ?', [self::MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username LIKE ?', [self::MARKER . '%']);
    }

    private function insertProvider(string $suffix): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO users (username, fname, lname, authorized, active) VALUES (?, ?, ?, 1, 1)',
            [self::MARKER . '-' . $suffix, 'Reschedule', 'Store ' . $suffix]
        );
    }

    /**
     * A single appointment on DATE; a patient (pid set) is on a Visit List unless visitList is 0.
     *
     * @param array{visitList?: int, seq?: ?int, stop?: int} $options
     */
    private function insertEvent(int $providerId, int $categoryId, string $pid, string $start, int $duration, array $options = []): int
    {
        $onList = $pid !== '' && ($options['visitList'] ?? 1) === 1;
        return QueryUtils::sqlInsert(
            'INSERT INTO openemr_postcalendar_events (uuid, pc_catid, pc_multiple, pc_aid, pc_pid, pc_title, pc_time, pc_eventDate, pc_endDate,'
            . ' pc_duration, pc_recurrtype, pc_recurrspec, pc_startTime, pc_endTime, pc_eventstatus, pc_facility, pc_apptstatus,'
            . ' pc_visit_list, pc_visit_seq, pc_visit_stop)'
            . ' VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, 0, ?, ?, ?, NOW(), ?, NULL, ?, 0, \'\', ?, ADDTIME(?, SEC_TO_TIME(?)), 1, 3, \'-\', ?, ?, ?)',
            [
                $categoryId,
                (string) $providerId,
                $pid,
                self::MARKER,
                self::DATE,
                $duration,
                $start,
                $start,
                $duration,
                $onList ? 1 : 0,
                $onList ? ($options['seq'] ?? null) : null,
                $onList ? ($options['stop'] ?? null) : null,
            ]
        );
    }

    private function found(string $name): RescheduleAppointment
    {
        $appointment = $this->store->find($this->eids[$name]);
        $this->assertNotNull($appointment, $name . ' is found');
        return $appointment;
    }

    private function slot(string $time, ?int $providerId = null): CalendarSlot
    {
        return new CalendarSlot(new DateTimeImmutable(self::DATE), $time, $providerId ?? $this->providerId);
    }

    /**
     * The patients on a provider's list that starts at $start (H:i), in list order, with their
     * Order #: [eid => Order #].
     *
     * @return array<int, ?int>
     */
    private function listAt(int $providerId, string $start): array
    {
        $day = new DateTimeImmutable(self::DATE);
        foreach ($this->visitLists->forDates($day, $day, [$providerId])->lists as $list) {
            if ($list->block->start->format('H:i') === $start) {
                $order = [];
                foreach ($list->entries as $entry) {
                    $order[$entry->eventId] = $entry->sequence;
                }
                return $order;
            }
        }
        $this->fail('no list of provider ' . $providerId . ' starts at ' . $start);
    }

    /**
     * @return array<mixed>
     */
    private function row(string $name): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT pc_aid, pc_startTime, pc_endTime, pc_duration, pc_visit_list, pc_visit_seq, pc_visit_stop'
            . ' FROM openemr_postcalendar_events WHERE pc_eid = ?',
            [$this->eids[$name]]
        );
        $this->assertCount(1, $rows);
        return $rows[0];
    }

    /**
     * Put an appointment on the Flow Board at a start time on DATE.
     */
    private function track(string $name, string $time): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO patient_tracker (date, apptdate, appttime, eid, pid, original_user) VALUES (NOW(), ?, ?, ?, 1, ?)',
            [self::DATE, $time, $this->eids[$name], self::MARKER]
        );
    }

    /**
     * The start times of an appointment's Flow Board rows, oldest row first.
     *
     * @return list<mixed>
     */
    private function trackedAt(string $name): array
    {
        return array_column(
            QueryUtils::fetchRecords('SELECT appttime FROM patient_tracker WHERE eid = ? ORDER BY id', [$this->eids[$name]]),
            'appttime'
        );
    }

    public function testAnAppointmentOnTheFlowBoardKeepsItsTrackingWhenItsTimeIsChanged(): void
    {
        $this->track('timed', '18:00:00');

        $this->assertTrue($this->store->change($this->found('timed'), ChangeField::Time, '18:00', '19:15'));

        $this->assertSame('19:15:00', $this->row('timed')['pc_startTime']);
        $this->assertSame(['19:15:00'], $this->trackedAt('timed'));
    }

    public function testATimeChangeThatIsRefusedLeavesTheTracking(): void
    {
        $this->track('timed', '18:00:00');

        // The box showed another time than the one stored.
        $this->assertFalse($this->store->change($this->found('timed'), ChangeField::Time, '17:00', '19:15'));

        $this->assertSame(['18:00:00'], $this->trackedAt('timed'));
    }

    public function testAnAppointmentOnTheFlowBoardKeepsItsTrackingWhenDraggedToAnotherTimeThatDay(): void
    {
        $this->track('timed', '18:00:00');

        $this->assertTrue($this->store->moveTimed($this->found('timed'), $this->slot('19:15', $this->otherProviderId)));
        $this->assertSame(['19:15:00'], $this->trackedAt('timed'));

        $this->assertTrue($this->store->placeOnList($this->found('timed'), $this->slot('09:00'), 1));
        $this->assertSame(['09:00:00'], $this->trackedAt('timed'), 'onto a list');

        $this->assertTrue($this->store->takeOffList($this->found('timed'), $this->slot('16:30'), 1800));
        $this->assertSame(['16:30:00'], $this->trackedAt('timed'), 'off it');
    }

    public function testAVisitListPatientGivenAnotherProviderKeepsItsTrackingAtThatProvidersListStart(): void
    {
        $this->assertTrue($this->store->placeOnList($this->found('b'), $this->slot('13:00'), 1));
        $this->track('b', '13:00:00');
        // The other provider's list, shortened so it no longer covers 13:00.
        QueryUtils::sqlStatementThrowException(
            "UPDATE openemr_postcalendar_events SET pc_duration = 7200, pc_endTime = '11:00:00' WHERE pc_title = ? AND pc_aid = ? AND pc_pid = ''",
            [self::MARKER, (string) $this->otherProviderId]
        );

        $this->assertTrue($this->store->change($this->found('b'), ChangeField::Provider, (string) $this->providerId, (string) $this->otherProviderId));

        $this->assertSame('09:00:00', $this->row('b')['pc_startTime']);
        $this->assertSame(['09:00:00'], $this->trackedAt('b'));
    }

    public function testAnAppointmentWithNoStartTimeLeavesItsTrackingWhenDraggedToATime(): void
    {
        // A legacy appointment that is not all-day but has no start time, so no tracking matches
        // its start. Its row is at midnight, which a start of ':00' would be taken for.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_startTime = NULL WHERE pc_eid = ?', [$this->eids['timed']]);
        $this->track('timed', '00:00:00');
        $found = $this->found('timed');
        $this->assertSame('', $found->startTime);

        $this->assertTrue($this->store->moveTimed($found, $this->slot('19:15')));

        $this->assertSame('19:15:00', $this->row('timed')['pc_startTime']);
        $this->assertSame(['00:00:00'], $this->trackedAt('timed'));
    }

    public function testOnlyTheTrackingAtTheOldStartMoves(): void
    {
        // Left behind at a time the appointment no longer has.
        $this->track('timed', '17:00:00');
        $this->track('timed', '18:00:00');

        $this->assertTrue($this->store->change($this->found('timed'), ChangeField::Time, '18:00', '19:15'));
        $this->assertSame(['17:00:00', '19:15:00'], $this->trackedAt('timed'));

        $this->assertTrue($this->store->change($this->found('timed'), ChangeField::Time, '19:15', '17:00'));
        $this->assertSame(['17:00:00', '19:15:00'], $this->trackedAt('timed'), 'never two at one start: the appointment would show twice');
    }

    /**
     * @return array<string, array{list<string>, int, bool}> the statuses the Flow Board row had, its encounter, and whether the patient was seen
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function flowBoardHistoryProvider(): array
    {
        return [
            'a row the dialog added, with no history' => [[], 0, false],
            'no status' => [['-'], 0, false],
            'reminded and confirmed' => [['-', '*', 'SMS'], 0, false],
            'canceled' => [['-', 'x'], 0, false],
            'arrived' => [['-', '@'], 0, true],
            'arrived, then set back to none' => [['-', '@', '-'], 0, false],
            'arrived, then set back to none, with an encounter' => [['-', '@', '-'], 12, true],
            'arrived, then a status that checks nobody in' => [['@', '$'], 0, true],
            'in the exam room' => [['<'], 0, true],
            'checked out' => [['>'], 0, true],
            'an encounter' => [['-'], 12, true],
            'arrived, then canceled' => [['-', '@', 'x'], 0, false],
            'arrived, then a no show' => [['@', '?'], 0, false],
            'arrived, then set back to none, then reminded' => [['-', '@', '-', '*'], 0, false],
            'canceled, then arrived' => [['x', '@'], 0, true],
            // Coding done last, so only the history, read in number order, holds it.
            'checked in again at the tenth status' => [['-', '@', '-', '-', '-', '-', '-', '-', '-', '@', '$'], 0, true],
            'arrived, then canceled, with an encounter' => [['-', '@', 'x'], 12, true],
        ];
    }

    /**
     * @param list<string> $statuses
     */
    #[DataProvider('flowBoardHistoryProvider')]
    public function testOnlyAnAppointmentThatWasSeenStaysOnItsDate(array $statuses, int $encounter, bool $seen): void
    {
        $before = $this->found('timed');
        $tracked = $this->track('timed', '18:00:00');
        foreach ($statuses as $index => $status) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_tracker_element (pt_tracker_id, start_datetime, room, status, seq, user) VALUES (?, NOW(), \'\', ?, ?, ?)',
                [$tracked, $status, (string) ($index + 1), self::MARKER]
            );
        }
        QueryUtils::sqlStatementThrowException('UPDATE patient_tracker SET encounter = ? WHERE id = ?', [$encounter, $tracked]);
        // The board gives the appointment the last status of its history.
        QueryUtils::sqlStatementThrowException(
            'UPDATE openemr_postcalendar_events SET pc_apptstatus = ? WHERE pc_eid = ?',
            [array_last($statuses) ?? '-', $this->eids['timed']]
        );

        $this->assertSame($seen, $this->found('timed')->seen);
        // As it was found before the row was added: the write checks again.
        $nextDay = new DateTimeImmutable('+1 day ' . self::DATE);
        $this->assertSame(!$seen, $this->store->moveTimed($before, new CalendarSlot($nextDay, '18:00', $this->providerId)));
        $moved = $this->store->find($this->eids['timed']);
        $this->assertSame($seen ? self::DATE : $nextDay->format('Y-m-d'), $moved?->date->format('Y-m-d'));
    }

    /**
     * @return array<string, array{string, bool}> when the patient's encounter is, and whether it holds an appointment on DATE
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encounterDateProvider(): array
    {
        return [
            'that morning' => [self::DATE . ' 08:00:00', true],
            'the last second of that day' => [self::DATE . ' 23:59:59', true],
            'the day before' => ['2031-03-09 23:59:59', false],
            'the day after' => ['2031-03-11 00:00:00', false],
        ];
    }

    /**
     * An encounter made with New Encounter, which writes none to the Flow Board row, holds the
     * appointment on its date only when it is on that date.
     */
    #[DataProvider('encounterDateProvider')]
    public function testAnEncounterMadeOutsideTheFlowBoardKeepsTheAppointmentOnItsDate(string $encounterDate, bool $seen): void
    {
        $before = $this->found('timed');
        // The row the appointment dialog adds, with no status.
        $tracked = $this->track('timed', '18:00:00');
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_tracker_element (pt_tracker_id, start_datetime, room, status, seq, user) VALUES (?, NOW(), \'\', \'-\', \'1\', ?)',
            [$tracked, self::MARKER]
        );
        QueryUtils::sqlInsert('INSERT INTO form_encounter (date, pid, reason, encounter) VALUES (?, 1, ?, 0)', [$encounterDate, self::MARKER]);

        $this->assertSame($seen, $this->found('timed')->seen);
        $this->assertFalse($this->found('timed')->checkedIn, 'held by its encounter, not a check-in');
        $nextDay = new DateTimeImmutable('+1 day ' . self::DATE);
        $this->assertSame(!$seen, $this->store->moveTimed($before, new CalendarSlot($nextDay, '18:00', $this->providerId)));
    }

    public function testTheStatusAloneKeepsAPatientInTheExamRoomOnItsDate(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_apptstatus = '<' WHERE pc_eid = ?", [$this->eids['timed']]);

        $this->assertTrue($this->found('timed')->seen);
        $this->assertTrue($this->found('timed')->checkedIn);
    }

    public function testAnAppointmentPutOnAListMovesTheOthersDown(): void
    {
        $this->assertTrue($this->store->placeOnList($this->found('timed'), $this->slot('09:00'), 2));

        $this->assertSame(
            [$this->eids['a'] => 1, $this->eids['timed'] => 2, $this->eids['b'] => 3, $this->eids['c'] => 4],
            $this->listAt($this->providerId, '09:00')
        );
        $row = $this->row('timed');
        $this->assertSame(['09:00:00', '09:00:00', 0, 1], [$row['pc_startTime'], $row['pc_endTime'], $row['pc_duration'], $row['pc_visit_list']], 'on the list it has no length');
    }

    public function testAPatientMovedToTheProvidersOtherListLeavesAGapThatCloses(): void
    {
        $this->assertTrue($this->store->placeOnList($this->found('b'), $this->slot('13:00'), 1));

        $this->assertSame([$this->eids['b'] => 1], $this->listAt($this->providerId, '13:00'), 'on the list it was dropped on, not back on the one it left');
        $this->assertSame([$this->eids['a'] => 1, $this->eids['c'] => 2], $this->listAt($this->providerId, '09:00'));
        $this->assertSame(2, $this->row('b')['pc_visit_stop'], 'it keeps its Stop #');
    }

    public function testTheLastPlaceIsAfterWhoeverIsOnTheList(): void
    {
        $this->assertTrue($this->store->placeOnList($this->found('timed'), $this->slot('09:00'), RescheduleStore::LAST_PLACE));

        $this->assertSame(
            [$this->eids['a'] => 1, $this->eids['b'] => 2, $this->eids['c'] => 3, $this->eids['timed'] => 4],
            $this->listAt($this->providerId, '09:00')
        );
    }

    public function testAPatientTakenOffItsListGetsATimeAndALength(): void
    {
        $this->assertTrue($this->store->takeOffList($this->found('b'), $this->slot('16:30'), 1800));

        $row = $this->row('b');
        $this->assertSame(
            ['16:30:00', '17:00:00', 1800, 0, null, null],
            [$row['pc_startTime'], $row['pc_endTime'], $row['pc_duration'], $row['pc_visit_list'], $row['pc_visit_seq'], $row['pc_visit_stop']]
        );
        $this->assertSame([$this->eids['a'] => 1, $this->eids['c'] => 2], $this->listAt($this->providerId, '09:00'));
    }

    public function testTheLongestLengthFromTheLatestStartStillHasItsRightEndTime(): void
    {
        $slot = $this->slot('23:59');
        $longest = CalendarSlot::LONGEST_DURATION - 86340;
        $this->assertTrue($slot->endFits($longest));
        $this->assertFalse($slot->endFits($longest + 1));
        // A second short of it: MySQL would store any end past it as 838:59:59.
        $this->assertTrue($this->store->takeOffList($this->found('b'), $slot, $longest - 1));

        $row = $this->row('b');
        $this->assertSame(['23:59:00', '838:59:58'], [$row['pc_startTime'], $row['pc_endTime']]);
    }

    public function testAnAppointmentMovesOnTheGridKeepingItsLength(): void
    {
        $this->assertTrue($this->store->moveTimed($this->found('timed'), $this->slot('19:15', $this->otherProviderId)));

        $row = $this->row('timed');
        $this->assertSame(
            [(string) $this->otherProviderId, '19:15:00', '20:15:00', 3600],
            [$row['pc_aid'], $row['pc_startTime'], $row['pc_endTime'], $row['pc_duration']]
        );
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function changedSinceProvider(): array
    {
        return [
            'its start' => ['pc_startTime', '18:30:00'],
            'its length' => ['pc_duration', '1800'],
            'its provider' => ['pc_aid', 'other provider'],
        ];
    }

    #[DataProvider('changedSinceProvider')]
    public function testAGuardedWriteChangesNothingOnceTheAppointmentChangedAfterItWasFound(string $column, string $value): void
    {
        $found = $this->found('timed');
        QueryUtils::sqlStatementThrowException(
            'UPDATE openemr_postcalendar_events SET ' . $column . ' = ? WHERE pc_eid = ?',
            [$value === 'other provider' ? (string) $this->otherProviderId : $value, $this->eids['timed']]
        );
        $before = $this->row('timed');

        $this->assertFalse($this->store->moveTimed($found, $this->slot('19:15')));
        $this->assertFalse($this->store->placeOnList($found, $this->slot('09:00'), 1));

        $this->assertSame($before, $this->row('timed'));
        $this->assertSame([$this->eids['a'] => 1, $this->eids['b'] => 2, $this->eids['c'] => 3], $this->listAt($this->providerId, '09:00'));
    }

    public function testAPatientWithNoOrderNumberIsGivenOneOnlyWhileItHasNone(): void
    {
        $found = $this->found('unnumbered');
        $this->assertNull($found->sequence);

        // The box showed it as #2: it has no Order #, so nothing is written.
        $this->assertFalse($this->store->change($found, ChangeField::Order, '2', '1'));
        $this->assertNull($this->row('unnumbered')['pc_visit_seq']);

        // The box showed no Order # ('').
        $this->assertTrue($this->store->change($found, ChangeField::Order, '', '1'));
        $this->assertSame([$this->eids['unnumbered'] => 1], $this->listAt($this->otherProviderId, '09:00'));
    }

    public function testANumberedPatientIsNotMovedFromAnOrderNumberItNoLongerHas(): void
    {
        // The box showed b as #1, but it is #2.
        $this->assertFalse($this->store->change($this->found('b'), ChangeField::Order, '1', '3'));
        $this->assertSame([$this->eids['a'] => 1, $this->eids['b'] => 2, $this->eids['c'] => 3], $this->listAt($this->providerId, '09:00'));

        $this->assertTrue($this->store->change($this->found('b'), ChangeField::Order, '2', '3'));
        $this->assertSame([$this->eids['a'] => 1, $this->eids['c'] => 2, $this->eids['b'] => 3], $this->listAt($this->providerId, '09:00'));
    }
}
