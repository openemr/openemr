<?php

/**
 * Tests for ForbiddenTransactionControlRule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use OpenEMR\PHPStan\Rules\ForbiddenTransactionControlRule;
use OpenEMR\PHPStan\Rules\Sql\SqlSinkResolver;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ForbiddenTransactionControlRule>
 */
final class ForbiddenTransactionControlRuleTest extends RuleTestCase
{
    private const BY_HAND = ' starts or ends a transaction level by hand. Use QueryUtils::inTransaction(), which also ends the level when an exception escapes.';

    private const BY_HAND_TIP = 'A level begun by hand stays open, or commits part of its work, when an exception or an early return skips its commit or rollback.';

    private const BEHIND = ' controls the transaction behind the database layer. Use QueryUtils::inTransaction(), so the transaction nests inside a caller\'s.';

    private const BEHIND_TIP = 'The database layer can\'t see it: a BEGIN or LOCK TABLES commits the caller\'s open transaction, and a COMMIT or ROLLBACK ends it while the caller still thinks it is open.';

    protected function getRule(): Rule
    {
        return new ForbiddenTransactionControlRule(new SqlSinkResolver());
    }

    public function testFlagsEveryWayToControlATransactionOutsideQueryUtils(): void
    {
        $byHand = [
            25 => 'BeginTrans',
            26 => 'CommitTrans',
            27 => 'RollbackTrans',
            28 => 'StartTrans',
            29 => 'FailTrans',
            30 => 'CompleteTrans',
            31 => 'RowLock',
            32 => 'SetTransactionMode',
            33 => 'BeginTrans',
            36 => 'sqlBeginTrans',
            37 => 'sqlCommitTrans',
            38 => 'sqlRollbackTrans',
            39 => 'QueryUtils::startTransaction',
            40 => 'QueryUtils::commitTransaction',
            41 => 'QueryUtils::rollbackTransaction',
            79 => 'BeginTrans',
        ];
        $mysqli = [
            44 => 'begin_transaction',
            45 => 'commit',
            46 => 'rollback',
            47 => 'autocommit',
            48 => 'savepoint',
            49 => 'release_savepoint',
            50 => 'mysqli_begin_transaction',
            51 => 'mysqli_commit',
            52 => 'mysqli_rollback',
            53 => 'mysqli_autocommit',
            54 => 'mysqli_savepoint',
            55 => 'mysqli_release_savepoint',
            80 => 'commit',
        ];
        $statements = [
            58 => 'BEGIN',
            59 => 'BEGIN WORK',
            60 => 'START TRANSACTION',
            61 => 'COMMIT',
            62 => 'ROLLBACK',
            63 => 'SAVEPOINT',
            64 => 'RELEASE SAVEPOINT',
            65 => 'SET AUTOCOMMIT',
            66 => 'SET SESSION AUTOCOMMIT',
            67 => 'SET @@SESSION.AUTOCOMMIT',
            68 => 'SET TRANSACTION',
            69 => 'LOCK TABLES',
            70 => 'LOCK TABLES',
            71 => 'UNLOCK TABLES',
            72 => 'XA',
            74 => 'COMMIT',
            75 => 'COMMIT',
            76 => 'ROLLBACK',
            77 => 'START TRANSACTION',
            78 => 'BEGIN',
            81 => 'ROLLBACK',
            82 => 'COMMIT',
            83 => 'START TRANSACTION',
            84 => 'BEGIN',
            85 => 'BEGIN',
            86 => 'BEGIN',
            87 => 'BEGIN WORK',
            88 => 'BEGIN',
            89 => 'BEGIN WORK',
            90 => 'BEGIN',
            91 => 'START TRANSACTION',
            92 => 'BEGIN WORK',
            93 => 'COMMIT',
        ];

        $expected = [];
        foreach ($byHand as $line => $call) {
            $expected[] = [$call . '()' . self::BY_HAND, $line, self::BY_HAND_TIP];
        }
        foreach ($mysqli as $line => $call) {
            $expected[] = [$call . '()' . self::BEHIND, $line, self::BEHIND_TIP];
        }
        foreach ($statements as $line => $statement) {
            $expected[] = ['A ' . $statement . ' statement sent as a query' . self::BEHIND, $line, self::BEHIND_TIP];
        }
        usort($expected, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        $this->analyse([__DIR__ . '/data/transaction_control_usage.php'], $expected);
    }

    public function testTheClassesThatImplementTransactionsAreNotChecked(): void
    {
        $this->analyse([dirname(__DIR__, 4) . '/library/ADODB_mysqli_log.php'], []);
    }
}
