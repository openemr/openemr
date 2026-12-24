<?php

/**
 * Database tests for saving the insurance level an invoice is done with.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing\Invoice;

use OpenEMR\Billing\Invoice\InvoiceLevelClosed;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class InvoiceLevelClosedTest extends TestCase
{
    /** Synthetic ids, clear of the demo data. */
    private const PID = 99990021;
    private const ENC = 99990121;
    private const OTHER_ENC = 99990122;

    protected function setUp(): void
    {
        $this->cleanUp();
        foreach ([self::ENC, self::OTHER_ENC] as $encounter) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO form_encounter (pid, encounter, date, last_level_billed, last_level_closed, stmt_count)'
                . ' VALUES (?, ?, ?, 2, 1, 3)',
                [self::PID, $encounter, '2026-11-02 09:00:00']
            );
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testSavesTheLevelAndKeepsTheStatementCount(): void
    {
        InvoiceLevelClosed::save(self::PID, self::ENC, 2);

        $this->assertSame(['last_level_closed' => 2, 'stmt_count' => 3], $this->levels(self::ENC));
    }

    public function testMovingBackToInsuranceKeepsTheStatementCount(): void
    {
        // Moving an invoice back to its primary to rebill it no longer needs
        // the count set to 0: the Collections Report and the statement list
        // take the category from the open levels.
        InvoiceLevelClosed::save(self::PID, self::ENC, 0);

        $this->assertSame(['last_level_closed' => 0, 'stmt_count' => 3], $this->levels(self::ENC));
    }

    public function testLeavesOtherInvoicesAlone(): void
    {
        InvoiceLevelClosed::save(self::PID, self::ENC, 2);

        $this->assertSame(['last_level_closed' => 1, 'stmt_count' => 3], $this->levels(self::OTHER_ENC));
    }

    /**
     * @return array{last_level_closed: int, stmt_count: int}
     */
    private function levels(int $encounter): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT last_level_closed, stmt_count FROM form_encounter WHERE pid = ? AND encounter = ?',
            [self::PID, $encounter]
        );
        $this->assertIsArray($row);
        $level = $row['last_level_closed'];
        $count = $row['stmt_count'];
        $this->assertIsNumeric($level);
        $this->assertIsNumeric($count);
        return ['last_level_closed' => (int) $level, 'stmt_count' => (int) $count];
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
    }
}
