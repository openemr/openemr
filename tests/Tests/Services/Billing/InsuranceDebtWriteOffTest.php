<?php

/**
 * Database tests for Clear Insurance Debt: two invoices due from different
 * plans and levels, each written off against its own lines and plan.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Billing\InsuranceDebtWriteOff;
use OpenEMR\Billing\InvoiceSummary;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

class InsuranceDebtWriteOffTest extends TestCase
{
    /** Synthetic ids, clear of the demo data. */
    private const PID = 99990031;
    private const DUE_PRIMARY = 99990131;
    private const DUE_SECONDARY = 99990132;
    private const PRIMARY_PLAN = 99990231;
    private const SECONDARY_PLAN = 99990232;
    private const DATE = '2026-12-14';

    protected function setUp(): void
    {
        $this->cleanUp();
        // Due from the primary: 100.00 on 99213, nothing paid.
        $this->addInvoice(self::DUE_PRIMARY, 0, ['99213' => '100.00']);
        // Due from the secondary: 100.00 + 20.00, the primary paid 60.00 + 20.00.
        $this->addInvoice(self::DUE_SECONDARY, 1, ['99214' => '100.00', '36415' => '20.00']);
        $this->addActivity(self::DUE_SECONDARY, '99214', 1, '60.00');
        $this->addActivity(self::DUE_SECONDARY, '36415', 1, '20.00');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testEachInvoiceIsWrittenOffForItsOwnPlanAndLines(): void
    {
        $this->clear(self::DUE_PRIMARY, self::PRIMARY_PLAN, 1);
        $this->clear(self::DUE_SECONDARY, self::SECONDARY_PLAN, 2);

        $this->assertSame([
            [self::DUE_PRIMARY, '99213', 1, '100.00', self::PRIMARY_PLAN, InsuranceDebtWriteOff::REASON],
            [self::DUE_SECONDARY, '99214', 2, '40.00', self::SECONDARY_PLAN, InsuranceDebtWriteOff::REASON],
        ], $this->writeOffs());
        $this->assertSame(1, $this->lastLevelClosed(self::DUE_PRIMARY));
        $this->assertSame(2, $this->lastLevelClosed(self::DUE_SECONDARY));
        $this->assertSame(0.0, $this->balance(self::DUE_PRIMARY));
        $this->assertSame(0.0, $this->balance(self::DUE_SECONDARY));
    }

    public function testNothingIsPostedWithoutAPlan(): void
    {
        InsuranceDebtWriteOff::post(self::PID, self::DUE_PRIMARY, 0, 1, [['code' => '99213', 'codeType' => 'CPT4', 'amount' => '100.00']], self::DATE, 1);

        $this->assertSame([], $this->writeOffs());
        $this->assertSame(0, $this->lastLevelClosed(self::DUE_PRIMARY));
    }

    public function testNothingIsPostedWhenTheLevelCannotBeClosed(): void
    {
        // Another connection holds the visit's row, so the last write, the level, times out.
        $other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
        $timeout = self::int(QueryUtils::fetchSingleValue('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', 'seconds'));
        QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        try {
            $other->fetchOne(
                'SELECT id FROM form_encounter WHERE pid = ? AND encounter = ? FOR UPDATE',
                [self::PID, self::DUE_PRIMARY]
            );
            $failed = false;
            try {
                $this->clear(self::DUE_PRIMARY, self::PRIMARY_PLAN, 1);
            } catch (SqlQueryException) {
                $failed = true;
            }
        } finally {
            $other->rollBack();
            $other->close();
            QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }

        $this->assertTrue($failed, 'the level update should have timed out');
        $this->assertSame([], $this->writeOffs());
        $this->assertSame(100.0, $this->balance(self::DUE_PRIMARY));

        // A second try, with the row free, clears it.
        $this->clear(self::DUE_PRIMARY, self::PRIMARY_PLAN, 1);
        $this->assertSame(0.0, $this->balance(self::DUE_PRIMARY));
        $this->assertSame(1, $this->lastLevelClosed(self::DUE_PRIMARY));
    }

    private function clear(int $encounter, int $plan, int $level): void
    {
        InsuranceDebtWriteOff::post(
            self::PID,
            $encounter,
            $plan,
            $level,
            InsuranceDebtWriteOff::amounts(InvoiceSummary::arGetInvoiceSummary(self::PID, $encounter)),
            self::DATE,
            1,
        );
    }

    /**
     * @param array<array-key, string> $fees code => fee
     */
    private function addInvoice(int $encounter, int $lastLevelClosed, array $fees): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO form_encounter (pid, encounter, date, last_level_billed, last_level_closed, stmt_count)'
            . ' VALUES (?, ?, ?, 2, ?, 0)',
            [self::PID, $encounter, '2026-11-02 09:00:00', $lastLevelClosed]
        );
        foreach ($fees as $code => $fee) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO billing (date, code_type, code, pid, provider_id, encounter, fee, units, activity, billed, authorized)'
                . " VALUES ('2026-11-02', 'CPT4', ?, ?, 1, ?, ?, 1, 1, 1, 1)",
                [(string) $code, self::PID, $encounter, $fee]
            );
        }
    }

    private function addActivity(int $encounter, string $code, int $payerType, string $paid): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, payer_type, post_time, post_user,'
            . " session_id, pay_amount, adj_amount, modified_time, memo) VALUES (?, ?, ?, 'CPT4', ?, ?, NOW(), 1, 0, ?, 0, NOW(), '')",
            [self::PID, $encounter, $code === '99214' ? 1 : 2, $code, $payerType, $paid]
        );
    }

    /**
     * @return list<array{int, string, int, string, int, string}> encounter, code, payer type, amount, plan, memo
     */
    private function writeOffs(): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    a.encounter,
                    a.code,
                    a.payer_type,
                    a.adj_amount,
                    s.payer_id,
                    a.memo
                FROM ar_activity AS a
                INNER JOIN ar_session AS s ON a.session_id = s.session_id
                WHERE a.pid = ? AND a.adj_amount != 0
                ORDER BY a.encounter, a.code
                SQL,
            [self::PID]
        );
        $writeOffs = [];
        foreach ($rows as $row) {
            $writeOffs[] = [
                self::int($row['encounter'] ?? null),
                is_string($row['code'] ?? null) ? $row['code'] : '',
                self::int($row['payer_type'] ?? null),
                is_string($row['adj_amount'] ?? null) ? $row['adj_amount'] : '',
                self::int($row['payer_id'] ?? null),
                is_string($row['memo'] ?? null) ? $row['memo'] : '',
            ];
        }
        return $writeOffs;
    }

    private function lastLevelClosed(int $encounter): int
    {
        return self::int(QueryUtils::fetchSingleValue(
            'SELECT last_level_closed FROM form_encounter WHERE pid = ? AND encounter = ?',
            'last_level_closed',
            [self::PID, $encounter]
        ));
    }

    private function balance(int $encounter): float
    {
        $balance = 0.0;
        foreach (InvoiceSummary::arGetInvoiceSummary(self::PID, $encounter) as $line) {
            $owed = is_array($line) ? ($line['bal'] ?? null) : null;
            $balance += is_numeric($owed) ? (float) $owed : 0.0;
        }
        return round($balance, 2);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM ar_session WHERE reference = ? AND payer_id IN (?, ?)',
            [InsuranceDebtWriteOff::REASON, self::PRIMARY_PLAN, self::SECONDARY_PLAN]
        );
        foreach (['ar_activity', 'billing', 'form_encounter'] as $table) {
            QueryUtils::sqlStatementThrowException("DELETE FROM $table WHERE pid = ?", [self::PID]);
        }
    }
}
