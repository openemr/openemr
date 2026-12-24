<?php

/**
 * Tests which appointment statuses a MedEx reply (confirmation, callback request) may replace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\MedEx;

use MedExApi\Callback;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// API.php calls error_reporting(0) when loaded; don't let that leak into the rest of the suite.
$errorReportingLevel = error_reporting();
require_once __DIR__ . '/../../../../library/MedEx/API.php';
error_reporting($errorReportingLevel);

final class CallbackApptStatusTest extends TestCase
{
    private const TEST_PID = 9916716;

    protected function setUp(): void
    {
        $this->removeFixtures();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
    }

    /**
     * @return array<string, array{string, string, string, string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function replies(): array
    {
        // status before, reply, reply type, status after, Flow Board entries added
        return [
            'confirmation sets None' => ['-', 'CONFIRMED', 'AVM', 'AVM', 1],
            'confirmation sets Reminder done' => ['*', 'CONFIRMED', 'SMS', 'SMS', 1],
            'confirmation replaces another MedEx status' => ['CALL', 'CONFIRMED', 'EMAIL', 'EMAIL', 1],
            'confirmation keeps Arrived' => ['@', 'CONFIRMED', 'AVM', '@', 0],
            'confirmation keeps Canceled' => ['x', 'CONFIRMED', 'AVM', 'x', 0],
            'confirmation keeps Checked out' => ['>', 'CONFIRMED', 'SMS', '>', 0],
            'repeated confirmation adds nothing' => ['AVM', 'CONFIRMED', 'AVM', 'AVM', 0],
            'callback request sets None' => ['-', 'CALL', 'SMS', 'CALL', 0],
            'callback request keeps Arrived' => ['@', 'CALL', 'SMS', '@', 0],
            'callback request keeps Canceled < 24h' => ['%', 'CALL', 'AVM', '%', 0],
        ];
    }

    #[Test]
    #[DataProvider('replies')]
    public function replyChangesOnlyStatusesTheOfficeHasNotSet(
        string $before,
        string $reply,
        string $type,
        string $after,
        int $trackerEntries
    ): void {
        $eid = $this->addAppointment($before);
        $trackerId = $this->addTracker($eid, $before);

        $response = (new Callback((object) ['curl' => null]))->receive([
            'pc_eid' => (string) $eid,
            'patient_id' => self::TEST_PID,
            'campaign_uid' => 1,
            'M_type' => $type,
            'msg_type' => $type,
            'msg_reply' => $reply,
            'msg_extra' => '',
            'msg_uid' => 1,
            'reply' => $reply,
            'extra' => '',
        ]);

        $this->assertIsArray($response);
        $this->assertSame($type . ' reply', $response['success']);
        $this->assertSame($after, QueryUtils::fetchSingleValue(
            'SELECT pc_apptstatus FROM openemr_postcalendar_events WHERE pc_eid = ?',
            'pc_apptstatus',
            [$eid]
        ));
        $this->assertSame(1 + $trackerEntries, $this->trackerEntryCount($trackerId));
    }

    #[Test]
    public function confirmationWithoutATypeChangesNothing(): void
    {
        $eid = $this->addAppointment('-');

        (new Callback((object) ['curl' => null]))->receive([
            'pc_eid' => (string) $eid,
            'patient_id' => self::TEST_PID,
            'campaign_uid' => 1,
            'M_type' => '',
            'msg_type' => '',
            'msg_reply' => 'CONFIRMED',
            'msg_extra' => '',
            'msg_uid' => 1,
            'reply' => 'CONFIRMED',
            'extra' => '',
        ]);

        $this->assertSame('-', QueryUtils::fetchSingleValue(
            'SELECT pc_apptstatus FROM openemr_postcalendar_events WHERE pc_eid = ?',
            'pc_apptstatus',
            [$eid]
        ));
    }

    #[Test]
    public function replyThatIsNotAnArrayIsIgnored(): void
    {
        $this->assertSame(['success' => 'completed'], (new Callback((object) ['curl' => null]))->receive('not a reply'));
    }

    private function addAppointment(string $status): int
    {
        return (int) QueryUtils::sqlInsert(
            <<<'SQL'
                INSERT INTO openemr_postcalendar_events (
                    pc_pid, pc_apptstatus, pc_eventdate, pc_starttime, pc_multiple
                )
                VALUES (?, ?, CURDATE(), '09:00:00', 0)
                SQL,
            [self::TEST_PID, $status]
        );
    }

    private function addTracker(int $eid, string $status): int
    {
        $trackerId = (int) QueryUtils::sqlInsert(
            <<<'SQL'
                INSERT INTO patient_tracker (
                    date, apptdate, appttime, eid, pid, original_user, encounter, lastseq
                )
                VALUES (NOW(), CURDATE(), '09:00:00', ?, ?, 'phpunit', 0, '1')
                SQL,
            [$eid, self::TEST_PID]
        );
        QueryUtils::sqlInsert(
            <<<'SQL'
                INSERT INTO patient_tracker_element (
                    pt_tracker_id, start_datetime, user, status, seq
                )
                VALUES (?, NOW(), 'phpunit', ?, '1')
                SQL,
            [$trackerId, $status]
        );
        return $trackerId;
    }

    private function trackerEntryCount(int $trackerId): int
    {
        $count = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM patient_tracker_element WHERE pt_tracker_id = ?',
            'n',
            [$trackerId]
        );
        $this->assertIsNumeric($count);
        return (int) $count;
    }

    private function removeFixtures(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
                DELETE pte FROM patient_tracker_element AS pte
                INNER JOIN patient_tracker AS t ON pte.pt_tracker_id = t.id
                WHERE t.pid = ?
                SQL,
            [self::TEST_PID]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_tracker WHERE pid = ?', [self::TEST_PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM medex_outgoing WHERE msg_pid = ?', [self::TEST_PID]);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM openemr_postcalendar_events WHERE pc_pid = ?',
            [self::TEST_PID]
        );
    }
}
