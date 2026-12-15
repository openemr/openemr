<?php

/**
 * Statements Sent against the statement log, on the invoice page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\InvoiceStatementHistory;
use OpenEMR\Billing\Statement\StatementLogEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceStatementHistoryTest extends TestCase
{
    /**
     * @return array<string, array{int, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function countsProvider(): array
    {
        return [
            'count matches the log' => [2, 2, false],
            'run counted twice' => [3, 2, true],
            'sent before the log existed, none logged' => [2, 0, false],
            'sent before the log existed, then once more' => [3, 1, true],
            'rebilled: count back to 0, log kept' => [0, 3, false],
            'rebilled, then one more statement' => [1, 4, false],
            'nothing sent' => [0, 0, false],
        ];
    }

    #[DataProvider('countsProvider')]
    public function testCountAboveLog(int $count, int $logged, bool $expected): void
    {
        $entries = [];
        for ($i = 0; $i < $logged; $i++) {
            $entries[] = new StatementLogEntry('2026-11-0' . ($i + 1), 'mail', '40.00', null);
        }

        $this->assertSame($expected, (new InvoiceStatementHistory($count, $entries))->countAboveLog());
    }
}
