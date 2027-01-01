<?php

/**
 * Database-backed tests for the rows of the day sheet report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cyril Beslay <cicoub13@users.noreply.github.com>
 * @copyright Copyright (c) 2027 Cyril Beslay
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing\DaySheet;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Billing\DaySheet\DaySheetReportService;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DaySheetReportServiceTest extends TestCase
{
    private const FIRST_PID = 900000011;

    private const SECOND_PID = 900000012;

    // A day that neither the demo data nor another test uses, so the payment queries find only the fixtures.
    private const DAY = 'form_encounter.date|between|2031-05-06 00:00:00|2031-05-06 23:59:59';

    private DeprecationMode $originalMode;

    private mixed $originalCriteria;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
        $this->originalCriteria = $_REQUEST['final_this_page_criteria'] ?? null;
        $this->deleteFixtureRows();

        foreach ([self::FIRST_PID => 'Zimmer', self::SECOND_PID => 'Abbott'] as $pid => $lastName) {
            QueryUtils::sqlInsert(
                "INSERT INTO patient_data (pid, pubpid, lname, fname, mname) VALUES (?, ?, ?, 'Daysheet', '')",
                [$pid, (string) $pid, $lastName]
            );
            QueryUtils::sqlInsert(
                "INSERT INTO form_encounter (pid, encounter, date) VALUES (?, ?, '2031-05-06 09:00:00')",
                [$pid, $pid]
            );
        }
        $_REQUEST['final_this_page_criteria'] = [self::DAY];
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
        $this->deleteFixtureRows();
        if ($this->originalCriteria === null) {
            unset($_REQUEST['final_this_page_criteria']);
        } else {
            $_REQUEST['final_this_page_criteria'] = $this->originalCriteria;
        }
    }

    #[Test]
    public function chargesComeFirstThenPatientPaymentsThenInsurancePayments(): void
    {
        $this->addPayment(self::SECOND_PID, 2, 1, '30.00', '4.00');
        $this->addPayment(self::SECOND_PID, 1, 0, '20.00', '3.00');
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00');
        $this->addCharge(self::SECOND_PID, 'CPT4', '50.00');

        $rows = DaySheetReportService::fetchRows('%');

        $this->assertSame(
            [
                ['CPT4', 'Abbott Daysheet', '2031-05-06'],
                ['CPT4', 'Zimmer Daysheet', '2031-05-06'],
                ['Patient Payment', 'Abbott Daysheet', '2031-05-06'],
                ['Insurance Payment', 'Abbott Daysheet', '2031-05-06'],
            ],
            array_map(static fn (array $row): array => [$row['code_type'], $row['fulname'], $row['date']], $rows)
        );
        $this->assertEquals(['50.00', '100.00'], [$rows[0]['fee'], $rows[1]['fee']]);
        $this->assertEquals(['20.00', '3.00'], [$rows[2]['pat_code'], $rows[2]['pat_adjust_dollar']]);
        $this->assertEquals(['30.00', '4.00'], [$rows[3]['ins_code'], $rows[3]['ins_adjust_dollar']]);
    }

    #[Test]
    public function theCodeTypeLimitsTheChargesButNotThePayments(): void
    {
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00');
        $this->addCharge(self::FIRST_PID, 'HCPCS', '40.00');
        $this->addPayment(self::FIRST_PID, 1, 0, '20.00', '0.00');

        $this->assertSame(['HCPCS', 'Patient Payment'], $this->codeTypes(DaySheetReportService::fetchRows('HCPCS')));
    }

    #[Test]
    public function freeAndInactiveChargesAndDeletedPaymentsAreLeftOut(): void
    {
        $this->addCharge(self::FIRST_PID, 'CPT4', '0.00');
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00', active: 0);
        $this->addPayment(self::FIRST_PID, 1, 0, '20.00', '0.00', deleted: '2031-05-06 12:00:00');

        $this->assertSame([], DaySheetReportService::fetchRows('%'));
    }

    #[Test]
    public function theBillingStatusCriterionLimitsTheCharges(): void
    {
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00');
        $_REQUEST['final_this_page_criteria'] = [self::DAY, 'billing.billed|=|1'];
        $this->assertSame([], DaySheetReportService::fetchRows('%'));

        $_REQUEST['final_this_page_criteria'] = [self::DAY, 'billing.billed|=|0'];
        $this->assertSame(['CPT4'], $this->codeTypes(DaySheetReportService::fetchRows('%')));
    }

    #[Test]
    public function theUserCriterionLimitsChargesAndPayments(): void
    {
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00');
        $this->addPayment(self::FIRST_PID, 1, 0, '20.00', '0.00');

        $_REQUEST['final_this_page_criteria'] = [self::DAY, 'billing.user|=|1'];
        $this->assertSame(['CPT4', 'Patient Payment'], $this->codeTypes(DaySheetReportService::fetchRows('%')));

        $_REQUEST['final_this_page_criteria'] = [self::DAY, 'billing.user|=|2'];
        $this->assertSame([], DaySheetReportService::fetchRows('%'));
    }

    #[Test]
    public function thePatientCriterionLimitsOnlyTheCharges(): void
    {
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00');
        $this->addCharge(self::SECOND_PID, 'HCPCS', '40.00');
        $this->addPayment(self::SECOND_PID, 1, 0, '20.00', '0.00');

        $_REQUEST['final_this_page_criteria'] = [self::DAY, 'form_encounter.pid|=|' . self::FIRST_PID];
        $this->assertSame(['CPT4', 'Patient Payment'], $this->codeTypes(DaySheetReportService::fetchRows('%')));
    }

    /**
     * @deprecated since 8.7.0; delete this test with the functions of library/daysheet.inc.php.
     */
    #[Test]
    public function legacyFunctionsDelegateToTheService(): void
    {
        $this->addCharge(self::FIRST_PID, 'CPT4', '100.00');
        $this->addCharge(self::SECOND_PID, 'CPT4', '50.00');
        $this->addPayment(self::FIRST_PID, 1, 0, '20.00', '0.00');
        $rows = DaySheetReportService::fetchRows('%');

        [$legacyRows, $legacySorted, $legacyDescending, $legacyNoRows, $legacyNotAnArray] = $this->withDeprecations(
            static fn (): array => [
                getBillsBetweendayReport('%'),
                array_natsort($rows, 'pid', 'fulname', 'asc'),
                array_natsort($rows, 'pid', 'fulname', 'desc'),
                array_natsort([], 'pid', 'fulname'),
                array_natsort(false, 'pid', 'fulname'),
            ],
            [
                'Deprecated: getBillsBetweendayReport() is deprecated; use ' . DaySheetReportService::class . '::fetchRows().',
                ...array_fill(0, 4, 'Deprecated: array_natsort() is deprecated; use ' . DaySheetReportService::class . '::sortGroups().'),
            ]
        );

        $this->assertSame($rows, $legacyRows);
        $this->assertSame(DaySheetReportService::sortGroups($rows, 'pid', 'fulname'), $legacySorted);
        $this->assertSame(DaySheetReportService::sortGroups($rows, 'pid', 'fulname', true), $legacyDescending);
        $this->assertNotSame($legacySorted, $legacyDescending);
        $this->assertSame([], $legacyNoRows);
        $this->assertFalse($legacyNotAnArray);
    }

    /**
     * @deprecated since 8.7.0; delete this test with getBillsBetweendayReport().
     */
    #[Test]
    public function legacyReportFunctionReturnsFalseWithoutRows(): void
    {
        [$legacyRows] = $this->withDeprecations(
            static fn (): array => [getBillsBetweendayReport('%')],
            ['Deprecated: getBillsBetweendayReport() is deprecated; use ' . DaySheetReportService::class . '::fetchRows().']
        );

        $this->assertFalse($legacyRows);
    }

    /**
     * Runs $call with its deprecation notices collected instead of thrown, and checks them.
     *
     * @param \Closure(): list<mixed> $call
     * @param list<string> $expected
     * @return list<mixed>
     */
    private function withDeprecations(\Closure $call, array $expected): array
    {
        $deprecations = [];
        Deprecation::$mode = DeprecationMode::Warning;
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }
        $this->assertSame($expected, $deprecations);

        return $result;
    }

    /**
     * @param list<array<mixed>> $rows
     * @return list<mixed>
     */
    private function codeTypes(array $rows): array
    {
        return array_column($rows, 'code_type');
    }

    private function addCharge(int $pid, string $codeType, string $fee, int $active = 1): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO billing (pid, encounter, date, code_type, code, fee, units, billed, activity, authorized, user) " .
            "VALUES (?, ?, '2031-05-06 09:00:00', ?, '99213', ?, 1, 0, ?, 1, 1)",
            [$pid, $pid, $codeType, $fee, $active]
        );
    }

    private function addPayment(
        int $pid,
        int $sequence,
        int $payerType,
        string $paid,
        string $adjusted,
        ?string $deleted = null
    ): void {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code, payer_type, post_time, post_user, session_id, " .
            "pay_amount, adj_amount, modified_time, follow_up, account_code, deleted) " .
            "VALUES (?, ?, ?, '', ?, '2031-05-06 10:00:00', 1, 0, ?, ?, '2031-05-06 10:00:00', 'n', 'PP', ?)",
            [$pid, $pid, $sequence, $payerType, $paid, $adjusted, $deleted]
        );
    }

    private function deleteFixtureRows(): void
    {
        foreach (['ar_activity', 'billing', 'form_encounter', 'patient_data'] as $table) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM `$table` WHERE pid IN (?, ?)",
                [self::FIRST_PID, self::SECOND_PID]
            );
        }
    }
}
