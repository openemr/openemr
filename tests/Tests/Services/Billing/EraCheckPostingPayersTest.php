<?php

/**
 * Database tests for EraCheckPosting::choosePayers(): an ERA uploaded with no insurance
 * company posts each check for the one its claims' coverage names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\EraAutoPost\Remittance;
use OpenEMR\Billing\EraAutoPost\RemittanceCheck;
use OpenEMR\Billing\EraCheckPosting;
use OpenEMR\Billing\EraPosting\ClaimPayment;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

class EraCheckPostingPayersTest extends TestCase
{
    /** Synthetic ids, clear of the demo data and of the other ERA tests. */
    private const PID = 99990061;
    private const ENC = 99990161;
    private const PAYER_A = 99990361;
    private const PAYER_B = 99990362;
    private const DOS = '2026-09-15';
    private const CHECK_A = 'UPLOADCHKA';
    private const CHECK_B = 'UPLOADCHKB';
    private const CHECK_DATE = '20261020';

    protected function setUp(): void
    {
        $this->cleanUp();
        // Three patients, one encounter each: two insured by payer A, one by payer B.
        foreach ([self::PAYER_A, self::PAYER_A, self::PAYER_B] as $i => $payer) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO patient_data (pid, uuid, fname, lname, `date`) VALUES (?, ?, 'Anne', 'Upload', NOW())",
                [self::PID + $i, random_bytes(16)]
            );
            QueryUtils::sqlInsert(
                'INSERT INTO form_encounter (pid, encounter, date, last_level_billed, last_level_closed) VALUES (?, ?, ?, 1, 0)',
                [self::PID + $i, self::ENC + $i, self::DOS . ' 00:00:00']
            );
            QueryUtils::sqlInsert(
                "INSERT INTO insurance_data (pid, type, provider, date) VALUES (?, 'primary', ?, '2026-01-01')",
                [self::PID + $i, (string) $payer]
            );
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testEachCheckIsPostedForThePayerItsClaimsHave(): void
    {
        $run = new EraCheckPosting('');
        $run->choosePayers(new Remittance([
            $this->check(self::CHECK_A, [$this->claim(self::CHECK_A, 0), $this->claim(self::CHECK_A, 1)]),
            $this->check(self::CHECK_B, [$this->claim(self::CHECK_B, 2)]),
        ], ''));

        $this->assertSame((string) self::PAYER_A, $run->payerFor(self::CHECK_A, self::CHECK_DATE));
        $this->assertSame((string) self::PAYER_B, $run->payerFor(self::CHECK_B, self::CHECK_DATE));
        // A check the file does not have, or one no claim leads to a payer for, keeps the run's ''.
        $this->assertSame('', $run->payerFor('NOTINFILE', self::CHECK_DATE));
    }

    public function testACheckListedTwiceCountsAllItsClaims(): void
    {
        $run = new EraCheckPosting('');
        // Payer B's one claim comes first, then two of payer A's under the same check.
        $run->choosePayers(new Remittance([
            $this->check(self::CHECK_A, [$this->claim(self::CHECK_A, 2)]),
            $this->check(self::CHECK_A, [$this->claim(self::CHECK_A, 0), $this->claim(self::CHECK_A, 1)]),
        ], ''));

        $this->assertSame((string) self::PAYER_A, $run->payerFor(self::CHECK_A, self::CHECK_DATE));
    }

    public function testARunWithAPayerKeepsItForEveryCheck(): void
    {
        $run = new EraCheckPosting((string) self::PAYER_B);
        $run->choosePayers(new Remittance([
            $this->check(self::CHECK_A, [$this->claim(self::CHECK_A, 0)]),
        ], ''));

        $this->assertSame((string) self::PAYER_B, $run->payerFor(self::CHECK_A, self::CHECK_DATE));
    }

    public function testTheChosenPayerFindsItsSessionAndSeesAnotherPayers(): void
    {
        $sessionA = $this->session(self::CHECK_A, self::PAYER_A);
        $this->session(self::CHECK_A, self::PAYER_B);

        $run = new EraCheckPosting('');
        $run->choosePayers(new Remittance([
            $this->check(self::CHECK_A, [$this->claim(self::CHECK_A, 0)]),
        ], ''));

        $this->assertSame($sessionA, $run->existingSession(self::CHECK_A, self::CHECK_DATE));
        $this->assertSame(['#' . self::PAYER_B], $run->otherPayers(self::CHECK_A, self::CHECK_DATE));
    }

    public function testACheckUploadedBeforeUnderPayerZeroReusesThatSession(): void
    {
        // The upload page posted under payer 0 before each check got its own payer.
        $legacy = $this->session(self::CHECK_A, 0);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_user, "
            . "session_id, pay_amount, adj_amount, account_code) VALUES (?, ?, 1, 'CPT4', '99213', '', 1, 1, ?, 70.00, 0.00, 'IPP')",
            [self::PID, self::ENC, $legacy]
        );

        $run = new EraCheckPosting('');
        $run->choosePayers(new Remittance([
            $this->check(self::CHECK_A, [$this->claim(self::CHECK_A, 0), $this->claim(self::CHECK_A, 1)]),
        ], ''));

        $this->assertSame((string) self::PAYER_A, $run->payerFor(self::CHECK_A, self::CHECK_DATE));
        $this->assertSame($legacy, $run->existingSession(self::CHECK_A, self::CHECK_DATE));
        $this->assertSame([], $run->otherPayers(self::CHECK_A, self::CHECK_DATE));
        $this->assertTrue($run->postedBefore(self::PID, self::ENC, self::CHECK_A, self::CHECK_DATE), 'A claim posted under payer 0 is not posted again');
        $this->assertFalse($run->postedBefore(self::PID + 1, self::ENC + 1, self::CHECK_A, self::CHECK_DATE));

        // The ERA Posting page names its company: a payer-0 session is still another payer's.
        $named = new EraCheckPosting((string) self::PAYER_A);
        $this->assertSame(0, $named->existingSession(self::CHECK_A, self::CHECK_DATE));
        $this->assertSame([''], $named->otherPayers(self::CHECK_A, self::CHECK_DATE));
    }

    public function testADenialIsCheckedForThePayerItWasPostedFor(): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO claims (patient_id, encounter_id, version, payer_id, payer_type, status, process_file) VALUES (?, ?, 1, ?, 1, 7, ?)',
            [self::PID, self::ENC, self::PAYER_A, '99213__CO_16']
        );
        $run = new EraCheckPosting('');

        $this->assertTrue($run->denialRecorded(self::PID, self::ENC, 1, '99213__CO_16', (string) self::PAYER_A));
        $this->assertFalse($run->denialRecorded(self::PID, self::ENC, 1, '99213__CO_16', (string) self::PAYER_B));
        $this->assertFalse($run->denialRecorded(self::PID, self::ENC, 1, '99213__CO_16'));
    }

    private function session(string $checkNumber, int $payerId): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO ar_session (payer_id, user_id, closed, reference, check_date, pay_total, post_to_date, deposit_date, "
            . "patient_id, payment_type, adjustment_code, payment_method) "
            . "VALUES (?, 1, 0, ?, ?, 70.00, '2026-10-21', '2026-10-21', 0, 'insurance', 'insurance_payment', 'electronic')",
            [$payerId, 'ePay - ' . $checkNumber, self::CHECK_DATE]
        );
    }

    /**
     * @param list<ClaimPayment> $claims
     */
    private function check(string $checkNumber, array $claims): RemittanceCheck
    {
        return new RemittanceCheck($checkNumber, self::CHECK_DATE, 70.0 * count($claims), 'TEST PAYER', $claims, 0.0, []);
    }

    /**
     * Patient $i's claim, processed as primary.
     */
    private function claim(string $checkNumber, int $i): ClaimPayment
    {
        return new ClaimPayment(
            checkNumber: $checkNumber,
            checkDate: self::CHECK_DATE,
            productionDate: '20261019',
            ourClaimId: (self::PID + $i) . '-' . (self::ENC + $i),
            claimStatusCode: '1',
            payerClaimId: 'ICN' . $i,
            serviceDate: '20260915',
            patientFirstName: 'ANNE',
            patientLastName: 'UPLOAD',
            warnings: '',
            crossover: 0,
            serviceLines: [],
            paymentAmount: 70.0,
        );
    }

    private function cleanUp(): void
    {
        foreach ([self::PID, self::PID + 1, self::PID + 2] as $pid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM ar_activity WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM claims WHERE patient_id = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [$pid]);
        }
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM ar_session WHERE reference IN (?, ?, ?, ?)',
            [self::CHECK_A, 'ePay - ' . self::CHECK_A, self::CHECK_B, 'ePay - ' . self::CHECK_B]
        );
    }
}
