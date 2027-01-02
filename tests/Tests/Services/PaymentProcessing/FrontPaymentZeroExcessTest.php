<?php

/**
 * Front Payment Zero Excess Tests
 *
 * Posts Invoice Balance payments through interface/patient_file/front_payment.php
 * and checks the ar_activity rows it writes. The page splits a payment across
 * billing lines with floating-point subtraction, so this needs the real page and
 * a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\PaymentProcessing;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\Support\WebUserCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class FrontPaymentZeroExcessTest extends TestCase
{
    /** Synthetic ids, well clear of the demo data and the fixture managers. */
    private const PID = 99990001;
    private const ENC = 99990101;

    protected function setUp(): void
    {
        $this->removeFixtures();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, fname, lname, pubpid) VALUES (?, 'Zero', 'Row', ?)",
            [self::PID, (string) self::PID]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, facility_id) VALUES (?, ?, NOW(), 3)",
            [self::PID, self::ENC]
        );
        // 187.17 + 43.86 = 231.03, and paying both lines leaves 1.4E-14 instead of 0.
        $this->addLine('99213', '187.17');
        $this->addLine('85025', '43.86');
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
    }

    #[Test]
    public function exactPaymentOfEveryLinePostsNoZeroDollarRow(): void
    {
        $this->postInvoiceBalance('231.03');

        $this->assertSame(['43.86', '187.17'], $this->postedAmounts());
    }

    #[Test]
    public function overpaymentStillPostsTheExcessRow(): void
    {
        $this->postInvoiceBalance('235.00');

        $this->assertSame(['3.97', '43.86', '187.17'], $this->postedAmounts());
    }

    #[Test]
    public function partialPaymentPostsOnlyWhatWasPaid(): void
    {
        $this->postInvoiceBalance('200.00');

        $this->assertSame(['43.86', '156.14'], $this->postedAmounts());
    }

    #[Test]
    public function exactPaymentOfTheFirstLinesPostsNoZeroDollarRowOnTheNextLine(): void
    {
        // Lines are paid in code order, so this one is reached with the 1.4E-14 remainder.
        $this->addLine('99999', '50.00');

        $this->postInvoiceBalance('231.03');

        $this->assertSame(['43.86', '187.17'], $this->postedAmounts());
    }

    private function addLine(string $code, string $fee): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO billing (
                date,
                code_type,
                code,
                pid,
                encounter,
                code_text,
                activity,
                fee,
                modifier,
                billed
            ) VALUES (
                NOW(), 'CPT4', ?, ?, ?, 'Test line', 1, ?, '', 1
            )
            SQL,
            [$code, self::PID, self::ENC, $fee]
        );
    }

    private function postInvoiceBalance(string $amount): void
    {
        $process = new Process(WebUserCommand::wrap([
            PHP_BINARY,
            __DIR__ . '/fixtures/front-payment-invoice-balance.php',
            (string) self::PID,
            (string) self::ENC,
            $amount,
        ]), timeout: 60);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString('posted', $process->getOutput());
    }

    /**
     * @return list<string>
     */
    private function postedAmounts(): array
    {
        $amounts = [];
        $result = QueryUtils::sqlStatementThrowException(
            "SELECT pay_amount FROM ar_activity WHERE pid = ? AND encounter = ? AND account_code = 'PP' ORDER BY pay_amount",
            [self::PID, self::ENC]
        );
        while ($row = QueryUtils::fetchArrayFromResultSet($result)) {
            $amounts[] = is_string($row['pay_amount'] ?? null) ? $row['pay_amount'] : '';
        }
        return $amounts;
    }

    private function removeFixtures(): void
    {
        foreach (['ar_activity', 'billing', 'form_encounter', 'patient_data'] as $table) {
            QueryUtils::sqlStatementThrowException("DELETE FROM $table WHERE pid = ?", [self::PID]);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM ar_session WHERE patient_id = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM payments WHERE pid = ?", [self::PID]);
    }
}
