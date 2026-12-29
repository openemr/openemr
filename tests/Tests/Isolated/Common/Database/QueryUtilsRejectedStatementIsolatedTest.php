<?php

/**
 * A rejected statement throws an exception whose message is safe to show, and
 * the SQL and database error go to the log instead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

#[Group('isolated')]
final class QueryUtilsRejectedStatementIsolatedTest extends TestCase
{
    private const SQL = 'INSERT INTO `patient_data` (`ss`) VALUES (?)';
    private const BOUND_VALUE = '123-45-6789';
    private const SQL_ERROR = "Duplicate entry '" . self::BOUND_VALUE . "' for key 'ss'";

    private RecordingLogger $logger;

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
        $bag->set('adodb', ['db' => new RejectingConnection()]);
        $bag->set('last_mysql_error', self::SQL_ERROR);
        $this->logger = new RecordingLogger();
        ServiceContainer::override(LoggerInterface::class, $this->logger);
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
        $bag = OEGlobalsBag::getInstance();
        $bag->set('adodb', $this->previousAdodb);
        $bag->set('last_mysql_error', $this->previousLastError);
    }

    /**
     * @return array<string, array{\Closure(string, list<string>): mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function queryMethods(): array
    {
        return [
            'statement' => [QueryUtils::sqlStatementThrowException(...)],
            'statement without audit log' => [
                static fn(string $sql, array $binds): mixed => QueryUtils::sqlStatementThrowException($sql, $binds, noLog: true),
            ],
            'insert' => [QueryUtils::sqlInsert(...)],
            'fetch without audit log' => [QueryUtils::fetchRecordsNoLog(...)],
        ];
    }

    /**
     * @param \Closure(string, list<string>): mixed $query
     */
    #[DataProvider('queryMethods')]
    public function testTheMessageHidesTheSqlAndTheLogKeepsIt(\Closure $query): void
    {
        $caught = null;
        try {
            $query(self::SQL, [self::BOUND_VALUE]);
        } catch (SqlQueryException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertSame('The database rejected a query.', $caught->getMessage());
        $this->assertSame(self::SQL, $caught->getSqlStatement());
        $this->assertSame(self::SQL_ERROR, $caught->sqlError);

        // Log formatters and stack traces print the previous exception's message.
        $details = $caught->getPrevious()?->getMessage() ?? '';
        $this->assertStringContainsString(self::SQL, $details);
        $this->assertStringContainsString("Duplicate entry '[value removed]' for key 'ss'", $details);
        $this->assertStringNotContainsString(self::BOUND_VALUE, $details);

        $this->assertSame([['warning', $caught]], $this->logger->entries);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function databaseErrors(): array
    {
        return [
            'duplicate with a quote in the value' => [
                "Duplicate entry 'O'Brien' for key 'users.name'",
                "Duplicate entry '[value removed]' for key 'users.name'",
            ],
            'wrong type' => [
                "Incorrect date value: '1980-13-45' for column `openemr`.`patient_data`.`DOB` at row 1",
                "Incorrect date value: '[value removed]' for column `openemr`.`patient_data`.`DOB` at row 1",
            ],
            'truncated' => ["Truncated incorrect DOUBLE value: 'Smith'", "Truncated incorrect DOUBLE value: '[value removed]'"],
            'unknown column, which names no value' => [
                "Unknown column 'nope' in 'field list'",
                "Unknown column 'nope' in 'field list'",
            ],
        ];
    }

    #[DataProvider('databaseErrors')]
    public function testTheLoggedErrorLeavesOutSubmittedValues(string $sqlError, string $logged): void
    {
        $exception = SqlQueryException::forRejectedStatement(self::SQL, $sqlError);

        $this->assertSame($sqlError, $exception->sqlError);
        $this->assertStringContainsString("SQL error: $logged Statement:", $exception->getPrevious()?->getMessage() ?? '');
    }

    public function testAMissingTableIsAnAnswerNotALoggedFailure(): void
    {
        $connection = new RejectingConnection();
        OEGlobalsBag::getInstance()->set('adodb', ['db' => $connection]);

        $this->assertFalse(QueryUtils::existsTable('no_such_table'));
        $this->assertFalse(QueryUtils::existsTable('users; DROP TABLE users'));
        $this->assertSame(['SELECT 1 as id FROM no_such_table LIMIT 1'], $connection->statements);
        $this->assertSame([], $this->logger->entries);
    }
}

/**
 * Rejects every statement, as ADODB does by returning false.
 */
final class RejectingConnection
{
    /** @var list<string> */
    public array $statements = [];

    public function Execute(string $sql, mixed $inputarr = false, bool $insertNeedReturn = false): false
    {
        $this->statements[] = $sql;
        return false;
    }

    public function ExecuteNoLog(string $sql, mixed $inputarr = false): false
    {
        $this->statements[] = $sql;
        return false;
    }
}

/**
 * Keeps the level and exception of each log entry.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{mixed, mixed}> */
    public array $entries = [];

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->entries[] = [$level, $context['exception'] ?? null];
    }
}
