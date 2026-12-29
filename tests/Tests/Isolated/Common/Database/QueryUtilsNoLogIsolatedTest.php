<?php

/**
 * Pins that the QueryUtils no-log paths bypass the SQL audit log.
 *
 * Password and MFA queries bind secrets (hashes, encrypted TOTP keys), so they
 * run through ExecuteNoLog(), which skips EventAuditLogger::auditSQLEvent().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('security')]
final class QueryUtilsNoLogIsolatedTest extends TestCase
{
    private const SECRET_SQL = 'UPDATE `users_secure` SET `password` = ? WHERE `id` = ?';

    private FakeAuditedConnection $connection;

    private mixed $previousAdodb;

    private mixed $previousLastError;

    public static function setUpBeforeClass(): void
    {
        // QueryUtils loads sql.inc.php on first use; keep it from connecting.
        if (!defined('OPENEMR_STATIC_ANALYSIS')) {
            define('OPENEMR_STATIC_ANALYSIS', true);
        }
    }

    protected function setUp(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $this->previousAdodb = $bag->get('adodb');
        $this->previousLastError = $bag->get('last_mysql_error');
        $this->connection = new FakeAuditedConnection();
        $bag->set('adodb', ['db' => $this->connection]);
        $bag->set('last_mysql_error', '');
    }

    protected function tearDown(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $bag->set('adodb', $this->previousAdodb);
        $bag->set('last_mysql_error', $this->previousLastError);
    }

    public function testStatementWithNoLogSkipsTheAuditedExecute(): void
    {
        $this->connection->result = new FakeRecordSet([]);

        QueryUtils::sqlStatementThrowException(self::SECRET_SQL, ['$2y$10$hash', 1], noLog: true);

        $this->assertSame([], $this->connection->auditedCalls);
        $this->assertSame([[self::SECRET_SQL, ['$2y$10$hash', 1]]], $this->connection->noLogCalls);
    }

    public function testSingleRowWithLogFalseSkipsTheAuditedExecute(): void
    {
        $this->connection->result = new FakeRecordSet([['password' => '$2y$10$hash']]);

        $row = QueryUtils::querySingleRow('SELECT `password` FROM `users_secure` WHERE `id` = ?', [1], log: false);

        $this->assertSame(['password' => '$2y$10$hash'], $row);
        $this->assertSame([], $this->connection->auditedCalls);
        $this->assertCount(1, $this->connection->noLogCalls);
    }

    public function testSingleRowWithLogFalseReturnsFalseForNoRows(): void
    {
        $this->connection->result = new FakeRecordSet([]);

        $this->assertFalse(QueryUtils::querySingleRow('SELECT 1 FROM `users_secure` WHERE `id` = ?', [1], log: false));
    }

    public function testSingleRowWithoutBindsPassesNoBinds(): void
    {
        $this->connection->result = new FakeRecordSet([]);

        QueryUtils::querySingleRow('SELECT `gl_value` FROM `globals`', log: false);

        $this->assertSame([['SELECT `gl_value` FROM `globals`', false]], $this->connection->noLogCalls);
    }

    public function testNoLogFailureThrowsWithoutTheBinds(): void
    {
        $this->connection->result = false;
        // ExecuteNoLog() leaves the globals alone, so they describe an earlier statement.
        OEGlobalsBag::getInstance()->set('last_mysql_error', 'Earlier error');

        try {
            QueryUtils::sqlStatementThrowException(self::SECRET_SQL, ['$2y$10$hash', 1], noLog: true);
            $this->fail('Expected SqlQueryException');
        } catch (SqlQueryException $e) {
            $this->assertSame('Unknown column', $e->sqlError);
            $this->assertStringNotContainsString('$2y$10$hash', $e->getMessage());
            $this->assertStringContainsString('1054', $e->getPrevious()?->getMessage() ?? '');
        }
        $this->assertSame([], $this->connection->auditedCalls);
    }
}

/**
 * Records which ADODB execute path QueryUtils used.
 */
final class FakeAuditedConnection
{
    /** @var list<array{string, mixed}> */
    public array $auditedCalls = [];

    /** @var list<array{string, mixed}> */
    public array $noLogCalls = [];

    public FakeRecordSet|false $result = false;

    public function Execute(string $sql, mixed $inputarr = false, bool $insertNeedReturn = false): FakeRecordSet|false
    {
        $this->auditedCalls[] = [$sql, $inputarr];
        return $this->result;
    }

    public function ExecuteNoLog(string $sql, mixed $inputarr = false): FakeRecordSet|false
    {
        $this->noLogCalls[] = [$sql, $inputarr];
        return $this->result;
    }

    public function ErrorMsg(): string
    {
        return 'Unknown column';
    }

    public function ErrorNo(): int
    {
        return 1054;
    }
}

/**
 * Minimal stand-in for ADORecordSet.
 */
final class FakeRecordSet
{
    public bool $EOF;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(private array $rows)
    {
        $this->EOF = $rows === [];
    }

    /**
     * @return array<string, mixed>|false
     */
    public function FetchRow(): array|false
    {
        $row = array_shift($this->rows);
        $this->EOF = $this->rows === [];
        return $row ?? false;
    }
}
