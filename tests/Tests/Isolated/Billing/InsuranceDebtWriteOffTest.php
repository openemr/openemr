<?php

/**
 * Clear Insurance Debt: which service lines are written off, and by how much.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\InsuranceDebtWriteOff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InsuranceDebtWriteOffTest extends TestCase
{
    /**
     * Lines as InvoiceSummary::arGetInvoiceSummary() keys them: code[:modifier],
     * "Copay" and "Claim level" for rows with no code, PROD:<id> for products.
     *
     * @return array<string, array{array<array-key, array<string, float|string>>, list<array{code: string, codeType: string, amount: string}>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function linesProvider(): array
    {
        return [
            'each line owes: each written off' => [
                ['99213' => ['bal' => 40.0, 'code_type' => 'CPT4'], '36415:QW' => ['bal' => 12.5, 'code_type' => 'CPT4']],
                [
                    ['code' => '99213', 'codeType' => 'CPT4', 'amount' => '40.00'],
                    ['code' => '36415:QW', 'codeType' => 'CPT4', 'amount' => '12.50'],
                ],
            ],
            'paid lines are skipped' => [
                ['99213' => ['bal' => 0.0, 'code_type' => 'CPT4'], '81002' => ['bal' => 8.0, 'code_type' => 'CPT4']],
                [['code' => '81002', 'codeType' => 'CPT4', 'amount' => '8.00']],
            ],
            'unapplied copay: invoice balance, first lines first' => [
                [
                    '99213' => ['bal' => 40.0, 'code_type' => 'CPT4'],
                    '36415' => ['bal' => 10.0, 'code_type' => 'CPT4'],
                    'Copay' => ['bal' => -20.0],
                ],
                [
                    ['code' => '99213', 'codeType' => 'CPT4', 'amount' => '30.00'],
                ],
            ],
            'overpaid line lowers the total' => [
                ['99213' => ['bal' => 40.0, 'code_type' => 'CPT4'], '36415' => ['bal' => -5.0, 'code_type' => 'CPT4']],
                [['code' => '99213', 'codeType' => 'CPT4', 'amount' => '35.00']],
            ],
            'invoice in credit: nothing' => [
                ['99213' => ['bal' => 10.0, 'code_type' => 'CPT4'], 'Claim level' => ['bal' => -15.0]],
                [],
            ],
            'no service line owes: nothing' => [
                ['PROD:4' => ['bal' => 25.0], 'Claim level' => ['bal' => 5.0]],
                [],
            ],
            'cents survive float sums' => [
                ['99213' => ['bal' => 0.1 + 0.2, 'code_type' => 'CPT4'], 'G0008' => ['bal' => '19.99', 'code_type' => 'HCPCS']],
                [
                    ['code' => '99213', 'codeType' => 'CPT4', 'amount' => '0.30'],
                    ['code' => 'G0008', 'codeType' => 'HCPCS', 'amount' => '19.99'],
                ],
            ],
            'no lines' => [[], []],
        ];
    }

    /**
     * @param array<array-key, array<string, float|string>> $lines
     * @param list<array{code: string, codeType: string, amount: string}> $expected
     */
    #[DataProvider('linesProvider')]
    public function testAmounts(array $lines, array $expected): void
    {
        $this->assertSame($expected, InsuranceDebtWriteOff::amounts($lines));
    }
}
