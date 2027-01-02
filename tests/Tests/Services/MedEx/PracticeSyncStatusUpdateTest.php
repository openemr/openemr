<?php

/**
 * Service tests for MedExApi\Practice::reconcileOutgoingStatusUpdates().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\MedEx;

use MedExApi\Practice;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

class PracticeSyncStatusUpdateTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $previousErrorReporting = error_reporting();
        try {
            require_once __DIR__ . '/../../../../library/MedEx/API.php';
        } finally {
            error_reporting($previousErrorReporting);
        }
    }

    public function testReconcileOutgoingStatusUpdatesBindsOutgoingMsgUid(): void
    {
        $testPid = 9981;
        $cancelledEid = null;
        $futureEid = null;
        $cancelledMsgUid = null;
        $recallMsgUid = null;

        try {
            $cancelledEid = QueryUtils::sqlInsert(
                "INSERT INTO openemr_postcalendar_events (pc_pid, pc_eventDate, pc_apptstatus, pc_title, pc_multiple) VALUES (?, CURDATE(), '*', 'MedEx #16522 cancelled', 0)",
                [$testPid]
            );
            $futureEid = QueryUtils::sqlInsert(
                "INSERT INTO openemr_postcalendar_events (pc_pid, pc_eventDate, pc_apptstatus, pc_title, pc_multiple) VALUES (?, DATE_ADD(CURDATE(), INTERVAL 7 DAY), '-', 'MedEx #16522 future', 0)",
                [$testPid]
            );

            $cancelledMsgUid = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'SMS', 'To Send', '')",
                [(string) $cancelledEid, $testPid]
            );
            $recallMsgUid = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'SMS', 'To Send', '')",
                ['recall_' . $testPid, $testPid]
            );

            $practice = (new \ReflectionClass(Practice::class))->newInstanceWithoutConstructor();
            $tellMedEx = $practice->reconcileOutgoingStatusUpdates();

            $cancelledRow = QueryUtils::querySingleRow(
                "SELECT msg_reply, msg_extra_text FROM medex_outgoing WHERE msg_uid = ?",
                [$cancelledMsgUid]
            );
            $this->assertIsArray($cancelledRow);
            $this->assertSame('DONE', $cancelledRow['msg_reply']);
            $this->assertSame('*', $cancelledRow['msg_extra_text']);

            $recallRow = QueryUtils::querySingleRow(
                "SELECT msg_reply, msg_extra_text FROM medex_outgoing WHERE msg_uid = ?",
                [$recallMsgUid]
            );
            $this->assertIsArray($recallRow);
            $this->assertSame('SCHEDULED', $recallRow['msg_reply']);
            $this->assertSame((string) $futureEid, $recallRow['msg_extra_text']);

            $this->assertArrayHasKey('DELETE_MSG', $tellMedEx);
            $this->assertContains((string) $cancelledEid, $tellMedEx['DELETE_MSG']);
            $this->assertContains('recall_' . $testPid, $tellMedEx['DELETE_MSG']);
        } finally {
            if ($cancelledMsgUid !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM medex_outgoing WHERE msg_uid = ?", [$cancelledMsgUid]);
            }
            if ($recallMsgUid !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM medex_outgoing WHERE msg_uid = ?", [$recallMsgUid]);
            }
            if ($cancelledEid !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM openemr_postcalendar_events WHERE pc_eid = ?", [$cancelledEid]);
            }
            if ($futureEid !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM openemr_postcalendar_events WHERE pc_eid = ?", [$futureEid]);
            }
        }
    }

    public function testRecallScheduledUpdatePreservesNotesAndUpdatesAllQueuedRows(): void
    {
        $testPid = 9982;
        $futureEid = null;
        $noteMsgUid = null;
        $queuedUid1 = null;
        $queuedUid2 = null;

        try {
            $futureEid = QueryUtils::sqlInsert(
                "INSERT INTO openemr_postcalendar_events (pc_pid, pc_eventDate, pc_apptstatus, pc_title, pc_multiple) VALUES (?, DATE_ADD(CURDATE(), INTERVAL 10 DAY), '-', 'MedEx #16522 recall note', 0)",
                [$testPid]
            );
            $recallKey = 'recall_' . $testPid;
            $noteMsgUid = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'NOTES', '1', 'Patient called to reschedule')",
                [$recallKey, $testPid]
            );
            $queuedUid1 = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'SMS', 'To Send', '')",
                [$recallKey, $testPid]
            );
            $queuedUid2 = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'EMAIL', 'To Send', '')",
                [$recallKey, $testPid]
            );

            $practice = (new \ReflectionClass(Practice::class))->newInstanceWithoutConstructor();
            $tellMedEx = $practice->reconcileOutgoingStatusUpdates();

            $noteRow = QueryUtils::querySingleRow(
                "SELECT msg_reply, msg_extra_text FROM medex_outgoing WHERE msg_uid = ?",
                [$noteMsgUid]
            );
            $this->assertIsArray($noteRow);
            $this->assertSame('1', $noteRow['msg_reply']);
            $this->assertSame('Patient called to reschedule', $noteRow['msg_extra_text']);

            foreach ([$queuedUid1, $queuedUid2] as $uid) {
                $queuedRow = QueryUtils::querySingleRow(
                    "SELECT msg_reply, msg_extra_text FROM medex_outgoing WHERE msg_uid = ?",
                    [$uid]
                );
                $this->assertIsArray($queuedRow);
                $this->assertSame('SCHEDULED', $queuedRow['msg_reply']);
                $this->assertSame((string) $futureEid, $queuedRow['msg_extra_text']);
            }

            $this->assertArrayHasKey('DELETE_MSG', $tellMedEx);
            $matches = array_filter(
                $tellMedEx['DELETE_MSG'],
                static fn (mixed $v): bool => $v === $recallKey
            );
            $this->assertCount(1, $matches);
        } finally {
            foreach ([$noteMsgUid, $queuedUid1, $queuedUid2] as $uid) {
                if ($uid !== null) {
                    QueryUtils::sqlStatementThrowException("DELETE FROM medex_outgoing WHERE msg_uid = ?", [$uid]);
                }
            }
            if ($futureEid !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM openemr_postcalendar_events WHERE pc_eid = ?", [$futureEid]);
            }
        }
    }

    public function testCollectPendingWithdrawalsKeepsRowsRetryableUntilApplied(): void
    {
        $testPid = 9983;
        $cancelledEid = null;
        $futureEid = null;
        $cancelledMsgUid = null;
        $recallMsgUid = null;

        try {
            $cancelledEid = QueryUtils::sqlInsert(
                "INSERT INTO openemr_postcalendar_events (pc_pid, pc_eventDate, pc_apptstatus, pc_title, pc_multiple) VALUES (?, CURDATE(), '*', 'MedEx #16522 retryable cancelled', 0)",
                [$testPid]
            );
            $futureEid = QueryUtils::sqlInsert(
                "INSERT INTO openemr_postcalendar_events (pc_pid, pc_eventDate, pc_apptstatus, pc_title, pc_multiple) VALUES (?, DATE_ADD(CURDATE(), INTERVAL 7 DAY), '-', 'MedEx #16522 retryable future', 0)",
                [$testPid]
            );
            $cancelledMsgUid = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'SMS', 'To Send', '')",
                [(string) $cancelledEid, $testPid]
            );
            $recallMsgUid = QueryUtils::sqlInsert(
                "INSERT INTO medex_outgoing (msg_pc_eid, msg_pid, msg_type, msg_reply, msg_extra_text) VALUES (?, ?, 'SMS', 'To Send', '')",
                ['recall_' . $testPid, $testPid]
            );

            $practice = (new \ReflectionClass(Practice::class))->newInstanceWithoutConstructor();
            $pending = $practice->collectPendingOutgoingWithdrawals();

            $this->assertContains((string) $cancelledEid, $pending['DELETE_MSG']);
            $this->assertContains('recall_' . $testPid, $pending['DELETE_MSG']);

            // Before remote withdrawal succeeds, rows stay queued so a later sync retries them.
            $beforeCancelled = QueryUtils::querySingleRow(
                "SELECT msg_reply FROM medex_outgoing WHERE msg_uid = ?",
                [$cancelledMsgUid]
            );
            $beforeRecall = QueryUtils::querySingleRow(
                "SELECT msg_reply FROM medex_outgoing WHERE msg_uid = ?",
                [$recallMsgUid]
            );
            $this->assertIsArray($beforeCancelled);
            $this->assertSame('To Send', $beforeCancelled['msg_reply']);
            $this->assertIsArray($beforeRecall);
            $this->assertSame('To Send', $beforeRecall['msg_reply']);

            $practice->applyPendingOutgoingWithdrawals($pending);

            $afterCancelled = QueryUtils::querySingleRow(
                "SELECT msg_reply, msg_extra_text FROM medex_outgoing WHERE msg_uid = ?",
                [$cancelledMsgUid]
            );
            $afterRecall = QueryUtils::querySingleRow(
                "SELECT msg_reply, msg_extra_text FROM medex_outgoing WHERE msg_uid = ?",
                [$recallMsgUid]
            );
            $this->assertIsArray($afterCancelled);
            $this->assertSame('DONE', $afterCancelled['msg_reply']);
            $this->assertSame('*', $afterCancelled['msg_extra_text']);
            $this->assertIsArray($afterRecall);
            $this->assertSame('SCHEDULED', $afterRecall['msg_reply']);
            $this->assertSame((string) $futureEid, $afterRecall['msg_extra_text']);
        } finally {
            foreach ([$cancelledMsgUid, $recallMsgUid] as $uid) {
                if ($uid !== null) {
                    QueryUtils::sqlStatementThrowException("DELETE FROM medex_outgoing WHERE msg_uid = ?", [$uid]);
                }
            }
            foreach ([$cancelledEid, $futureEid] as $eid) {
                if ($eid !== null) {
                    QueryUtils::sqlStatementThrowException("DELETE FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
                }
            }
        }
    }
}
