<?php

/**
 * LegacyRescheduleStore Visit List Block Database Test
 *
 * The hover box's and drag's changes of a Visit List block against a real database: its
 * patients go with it, one on the Flow Board keeps its tracking, and the lists it leaves and
 * lands on are locked, with their blocks held for update, before anything else is read. Also
 * the Stop # choices the box offers a patient on the block's list.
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
use OpenEMR\Appointment\Reschedule\ChangeOption;
use OpenEMR\Appointment\Reschedule\LegacyChangeChoices;
use OpenEMR\Appointment\Reschedule\LegacyRescheduleStore;
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;
use OpenEMR\Appointment\Reschedule\StatusTracker;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyRescheduleStoreBlockTest extends TestCase
{
    private const MARKER = 'test-fixture-reschedule-block';
    private const DATE = '2031-03-10';
    private const NEXT_DATE = '2031-03-11';
    /** An Office Visit. */
    private const CATEGORY = 5;

    private VisitListService $visitLists;
    private LegacyRescheduleStore $store;
    private int $providerId;
    private int $otherProviderId;
    private int $listCategory;

    /** @var array<string, int> pc_eid of each seeded event, by name */
    private array $eids = [];

    /** @var list<array{string, array<int, int|string>}> each read of the store's Visit List service, and its binds */
    private array $reads = [];

    protected function setUp(): void
    {
        $this->visitLists = new VisitListService(
            function (string $sql, array $binds): array {
                $this->reads[] = [$sql, $binds];
                return QueryUtils::fetchRecords($sql, $binds);
            },
            // Before the fixture date, so no patient on it counts as past.
            clock: new FrozenClock(new DateTimeImmutable('2031-01-01 12:00', new DateTimeZone('UTC')))
        );
        $listCategory = $this->visitLists->categoryId();
        $this->assertNotNull($listCategory, 'the Visit List category is installed');
        $this->listCategory = $listCategory;
        $this->store = new LegacyRescheduleStore('test', new class implements StatusTracker {
            public function track(int $eventId, string $status): void
            {
            }
        }, $this->visitLists);

        $this->providerId = $this->insertProvider('a');
        $this->otherProviderId = $this->insertProvider('b');
        $this->eids['block'] = $this->insertEvent($listCategory, '', '09:00:00', 10800, 0, null);
        $this->eids['a'] = $this->insertEvent(self::CATEGORY, '1', '09:00:00', 0, 1, 1);
        $this->eids['b'] = $this->insertEvent(self::CATEGORY, '1', '09:00:00', 0, 1, 2);
        $this->eids['timed'] = $this->insertEvent(self::CATEGORY, '1', '18:00:00', 1800, 0, null);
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
            [self::MARKER . '-' . $suffix, 'Reschedule', 'Block ' . $suffix]
        );
    }

    private function insertEvent(int $categoryId, string $pid, string $start, int $duration, int $onList, ?int $sequence): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO openemr_postcalendar_events (uuid, pc_catid, pc_multiple, pc_aid, pc_pid, pc_title, pc_time, pc_eventDate, pc_endDate,'
            . ' pc_duration, pc_recurrtype, pc_recurrspec, pc_startTime, pc_endTime, pc_eventstatus, pc_facility, pc_apptstatus,'
            . ' pc_visit_list, pc_visit_seq)'
            . ' VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, 0, ?, ?, ?, NOW(), ?, NULL, ?, 0, \'\', ?, ADDTIME(?, SEC_TO_TIME(?)), 1, 3, \'-\', ?, ?)',
            [$categoryId, (string) $this->providerId, $pid, self::MARKER, self::DATE, $duration, $start, $start, $duration, $onList, $sequence]
        );
    }

    private function track(string $name, string $time): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO patient_tracker (date, apptdate, appttime, eid, pid, original_user) VALUES (NOW(), ?, ?, ?, 1, ?)',
            [self::DATE, $time, $this->eids[$name], self::MARKER]
        );
    }

    /**
     * An event as the store finds it; the reads noted start after it.
     */
    private function found(string $name): RescheduleAppointment
    {
        $appointment = $this->store->find($this->eids[$name]);
        $this->assertNotNull($appointment, $name . ' is found');
        $this->reads = [];
        return $appointment;
    }

    /**
     * The block and both patients are with this provider, date and start, the patients in order.
     */
    private function assertAllAt(int $providerId, string $date, string $start): void
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT pc_aid, pc_eventDate, pc_startTime, pc_visit_seq FROM openemr_postcalendar_events WHERE pc_eid IN (?, ?, ?) ORDER BY pc_eid',
            [$this->eids['block'], $this->eids['a'], $this->eids['b']]
        );
        $at = ['pc_aid' => (string) $providerId, 'pc_eventDate' => $date, 'pc_startTime' => $start];
        $this->assertSame(
            [[...$at, 'pc_visit_seq' => null], [...$at, 'pc_visit_seq' => 1], [...$at, 'pc_visit_seq' => 2]],
            $rows
        );
    }

    /**
     * The save's first reads lock these lists: each one's blocks for update, then its patients.
     *
     * @param list<array{int, string}> $lists provider ID and date, in locking order
     */
    private function assertLocksFirst(array $lists): void
    {
        // The category, then each list's blocks and each list's patients.
        $reads = array_slice($this->reads, 0, 1 + 2 * count($lists));
        $this->assertCount(1 + 2 * count($lists), $reads);
        $this->assertStringEndsWith('LOCK IN SHARE MODE', $reads[0][0]);
        $blocks = [];
        $patients = [];
        foreach ($lists as [$providerId, $date]) {
            $blocks[] = [$this->listCategory, (string) $providerId, $date, $date, $date];
            $patients[] = [(string) $providerId, $date];
        }
        $this->assertSame([...$blocks, ...$patients], array_column(array_slice($reads, 1), 1));
        foreach (array_slice($reads, 1) as [$sql]) {
            $this->assertStringEndsWith('FOR UPDATE', $sql);
        }
    }

    public function testABlockGivenAnotherTimeTakesItsPatientsAndTheirFlowBoardTracking(): void
    {
        $tracked = $this->track('a', '09:00:00');
        // Left behind at a time the appointment no longer has.
        $stale = $this->track('a', '08:00:00');
        $block = $this->found('block');

        $this->assertTrue($this->store->changeBlock($block, ChangeField::Time, '09:00', '13:00'));

        $this->assertLocksFirst([[$this->providerId, self::DATE]]);
        $this->assertAllAt($this->providerId, self::DATE, '13:00:00');
        $this->assertSame(
            [['id' => $tracked, 'appttime' => '13:00:00'], ['id' => $stale, 'appttime' => '08:00:00']],
            QueryUtils::fetchRecords('SELECT id, appttime FROM patient_tracker WHERE id IN (?, ?) ORDER BY id', [$tracked, $stale]),
            'the stale row stays, so the calendar still finds one row for the appointment'
        );
    }

    public function testABlockGivenAnotherProviderLocksTheListItLandsOnToo(): void
    {
        $block = $this->found('block');

        $this->assertTrue($this->store->changeBlock($block, ChangeField::Provider, (string) $this->providerId, (string) $this->otherProviderId));

        $this->assertLocksFirst([[$this->providerId, self::DATE], [$this->otherProviderId, self::DATE]]);
        $this->assertAllAt($this->otherProviderId, self::DATE, '09:00:00');
    }

    public function testABlockMovedToAnotherDateLocksTheListItLandsOnToo(): void
    {
        $block = $this->found('block');

        $this->assertTrue($this->store->moveBlock($block, new DateTimeImmutable(self::NEXT_DATE)));

        $this->assertLocksFirst([[$this->providerId, self::DATE], [$this->providerId, self::NEXT_DATE]]);
        $this->assertAllAt($this->providerId, self::NEXT_DATE, '09:00:00');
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
    public function testOnlyABlockWithAPatientWhoWasSeenStaysOnItsDate(array $statuses, int $encounter, bool $seen): void
    {
        $block = $this->found('block');
        // On the Flow Board since the block was found.
        $tracked = $this->track('a', '09:00:00');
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
            [array_last($statuses) ?? '-', $this->eids['a']]
        );

        $this->assertSame($seen, $this->found('block')->seen);
        $this->assertSame(!$seen, $this->store->moveBlockTo($block, new CalendarSlot(new DateTimeImmutable(self::NEXT_DATE), '09:00', $this->providerId)));

        $this->assertAllAt($this->providerId, $seen ? self::DATE : self::NEXT_DATE, '09:00:00');
        if ($seen) {
            $this->assertFalse($this->store->moveBlock($block, new DateTimeImmutable(self::NEXT_DATE)));
            $this->assertAllAt($this->providerId, self::DATE, '09:00:00');
        }
    }

    /**
     * @return array<string, array{string, bool}> when a patient's encounter is, and whether it holds the block on DATE
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encounterDateProvider(): array
    {
        return [
            'that morning' => [self::DATE . ' 08:00:00', true],
            'the day after' => [self::NEXT_DATE . ' 00:00:00', false],
        ];
    }

    /**
     * A patient's encounter made with New Encounter, which writes none to the Flow Board row,
     * holds the block on its date, checked again inside the move.
     */
    #[DataProvider('encounterDateProvider')]
    public function testAPatientsEncounterMadeOutsideTheFlowBoardKeepsTheBlockOnItsDate(string $encounterDate, bool $seen): void
    {
        $block = $this->found('block');
        // Made since the block was found.
        QueryUtils::sqlInsert('INSERT INTO form_encounter (date, pid, reason, encounter) VALUES (?, 1, ?, 0)', [$encounterDate, self::MARKER]);

        $this->assertSame($seen, $this->found('block')->seen);
        $this->assertSame(!$seen, $this->store->moveBlockTo($block, new CalendarSlot(new DateTimeImmutable(self::NEXT_DATE), '09:00', $this->providerId)));
        $this->assertAllAt($this->providerId, $seen ? self::DATE : self::NEXT_DATE, '09:00:00');
    }

    public function testADraggedBlockTakesItsPatientsToTheSlot(): void
    {
        $block = $this->found('block');

        $this->assertTrue($this->store->moveBlockTo(
            $block,
            new CalendarSlot(new DateTimeImmutable(self::NEXT_DATE), '10:30', $this->otherProviderId)
        ));

        $this->assertLocksFirst([[$this->providerId, self::DATE], [$this->otherProviderId, self::NEXT_DATE]]);
        $this->assertAllAt($this->otherProviderId, self::NEXT_DATE, '10:30:00');
    }

    public function testADraggedBlockThatStaysOnItsDateKeepsAPatientsTracking(): void
    {
        $tracked = $this->track('a', '09:00:00');

        $this->assertTrue($this->store->moveBlockTo(
            $this->found('block'),
            new CalendarSlot(new DateTimeImmutable(self::DATE), '10:30', $this->otherProviderId)
        ));

        $this->assertAllAt($this->otherProviderId, self::DATE, '10:30:00');
        $this->assertSame(
            [['appttime' => '10:30:00']],
            QueryUtils::fetchRecords('SELECT appttime FROM patient_tracker WHERE id = ?', [$tracked])
        );
    }

    public function testTheStopChoicesAreNoneAndOneForEachPatientOnTheList(): void
    {
        $choices = new LegacyChangeChoices(false, 8, 17, 15, null, $this->visitLists);

        $values = static fn (array $options): array => array_map(
            static fn (mixed $option): ?array => $option instanceof ChangeOption ? [$option->value, $option->text] : null,
            $options
        );
        $this->assertSame([['', ''], ['1', '1'], ['2', '2']], $values($choices->options(ChangeField::Stop, $this->found('a'))));
        $this->assertSame([['', '']], $values($choices->options(ChangeField::Stop, $this->found('timed'))), 'on no list');
    }
}
