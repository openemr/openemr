<?php

/**
 * LegacyRescheduleStore Order #, Stop # and Follow-up Interval Database Test
 *
 * The hover box's Order # and Stop # lines against a real database: a first Order # given to a
 * patient with none numbers the whole list, a value the box showed that is no longer stored
 * writes nothing, and clearing a Stop # stores none and leaves the others' alone.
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
use OpenEMR\Appointment\Reschedule\ChangeField;
use OpenEMR\Appointment\Reschedule\LegacyRescheduleStore;
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;
use OpenEMR\Appointment\Reschedule\StatusTracker;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class LegacyRescheduleStoreListLinesTest extends TestCase
{
    private const MARKER = 'test-fixture-reschedule-list-lines';
    private const DATE = '2031-03-10';
    /** An Office Visit. */
    private const CATEGORY = 5;

    private LegacyRescheduleStore $store;

    /** @var array<string, int> pc_eid of each seeded patient, by name */
    private array $eids = [];

    protected function setUp(): void
    {
        // Before the fixture date, so no patient on it counts as past.
        $visitLists = new VisitListService(clock: new FrozenClock(new DateTimeImmutable('2031-01-01 12:00', new DateTimeZone('UTC'))));
        $listCategory = $visitLists->categoryId();
        $this->assertNotNull($listCategory, 'the Visit List category is installed');
        $this->store = new LegacyRescheduleStore('test', new class implements StatusTracker {
            public function track(int $eventId, string $status): void
            {
            }
        }, $visitLists);

        $providerId = QueryUtils::sqlInsert(
            'INSERT INTO users (username, fname, lname, authorized, active) VALUES (?, ?, ?, 1, 1)',
            [self::MARKER, 'List', 'Lines']
        );
        $this->insertEvent($providerId, $listCategory, '', 28800, null, null);
        $this->eids['a'] = $this->insertEvent($providerId, self::CATEGORY, '1', 0, 1, 1);
        $this->eids['b'] = $this->insertEvent($providerId, self::CATEGORY, '1', 0, 2, 2);
        $this->eids['unnumbered'] = $this->insertEvent($providerId, self::CATEGORY, '1', 0, null, null);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title = ?', [self::MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::MARKER]);
    }

    /**
     * The 09:00 list block (no pid), or a patient on it.
     */
    private function insertEvent(int $providerId, int $categoryId, string $pid, int $duration, ?int $seq, ?int $stop): int
    {
        $onList = $pid !== '';
        return QueryUtils::sqlInsert(
            'INSERT INTO openemr_postcalendar_events (uuid, pc_catid, pc_multiple, pc_aid, pc_pid, pc_title, pc_time, pc_eventDate, pc_endDate,'
            . ' pc_duration, pc_recurrtype, pc_recurrspec, pc_startTime, pc_endTime, pc_eventstatus, pc_facility, pc_apptstatus,'
            . ' pc_visit_list, pc_visit_seq, pc_visit_stop, pc_sharing)'
            . ' VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), ?, 0, ?, ?, ?, NOW(), ?, NULL, ?, 0, \'\', \'09:00:00\', ADDTIME(\'09:00:00\', SEC_TO_TIME(?)), 1, 3, \'-\', ?, ?, ?, 1)',
            [$categoryId, (string) $providerId, $pid, self::MARKER, self::DATE, $duration, $duration, $onList ? 1 : 0, $seq, $stop]
        );
    }

    private function found(string $name): RescheduleAppointment
    {
        $appointment = $this->store->find($this->eids[$name]);
        $this->assertNotNull($appointment, $name . ' is found');
        return $appointment;
    }

    /**
     * Each patient's Order # and Stop #, by name; null is none.
     *
     * @return array<string, array{?int, ?int}>
     */
    private function numbers(): array
    {
        $numbers = [];
        foreach ($this->eids as $name => $eid) {
            $row = QueryUtils::querySingleRow('SELECT pc_visit_seq, pc_visit_stop FROM openemr_postcalendar_events WHERE pc_eid = ?', [$eid]);
            $this->assertIsArray($row);
            $numbers[$name] = [self::numberOrNull($row['pc_visit_seq'] ?? null), self::numberOrNull($row['pc_visit_stop'] ?? null)];
        }
        return $numbers;
    }

    /**
     * A stored number, read as an int whether the driver returns it as one or as a numeric
     * string; SQL NULL stays null.
     */
    private static function numberOrNull(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        self::assertIsInt($number, 'a stored number');
        return $number;
    }

    public function testAFollowupIntervalIsSavedAndClearedOnlyFromWhatIsStored(): void
    {
        $this->assertTrue($this->store->change($this->found('a'), ChangeField::FollowupInterval, '', '4 Wks'));
        $this->assertSame('4 Wks', $this->found('a')->followupInterval);

        $this->assertFalse($this->store->change($this->found('a'), ChangeField::FollowupInterval, '4 wks', '6 wks'), 'case differs');
        $this->assertSame('4 Wks', $this->found('a')->followupInterval);

        $this->assertTrue($this->store->change($this->found('a'), ChangeField::FollowupInterval, '4 Wks', ''));
        $this->assertNull(QueryUtils::fetchSingleValue(
            'SELECT pc_followup_interval FROM openemr_postcalendar_events WHERE pc_eid = ?',
            'pc_followup_interval',
            [$this->eids['a']]
        ));
    }

    public function testALineIsNotChangedOnceTheAppointmentIsAnotherPatients(): void
    {
        $found = $this->found('a');
        // Given to another patient after the box read it.
        QueryUtils::sqlStatementThrowException(
            'UPDATE openemr_postcalendar_events SET pc_pid = ? WHERE pc_eid = ?',
            [(string) ($found->patientId + 1), $this->eids['a']]
        );

        $this->assertFalse($this->store->change($found, ChangeField::FollowupInterval, '', '4 wks'));
        $this->assertSame('', $this->found('a')->followupInterval);
    }

    public function testAFirstOrderNumberNumbersTheWholeList(): void
    {
        $this->assertTrue($this->store->change($this->found('unnumbered'), ChangeField::Order, '', '2'));

        $this->assertSame(
            ['a' => [1, 1], 'b' => [3, 2], 'unnumbered' => [2, null]],
            $this->numbers(),
            'the patient takes #2 and the one there moves down'
        );
    }

    public function testAFirstOrderNumberForAStoredZeroNumbersTheWholeList(): void
    {
        // An Order # of 0 is none too, as the box shows it.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_visit_seq = 0 WHERE pc_eid = ?', [$this->eids['unnumbered']]);

        $this->assertTrue($this->store->change($this->found('unnumbered'), ChangeField::Order, '', '1'));

        $this->assertSame(['a' => [2, 1], 'b' => [3, 2], 'unnumbered' => [1, null]], $this->numbers());
    }

    public function testAnOrderNumberTheBoxShowedThatIsNoLongerStoredWritesNothing(): void
    {
        $a = $this->found('a');
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_visit_seq = 2 WHERE pc_eid = ?', [$this->eids['a']]);
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_visit_seq = 1 WHERE pc_eid = ?', [$this->eids['b']]);

        $this->assertFalse($this->store->change($a, ChangeField::Order, '1', '3'));

        $this->assertSame(['a' => [2, 1], 'b' => [1, 2], 'unnumbered' => [null, null]], $this->numbers());
    }

    public function testAStopNumberTheBoxShowedThatIsNoLongerStoredWritesNothing(): void
    {
        $this->assertFalse($this->store->change($this->found('a'), ChangeField::Stop, '2', '3'));

        $this->assertSame(['a' => [1, 1], 'b' => [2, 2], 'unnumbered' => [null, null]], $this->numbers());
    }

    public function testClearingAStopNumberStoresNoneAndLeavesTheOthers(): void
    {
        $this->assertTrue($this->store->change($this->found('b'), ChangeField::Stop, '2', ''));

        $this->assertSame(['a' => [1, 1], 'b' => [2, null], 'unnumbered' => [null, null]], $this->numbers());
    }
}
