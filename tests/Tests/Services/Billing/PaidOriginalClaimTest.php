<?php

/**
 * Database tests for finding a payer's earlier payment on an encounter about to be billed to it again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\PaidOriginalClaim;
use OpenEMR\Billing\PayerClaimNumber;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class PaidOriginalClaimTest extends TestCase
{
    private const PID = 99990071;
    private const ENC = 99990171;
    private const PRIMARY = 99990271;
    private const FORMER_PRIMARY = 99990272;
    private const PRIMARY_SESSION = 99990671;
    private const FORMER_SESSION = 99990672;

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO insurance_companies (id, name, cms_id) VALUES (?, ?, ?), (?, ?, ?)',
            [self::PRIMARY, 'TEST TRICARE', 'TT001', self::FORMER_PRIMARY, 'TEST FORMER', 'TF002']
        );
        foreach ([[self::PRIMARY_SESSION, self::PRIMARY], [self::FORMER_SESSION, self::FORMER_PRIMARY]] as [$session, $payer]) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO ar_session (session_id, payer_id, user_id, reference, check_date, deposit_date, pay_total, " .
                "payment_type, adjustment_code, post_to_date, patient_id, payment_method) " .
                "VALUES (?, ?, 1, 'TESTERA', '2026-11-20', '2026-11-20', 0, 'insurance', 'insurance_payment', " .
                "'2026-11-20', ?, 'electronic')",
                [$session, $payer, self::PID]
            );
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testAPayerThatPaidOneLineAndDeniedAnotherIsFoundWithItsClaimNumber(): void
    {
        // 92004 denied, 92060 paid, on one remit.
        $this->post(1, self::PRIMARY_SESSION, '92004', 0.00, 'ICNTRICARE01');
        $this->post(2, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');

        $this->assertEquals(
            new PaidOriginalClaim('TEST TRICARE', 'ICNTRICARE01'),
            PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY)
        );
    }

    public function testAPayerThatOnlyDeniedIsNotFound(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92004', 0.00, 'ICNTRICARE01');

        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY));
    }

    public function testAPaymentThePayerTookBackIsNotFound(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->post(2, self::PRIMARY_SESSION, '92060', -85.00, 'ICNTRICARE02');

        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY));
    }

    public function testADeletedPaymentIsNotCounted(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01', deleted: true);

        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY));
    }

    public function testAPaymentAtAnotherLevelOrFromAnotherCompanyIsNotCounted(): void
    {
        $this->post(1, self::FORMER_SESSION, '92060', 85.00, 'ICNFORMER001');

        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY), 'paid by the former primary');
        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 2, self::FORMER_PRIMARY), 'paid as primary, asked as secondary');
        $this->assertNotNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, self::FORMER_PRIMARY));
    }

    public function testAPaymentPostedByHandIsFoundWithoutAClaimNumber(): void
    {
        // No payer session and no number, as a payment keyed from a paper EOB can be.
        $this->post(1, 0, '92060', 85.00, '');

        $this->assertEquals(
            new PaidOriginalClaim('TEST TRICARE', ''),
            PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY)
        );
    }

    public function testNoPayerIsNotLookedUp(): void
    {
        $this->post(1, 0, '92060', 85.00, '');

        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 0, self::PRIMARY));
        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, 0));
    }

    public function testTheLatestNumberFromThePayerSkipsAnotherCompanysRemit(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01', '2026-11-20 10:00:00');
        $this->post(2, self::PRIMARY_SESSION, '92060', 0.00, 'ICNTRICARE02', '2026-11-25 10:00:00');
        $this->post(3, self::FORMER_SESSION, '92060', 0.00, 'ICNFORMER001', '2026-11-30 10:00:00');

        $this->assertSame('ICNTRICARE02', PayerClaimNumber::latestFrom(self::PID, self::ENC, 1, self::PRIMARY));
        $this->assertSame('', PayerClaimNumber::latestFrom(self::PID, self::ENC, 2, self::PRIMARY));
    }

    public function testTheLogLineNamesThePayerAndTheClaim(): void
    {
        $this->assertSame(
            "*** 'TEST TRICARE' has already paid on this encounter as claim ICNTRICARE01"
            . ' and it is going out as an original claim, not a replacement.',
            (new PaidOriginalClaim('TEST TRICARE', 'ICNTRICARE01'))->logLine()
        );
        $this->assertSame(
            '*** The payer has already paid on this encounter and it is going out as an original claim, not a replacement.',
            (new PaidOriginalClaim('', ''))->logLine()
        );
    }

    public function testTheRowWarningNamesThePayerAndGivesTheClaimNumberWhenThereIsOne(): void
    {
        $this->assertStringContainsString(
            'TEST TRICARE has already paid on this visit as claim ICNTRICARE01.',
            (new PaidOriginalClaim('TEST TRICARE', 'ICNTRICARE01'))->rowWarning()
        );
        $this->assertStringContainsString(
            'TEST TRICARE has already paid on this visit. Billed to it as it is',
            (new PaidOriginalClaim('TEST TRICARE', ''))->rowWarning()
        );
    }

    public function testAnUnbilledRowFindsThePaymentOfThePayerBeingBilled(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->charge('99204', billed: false);
        $insurances = [['provider' => (string) self::PRIMARY], ['provider' => (string) self::FORMER_PRIMARY]];

        $this->assertEquals(
            new PaidOriginalClaim('TEST TRICARE', 'ICNTRICARE01'),
            PaidOriginalClaim::forBillingManagerRow($this->row(), $insurances, 0)
        );
        // With the primary closed the row opens on the secondary, which has paid nothing.
        $this->assertNull(PaidOriginalClaim::forBillingManagerRow($this->row(), $insurances, 1));
        // A level with no insurance opens on the first payer, as a single insurance does.
        $this->assertNotNull(PaidOriginalClaim::forBillingManagerRow($this->row(), $insurances, 2));
        $this->assertNotNull(PaidOriginalClaim::forBillingManagerRow($this->row(), [['provider' => (string) self::PRIMARY]], 1));
    }

    public function testARowWithNoChargesOrNoInsuranceFindsNothing(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->charge('99204', billed: false);
        $insurances = [['provider' => (string) self::PRIMARY]];

        $this->assertNull(PaidOriginalClaim::forBillingManagerRow(['id' => null] + $this->row(), $insurances, 0));
        $this->assertNull(PaidOriginalClaim::forBillingManagerRow($this->row(), [], 0));
    }

    public function testAnEncounterWithEveryChargeBilledFindsNothing(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->charge('92004', billed: true);
        $this->charge('92060', billed: true);
        $insurances = [['provider' => (string) self::PRIMARY]];

        $this->assertNull(PaidOriginalClaim::forBillingManagerRow(['billed' => '1'] + $this->row(), $insurances, 0));
        // A copay line is never billed to the payer, so it does not make the encounter unbilled.
        $this->charge('', billed: false, codeType: 'COPAY');
        $this->assertNull(PaidOriginalClaim::forBillingManagerRow(['billed' => '1'] + $this->row(), $insurances, 0));
    }

    public function testAnUnbilledChargeBesideBilledOnesIsFoundWhenTheRowShownIsABilledOne(): void
    {
        // A charge added to a billed fee sheet: with every billing status listed, a billed line can sort first.
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->charge('92004', billed: true);
        $this->charge('92060', billed: false);
        $insurances = [['provider' => (string) self::PRIMARY]];

        $this->assertNotNull(PaidOriginalClaim::forBillingManagerRow(['billed' => '1'] + $this->row(), $insurances, 0));
    }

    public function testARowMarkedReplacementOrVoidFindsNothing(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->charge('99204', billed: false);
        $insurances = [['provider' => (string) self::PRIMARY]];

        // A form saved by a user who is not a provider (authorized 0) counts: the claim reads it too.
        foreach ([[0, 1, true], [1, 1, false], [2, 1, false], [1, 0, false]] as [$replacementClaim, $authorized, $found]) {
            $this->fileMiscBillingOptions($replacementClaim, $authorized);

            $this->assertSame(
                $found,
                PaidOriginalClaim::forBillingManagerRow($this->row(), $insurances, 0) !== null,
                'replacement_claim ' . $replacementClaim . ', authorized ' . $authorized
            );
        }
    }

    public function testADeletedMiscBillingOptionsFormIsNotRead(): void
    {
        $this->post(1, self::PRIMARY_SESSION, '92060', 85.00, 'ICNTRICARE01');
        $this->charge('99204', billed: false);
        $this->fileMiscBillingOptions(1, 1);
        QueryUtils::sqlStatementThrowException('UPDATE forms SET deleted = 1 WHERE pid = ?', [self::PID]);

        $this->assertNotNull(
            PaidOriginalClaim::forBillingManagerRow($this->row(), [['provider' => (string) self::PRIMARY]], 0)
        );
    }

    public function testMedicarePartBIsNotFoundAfterItPaidOneLineAndDeniedAnother(): void
    {
        $partB = QueryUtils::fetchSingleValue(
            "SELECT id FROM insurance_type_codes WHERE claim_type = 'MB'",
            'id'
        );
        $this->assertIsNumeric($partB);
        QueryUtils::sqlStatementThrowException(
            'UPDATE insurance_companies SET ins_type_code = ? WHERE id = ?',
            [$partB, self::PRIMARY]
        );
        $this->post(1, self::PRIMARY_SESSION, '11721', 44.01, 'ICNMEDICARE01');
        $this->post(2, self::PRIMARY_SESSION, '11720', 0.00, 'ICNMEDICARE01');
        $this->charge('11720', billed: false);

        $this->assertNull(PaidOriginalClaim::find(self::PID, self::ENC, 1, self::PRIMARY));
        $this->assertNull(
            PaidOriginalClaim::forBillingManagerRow($this->row(), [['provider' => (string) self::PRIMARY]], 0)
        );
    }

    private function fileMiscBillingOptions(int $replacementClaim, int $authorized): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_misc_billing_options WHERE pid = ?', [self::PID]);
        $mboId = QueryUtils::sqlInsert(
            'INSERT INTO form_misc_billing_options (date, pid, user, groupname, authorized, activity, replacement_claim) '
            . "VALUES (NOW(), ?, 'admin', 'Default', ?, 1, ?)",
            [self::PID, $authorized, $replacementClaim]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) '
            . "VALUES (NOW(), ?, 'Misc Billing Options', ?, ?, 'admin', 'Default', ?, 0, 'misc_billing_options')",
            [self::ENC, $mboId, self::PID, $authorized]
        );
    }

    /**
     * The row the Billing Manager has for an unbilled encounter with no Misc Billing Options.
     *
     * @return array<string, mixed>
     */
    private function row(): array
    {
        return ['enc_pid' => (string) self::PID, 'enc_encounter' => (string) self::ENC, 'id' => '1', 'billed' => '0'];
    }

    private function charge(string $code, bool $billed, string $codeType = 'CPT4'): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, '
            . 'activity, billed, units, fee, code_text, justify) '
            . "VALUES (NOW(), ?, ?, ?, ?, 1, 1, 'Default', 1, 1, ?, 1, 100.00, 'Test charge', '')",
            [$codeType, $code, self::PID, self::ENC, $billed ? 1 : 0]
        );
    }

    private function post(
        int $sequence,
        int $session,
        string $code,
        float $paid,
        string $icn,
        string $postTime = '2026-11-20 10:00:00',
        bool $deleted = false,
    ): void {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_time, " .
            "post_user, session_id, pay_amount, adj_amount, memo, account_code, post_date, payer_claim_number, deleted) " .
            "VALUES (?, ?, ?, 'CPT4', ?, '', 1, ?, 1, ?, ?, 0, '', 'IPP', '2026-11-20', ?, ?)",
            [
                self::PID,
                self::ENC,
                $sequence,
                $code,
                $postTime,
                $session,
                $paid,
                $icn,
                $deleted ? '2026-11-25 00:00:00' : null,
            ]
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_activity WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_misc_billing_options WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM ar_session WHERE session_id IN (?, ?)',
            [self::PRIMARY_SESSION, self::FORMER_SESSION]
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM insurance_companies WHERE id IN (?, ?)',
            [self::PRIMARY, self::FORMER_PRIMARY]
        );
    }
}
