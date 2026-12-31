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
use OpenEMR\Tests\Isolated\Services\Background\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[Group('isolated')]
final class QueryUtilsRejectedStatementIsolatedTest extends TestCase
{
    private const SQL = 'INSERT INTO `patient_data` (`ss`) VALUES (?)';
    private const BOUND_VALUE = '123-45-6789';
    // A server whose lc_messages is es_ES: the wording must not matter.
    private const SQL_ERROR = "Entrada duplicada '" . self::BOUND_VALUE . "' para la clave 'ss'";
    private const SQL_ERROR_NUMBER = 1062;

    private FakeAuditedConnection $connection;

    private RecordingLogger $logger;

    private mixed $previousAdodb;

    private mixed $previousLastError;

    private mixed $previousLastErrorNumber;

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
        $this->previousLastErrorNumber = $bag->get('last_mysql_error_no');
        $this->connection = new FakeAuditedConnection();
        $this->connection->error = self::SQL_ERROR;
        $this->connection->errorNumber = self::SQL_ERROR_NUMBER;
        $bag->set('adodb', ['db' => $this->connection]);
        $bag->set('last_mysql_error', self::SQL_ERROR);
        $bag->set('last_mysql_error_no', self::SQL_ERROR_NUMBER);
        $this->logger = new RecordingLogger();
        ServiceContainer::override(LoggerInterface::class, $this->logger);
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
        $bag = OEGlobalsBag::getInstance();
        $bag->set('adodb', $this->previousAdodb);
        $bag->set('last_mysql_error', $this->previousLastError);
        $bag->set('last_mysql_error_no', $this->previousLastErrorNumber);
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
        $this->assertSame(
            'SQL error number: 1062. Statement: ' . self::SQL,
            $caught->getPrevious()?->getMessage(),
        );

        $this->assertCount(1, $this->logger->records);
        ['level' => $level, 'context' => $context] = $this->logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertSame(self::SQL, $context['sql'] ?? null);
        $this->assertSame(self::SQL_ERROR_NUMBER, $context['errorNumber'] ?? null);
        $this->assertStringContainsString(__FILE__ . ':', print_r($context['calledFrom'] ?? null, true));
    }

    public function testRecordingExceptionArgumentsDoesNotExposeSubmittedValues(): void
    {
        $previousIgnoreArgs = ini_set('zend.exception_ignore_args', '0');
        $previousMaxLength = ini_set('zend.exception_string_param_max_len', '1000');
        $insert = static fn(string $value): int => QueryUtils::sqlInsert(self::SQL, [$value]);
        try {
            $insert('caller argument');
            $this->fail('Expected SqlQueryException');
        } catch (SqlQueryException $e) {
            $printed = (string) $e;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previousIgnoreArgs);
            ini_set('zend.exception_string_param_max_len', (string) $previousMaxLength);
        }

        // The statement proves that the trace has arguments.
        $this->assertStringContainsString("sqlInsert('" . self::SQL, $printed);
        $this->assertStringContainsString('SensitiveParameterValue', $printed);
        $this->assertStringNotContainsString(self::BOUND_VALUE, $printed);

        // PHP records the caller's own argument, so the log entry must not have the trace.
        $this->assertStringContainsString('caller argument', $printed);
        $logged = print_r($this->logger->records, true);
        $this->assertStringContainsString(self::SQL, $logged);
        $this->assertStringNotContainsString('caller argument', $logged);
    }

    public function testAMissingTableIsAnAnswerNotALoggedFailure(): void
    {
        $this->assertFalse(QueryUtils::existsTable('no_such_table'));
        $this->assertFalse(QueryUtils::existsTable('users; DROP TABLE users'));
        $this->assertSame([['SELECT 1 as id FROM `no_such_table` LIMIT 1', false]], $this->connection->noLogCalls);
        $this->assertSame([], $this->connection->auditedCalls);
        $this->assertSame([], $this->logger->records);
    }
}
