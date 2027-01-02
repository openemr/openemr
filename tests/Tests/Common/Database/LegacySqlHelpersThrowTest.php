<?php

/**
 * Database tests for the helpers in library/sql.inc.php: a query the database
 * rejects throws, so a caller can roll back and carry on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Database;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacySqlHelpersThrowTest extends TestCase
{
    // A temporary table belongs to this connection only, and creating or
    // dropping one doesn't commit an open transaction.
    private const TABLE = 'legacy_sql_helpers_throw_test';
    private const INSERT = 'INSERT INTO `' . self::TABLE . '` (`value`) VALUES (?)';

    protected function setUp(): void
    {
        QueryUtils::sqlStatementThrowException(
            'CREATE TEMPORARY TABLE `' . self::TABLE . '` (`value` VARCHAR(20) NOT NULL PRIMARY KEY) ENGINE=InnoDB',
            [],
            true,
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE IF EXISTS `' . self::TABLE . '`', [], true);
    }

    /**
     * @param \Closure(string, list<string>): mixed $helper
     */
    #[DataProvider('helperProvider')]
    public function testARejectedQueryThrows(\Closure $helper): void
    {
        $sql = 'SELECT `no_such_column` FROM `' . self::TABLE . '` WHERE `value` = ?';

        $caught = null;
        try {
            $helper($sql, ['submitted value']);
        } catch (SqlQueryException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertSame($sql, $caught->getSqlStatement());
        $this->assertStringNotContainsString('no_such_column', $caught->getMessage());
    }

    /**
     * @param \Closure(string, list<string>): mixed $helper
     */
    #[DataProvider('writeHelperProvider')]
    public function testARejectedWriteRollsBackTheTransaction(\Closure $helper): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function () use ($helper): void {
                $helper(self::INSERT, ['same key']);
                $helper(self::INSERT, ['same key']);
            });
        } catch (SqlQueryException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertFalse(QueryUtils::isInTransaction());
        $this->assertSame([], $this->values());

        // The connection still works, so the request can go on.
        $helper(self::INSERT, ['next']);
        $this->assertSame(['next'], $this->values());
    }

    /**
     * @return array<string, array{\Closure(string, list<string>): mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function helperProvider(): array
    {
        return self::writeHelperProvider() + [
            'sqlQuery' => [sqlQuery(...)],
            'sqlQueryNoLog' => [sqlQueryNoLog(...)],
            'sqlQueryCdrEngine' => [sqlQueryCdrEngine(...)],
            'sqlStatementCdrEngine' => [sqlStatementCdrEngine(...)],
        ];
    }

    /**
     * @return array<string, array{\Closure(string, list<string>): mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function writeHelperProvider(): array
    {
        return [
            'sqlStatement' => [sqlStatement(...)],
            'sqlStatementNoLog' => [sqlStatementNoLog(...)],
            'sqlInsert' => [sqlInsert(...)],
            'sqlInsertClean_audit' => [sqlInsertClean_audit(...)],
        ];
    }

    /**
     * @return array<mixed>
     */
    private function values(): array
    {
        return QueryUtils::fetchTableColumn('SELECT `value` FROM `' . self::TABLE . '`', 'value');
    }
}
