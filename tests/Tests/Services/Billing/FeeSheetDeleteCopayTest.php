<?php

/**
 * Database-backed tests that checking Delete on a Fee Sheet COPAY row actually deletes it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\FeeSheet;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../../../../library/FeeSheet.class.php';

final class FeeSheetDeleteCopayTest extends TestCase
{
    private mixed $savedAuthUserId = null;
    private const PID = 987670;
    private const ENC_ONE = 987671;
    private const ENC_TWO = 987672;

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->savedAuthUserId = $session->get('authUserID');
        $session->set('authUserID', 1);
    }

    protected function tearDown(): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUserID', $this->savedAuthUserId);
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_activity WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_session WHERE patient_id = ?', [self::PID]);
    }

    private function feeSheet(int $encounter): FeeSheet
    {
        $fs = (new ReflectionClass(FeeSheet::class))->newInstanceWithoutConstructor();
        $fs->pid = self::PID;
        $fs->encounter = $encounter;
        return $fs;
    }

    private function seedCopay(int $encounter, string $amount, ?int $sessionId = null): int
    {
        if ($sessionId === null) {
            $sessionId = QueryUtils::sqlInsert(
                "INSERT INTO ar_session (payer_id, user_id, pay_total, payment_type, description, patient_id, payment_method, adjustment_code, post_to_date) "
                . "VALUES (0, 1, ?, 'patient', 'COPAY', ?, '', 'patient_payment', NOW())",
                [$amount, self::PID]
            );
        } else {
            QueryUtils::sqlStatementThrowException(
                'UPDATE ar_session SET pay_total = pay_total + ? WHERE session_id = ?',
                [$amount, $sessionId]
            );
        }
        $rawNextSeq = QueryUtils::fetchSingleValue(
            'SELECT COALESCE(MAX(sequence_no), 0) + 1 AS next_seq FROM ar_activity WHERE pid = ? AND encounter = ?',
            'next_seq',
            [self::PID, $encounter]
        );
        $nextSeq = is_numeric($rawNextSeq) ? (int) $rawNextSeq : 1;
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_time, post_user, session_id, memo, pay_amount, adj_amount, account_code) "
            . "VALUES (?, ?, ?, '', '', '', 0, NOW(), 1, ?, '', ?, '0.00', 'PCP')",
            [self::PID, $encounter, $nextSeq, $sessionId, $amount]
        );
        return $sessionId;
    }

    public function testDeletingSingleEncounterCopaySoftDeletesActivityAndZeroesSessionTotal(): void
    {
        $sessionId = $this->seedCopay(self::ENC_ONE, '25.00');
        $fs = $this->feeSheet(self::ENC_ONE);

        $bill = [
                [
                    'id' => $sessionId,
                    'code_type' => 'COPAY',
                    'code' => '',
                    'price' => '25.00',
                    'del' => '1',
                ],
            ];
        $prod = [];
        $fs->save(
            $bill,
            $prod,
            0,
            0
        );

        $liveCount = self::fetchInt(
            "SELECT COUNT(*) AS cnt FROM ar_activity WHERE pid = ? AND encounter = ? AND session_id = ? AND deleted IS NULL",
            'cnt',
            [self::PID, self::ENC_ONE, $sessionId]
        );
        $this->assertSame(0, $liveCount);

        $payTotal = QueryUtils::fetchSingleValue(
            'SELECT pay_total FROM ar_session WHERE session_id = ?',
            'pay_total',
            [$sessionId]
        );
        $this->assertSame(0.0, (is_numeric($payTotal) ? (float) $payTotal : 0.0));
    }

    public function testDeletingCopayFromSharedSessionReducesPayTotalWithoutZeroingOtherEncounter(): void
    {
        $sessionId = $this->seedCopay(self::ENC_ONE, '20.00');
        $this->seedCopay(self::ENC_TWO, '30.00', $sessionId);

        $fs = $this->feeSheet(self::ENC_ONE);
        $bill = [
                [
                    'id' => $sessionId,
                    'code_type' => 'COPAY',
                    'code' => '',
                    'price' => '20.00',
                    'del' => '1',
                ],
            ];
        $prod = [];
        $fs->save(
            $bill,
            $prod,
            0,
            0
        );

        $encOneLive = self::fetchInt(
            'SELECT COUNT(*) AS cnt FROM ar_activity WHERE pid = ? AND encounter = ? AND session_id = ? AND deleted IS NULL',
            'cnt',
            [self::PID, self::ENC_ONE, $sessionId]
        );
        $encTwoLive = self::fetchInt(
            'SELECT COUNT(*) AS cnt FROM ar_activity WHERE pid = ? AND encounter = ? AND session_id = ? AND deleted IS NULL',
            'cnt',
            [self::PID, self::ENC_TWO, $sessionId]
        );
        $payTotal = QueryUtils::fetchSingleValue(
            'SELECT pay_total FROM ar_session WHERE session_id = ?',
            'pay_total',
            [$sessionId]
        );

        $this->assertSame(0, $encOneLive);
        $this->assertSame(1, $encTwoLive);
        $this->assertSame(30.0, (is_numeric($payTotal) ? (float) $payTotal : 0.0));
    }

    public function testUnsavedDeletedOrZeroCopayCreatesNoRows(): void
    {
        $fs = $this->feeSheet(self::ENC_ONE);
        $bill = [
                ['code_type' => 'COPAY', 'code' => '', 'price' => '15.00', 'del' => '1'],
                ['code_type' => 'COPAY', 'code' => '', 'price' => '0.00'],
            ];
        $prod = [];
        $fs->save(
            $bill,
            $prod,
            0,
            0
        );

        $sessions = self::fetchInt(
            'SELECT COUNT(*) AS cnt FROM ar_session WHERE patient_id = ?',
            'cnt',
            [self::PID]
        );
        $activities = self::fetchInt(
            'SELECT COUNT(*) AS cnt FROM ar_activity WHERE pid = ?',
            'cnt',
            [self::PID]
        );
        $this->assertSame(0, $sessions);
        $this->assertSame(0, $activities);
    }

    /**
     * @param list<mixed> $binds
     */
    private static function fetchInt(string $sql, string $col, array $binds): int
    {
        $val = QueryUtils::fetchSingleValue($sql, $col, $binds);
        return is_numeric($val) ? (int) $val : 0;
    }
}
