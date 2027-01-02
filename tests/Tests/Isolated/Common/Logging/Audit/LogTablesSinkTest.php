<?php

/**
 * Tests for LogTablesSink
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\LogTablesSink;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @phpstan-import-type ApiData from Event
 */
final class LogTablesSinkTest extends TestCase
{
    private const string CHAIN_KEY = 'audit-chain-test-key';

    private Connection&MockObject $connection;

    /** @var array<string, string>|false */
    private array|false $anchor = false;

    /** The one row the check after an unclear commit can find. */
    private string $storedLogId = '';

    /**
     * @return array<string, string>
     */
    private static function anchor(string $logId, string $chain): array
    {
        return ['log_id' => $logId, 'chain' => $chain, 'mac' => AuditChain::anchorMac($logId, $chain, self::CHAIN_KEY)];
    }

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK') ? 1 : null,
        );
        $this->connection->method('fetchAssociative')->willReturnCallback(
            fn (string $sql, array $params = []): array|false => match (true) {
                str_contains($sql, 'log_chain_epoch') => false,
                str_contains($sql, 'FROM log_comment_encrypt') => $this->storedLogId !== '' && $params === [$this->storedLogId]
                    ? ['log_id' => $this->storedLogId]
                    : false,
                default => $this->anchor,
            },
        );
        $this->anchor = self::anchor('0', AuditChain::genesis());
    }

    /**
     * @param ?ApiData $api
     */
    private function createEvent(?array $api = null, bool $committedWrite = false): Event
    {
        return new Event(
            current_datetime: '2026-03-11 12:00:00',
            event: 'test-event',
            category: 'test-category',
            user: 'testuser',
            group: 'testgroup',
            comments: 'Test comment',
            user_notes: 'User notes',
            patientId: 123,
            success: 1,
            logFrom: 'open-emr',
            menuItemId: null,
            ccdaDocId: null,
            api: $api,
            committedWrite: $committedWrite,
        );
    }

    /**
     * Narrow a captured insert value (mixed) to its string form for
     * checksum recomputation, mirroring how PHP string concatenation
     * treats the raw values inside LogTablesSink.
     *
     * @param array<array-key, mixed> $data
     */
    private static function field(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        return is_scalar($value) ? (string)$value : '';
    }

    public function testRecordInsertsIntoLogTable(): void
    {
        $event = $this->createEvent();

        $callCount = 0;
        $this->connection->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$callCount): int {
                $callCount++;

                if ($callCount === 1) {
                    self::assertSame('log', $table);
                    self::assertSame('2026-03-11 12:00:00', $data['date']);
                    self::assertSame('test-event', $data['event']);
                    self::assertSame('test-category', $data['category']);
                    self::assertSame('testuser', $data['user']);
                    self::assertSame('testgroup', $data['groupname']);
                    self::assertSame('Test comment', $data['comments']);
                    self::assertSame('User notes', $data['user_notes']);
                    self::assertSame(123, $data['patient_id']);
                    self::assertSame(1, $data['success']);
                    self::assertSame('', $data['crt_user'], 'crt_user is vestigial and always empty');
                    self::assertSame('open-emr', $data['log_from']);
                } elseif ($callCount === 2) {
                    self::assertSame('log_comment_encrypt', $table);
                }

                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('42');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);
    }

    public function testRecordInsertsIntoLogCommentEncryptWithCorrectChecksum(): void
    {
        $event = $this->createEvent();

        $capturedLogCommentData = null;

        $this->connection->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogCommentData): int {
                if ($table === 'log_comment_encrypt') {
                    $capturedLogCommentData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('99');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertIsArray($capturedLogCommentData);
        self::assertSame('99', $capturedLogCommentData['log_id']);
        self::assertSame('No', $capturedLogCommentData['encrypt']);
        self::assertSame('', $capturedLogCommentData['checksum_api']);
        self::assertSame('5', $capturedLogCommentData['version']);
        // Checksum should be a sha3-512 hash (128 hex chars)
        self::assertIsString($capturedLogCommentData['checksum']);
        self::assertSame(128, strlen($capturedLogCommentData['checksum']));
        self::assertSame(
            AuditChain::link(AuditChain::genesis(), '99', $capturedLogCommentData['checksum'], self::CHAIN_KEY),
            $capturedLogCommentData['chain'],
        );
    }

    public function testRecordSetsEncryptFlagToNo(): void
    {
        $event = $this->createEvent();

        $capturedLogCommentData = null;
        $this->connection->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogCommentData): int {
                if ($table === 'log_comment_encrypt') {
                    $capturedLogCommentData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('1');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertIsArray($capturedLogCommentData);
        self::assertSame('No', $capturedLogCommentData['encrypt']);
    }

    public function testRecordHandlesNullUserAndGroup(): void
    {
        $event = new Event(
            current_datetime: '2026-03-11 12:00:00',
            event: 'test-event',
            category: 'test-category',
            user: null,
            group: null,
            comments: 'Test comment',
            user_notes: '',
            patientId: null,
            success: 1,
            logFrom: 'open-emr',
            menuItemId: null,
            ccdaDocId: null,
            api: null,
        );

        $capturedLogData = null;
        $this->connection->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogData): int {
                if ($table === 'log') {
                    $capturedLogData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('1');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        // Null user/group should remain null
        self::assertIsArray($capturedLogData);
        self::assertNull($capturedLogData['user']);
        self::assertNull($capturedLogData['groupname']);
    }

    public function testRecordHandlesNullPatientId(): void
    {
        $event = new Event(
            current_datetime: '2026-03-11 12:00:00',
            event: 'test-event',
            category: null,
            user: 'user',
            group: 'group',
            comments: 'comment',
            user_notes: '',
            patientId: null,
            success: 1,
            logFrom: 'open-emr',
            menuItemId: null,
            ccdaDocId: null,
            api: null,
        );

        $capturedLogData = null;
        $this->connection->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogData): int {
                if ($table === 'log') {
                    $capturedLogData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('1');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertIsArray($capturedLogData);
        self::assertNull($capturedLogData['patient_id']);
        self::assertNull($capturedLogData['category']);
    }

    /**
     * @return ApiData
     */
    private function createApiData(): array
    {
        return [
            'user_id' => 1,
            'client_id' => 'test-client-id',
            'patient_id' => 123,
            'method' => 'GET',
            'request' => '/api/patient',
            'request_url' => 'https://example.com/api/patient',
            'request_body' => '{"foo":"bar"}',
            'response' => '{"status":"ok"}',
        ];
    }

    public function testRecordInsertsIntoApiLogWhenApiDataPresent(): void
    {
        $event = $this->createEvent(api: $this->createApiData());

        $insertedTables = [];
        $this->connection->expects($this->exactly(3))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$insertedTables): int {
                $insertedTables[] = $table;
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('42');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertSame(['log', 'log_comment_encrypt', 'api_log'], $insertedTables);
    }

    public function testRecordDoesNotInsertIntoApiLogWhenNoApiData(): void
    {
        $event = $this->createEvent(api: null);

        $insertedTables = [];
        $this->connection->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$insertedTables): int {
                $insertedTables[] = $table;
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('1');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertSame(['log', 'log_comment_encrypt'], $insertedTables);
    }

    public function testRecordApiLogContainsCorrectData(): void
    {
        $apiData = $this->createApiData();
        $event = $this->createEvent(api: $apiData);

        $capturedApiLogData = null;
        $this->connection->expects($this->exactly(3))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedApiLogData): int {
                if ($table === 'api_log') {
                    $capturedApiLogData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('55');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertNotNull($capturedApiLogData);
        self::assertSame('55', $capturedApiLogData['log_id']);
        self::assertSame(1, $capturedApiLogData['user_id']);
        self::assertSame('test-client-id', $capturedApiLogData['client_id']);
        self::assertSame(123, $capturedApiLogData['patient_id']);
        self::assertSame('GET', $capturedApiLogData['method']);
        self::assertSame('/api/patient', $capturedApiLogData['request']);
        self::assertSame('https://example.com/api/patient', $capturedApiLogData['request_url']);
        self::assertSame('{"foo":"bar"}', $capturedApiLogData['request_body']);
        self::assertSame('{"status":"ok"}', $capturedApiLogData['response']);
        self::assertSame('2026-03-11 12:00:00', $capturedApiLogData['created_time']);
        // IP address comes from collectIpAddresses()
        self::assertArrayHasKey('ip_address', $capturedApiLogData);
    }

    public function testRecordApiChecksumIsPopulatedWhenApiDataPresent(): void
    {
        $event = $this->createEvent(api: $this->createApiData());

        $capturedLogCommentData = null;
        $this->connection->expects($this->exactly(3))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogCommentData): int {
                if ($table === 'log_comment_encrypt') {
                    $capturedLogCommentData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('1');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        // API checksum should be a sha3-512 hash (128 hex chars)
        self::assertIsArray($capturedLogCommentData);
        self::assertIsString($capturedLogCommentData['checksum_api']);
        self::assertSame(128, strlen($capturedLogCommentData['checksum_api']));
    }

    /**
     * The stored api checksum must be reproducible by the exact field
     * concatenation the audit log tamper report uses
     * (interface/reports/audit_log_tamper_report.php). If the sink's field
     * order and the tamper report's recompute ever diverge, every new
     * api_log row will be reported as tampered.
     */
    public function testRecordApiChecksumMatchesTamperReportRecompute(): void
    {
        $event = $this->createEvent(api: $this->createApiData());

        $capturedLogCommentData = null;
        $capturedApiLogData = null;
        $this->connection->expects($this->exactly(3))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogCommentData, &$capturedApiLogData): int {
                if ($table === 'log_comment_encrypt') {
                    $capturedLogCommentData = $data;
                }
                if ($table === 'api_log') {
                    $capturedApiLogData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('55');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertIsArray($capturedLogCommentData);
        self::assertIsArray($capturedApiLogData);

        $values = [
            self::field($capturedApiLogData, 'log_id'),
            self::field($capturedApiLogData, 'user_id'),
            self::field($capturedApiLogData, 'client_id'),
            self::field($capturedApiLogData, 'patient_id'),
            self::field($capturedApiLogData, 'ip_address'),
            self::field($capturedApiLogData, 'method'),
            self::field($capturedApiLogData, 'request'),
            self::field($capturedApiLogData, 'request_url'),
            self::field($capturedApiLogData, 'request_body'),
            self::field($capturedApiLogData, 'response'),
            self::field($capturedApiLogData, 'created_time'),
        ];

        self::assertSame(AuditChain::boundedChecksum($values), $capturedLogCommentData['checksum_api']);
    }

    /**
     * Rows logged by callers that do not provide client_id (the state of the
     * world before the column existed, and any older recordLogItem callers)
     * must produce a checksum identical to the legacy formula that omitted
     * client_id entirely -- the empty-string fallback contributes nothing to
     * the hash. This is what keeps pre-upgrade audit rows verifiable in the
     * tamper report.
     */
    public function testRecordApiChecksumWithoutClientIdMatchesLegacyFormula(): void
    {
        $apiData = $this->createApiData();
        unset($apiData['client_id']);
        $event = $this->createEvent(api: $apiData);

        $capturedLogCommentData = null;
        $capturedApiLogData = null;
        $this->connection->expects($this->exactly(3))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$capturedLogCommentData, &$capturedApiLogData): int {
                if ($table === 'log_comment_encrypt') {
                    $capturedLogCommentData = $data;
                }
                if ($table === 'api_log') {
                    $capturedApiLogData = $data;
                }
                return 1;
            });

        $this->connection->method('lastInsertId')->willReturn('55');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);

        $sink->record($event);

        self::assertIsArray($capturedLogCommentData);
        self::assertIsArray($capturedApiLogData);
        self::assertSame('', $capturedApiLogData['client_id'], 'missing client_id must be stored as empty string');

        $values = [
            self::field($capturedApiLogData, 'log_id'),
            self::field($capturedApiLogData, 'user_id'),
            self::field($capturedApiLogData, 'client_id'),
            self::field($capturedApiLogData, 'patient_id'),
            self::field($capturedApiLogData, 'ip_address'),
            self::field($capturedApiLogData, 'method'),
            self::field($capturedApiLogData, 'request'),
            self::field($capturedApiLogData, 'request_url'),
            self::field($capturedApiLogData, 'request_body'),
            self::field($capturedApiLogData, 'response'),
            self::field($capturedApiLogData, 'created_time'),
        ];
        // An empty client_id adds nothing to the older concatenation, which
        // is why a row from before that column still verifies.
        $legacyRecompute = hash(
            'sha3-512',
            self::field($capturedApiLogData, 'log_id')
            . self::field($capturedApiLogData, 'user_id')
            . self::field($capturedApiLogData, 'patient_id')
            . self::field($capturedApiLogData, 'ip_address')
            . self::field($capturedApiLogData, 'method')
            . self::field($capturedApiLogData, 'request')
            . self::field($capturedApiLogData, 'request_url')
            . self::field($capturedApiLogData, 'request_body')
            . self::field($capturedApiLogData, 'response')
            . self::field($capturedApiLogData, 'created_time')
        );

        self::assertSame(AuditChain::boundedChecksum($values), $capturedLogCommentData['checksum_api']);
        self::assertSame($legacyRecompute, AuditChain::legacyChecksum($values));
        self::assertTrue(AuditChain::acceptsStored($legacyRecompute, $values));
    }

    public function testAShiftedFieldBoundaryChangesTheChecksum(): void
    {
        $stored = AuditChain::boundedChecksum(['alice', 'staff']);
        $shifted = ['alic', 'estaff'];

        self::assertFalse(AuditChain::acceptsStored($stored, $shifted));
        self::assertSame(
            AuditChain::legacyChecksum(['alice', 'staff']),
            AuditChain::legacyChecksum($shifted),
        );
        self::assertTrue(AuditChain::acceptsStored(AuditChain::legacyChecksum(['alice', 'staff']), $shifted));
    }

    public function testAMissingAnchorIsNotRecreated(): void
    {
        $this->anchor = false;
        $this->assertStoredWithoutLink();
    }

    public function testAnAnchorWithAWrongMacIsNotExtended(): void
    {
        $this->anchor = ['log_id' => '3', 'chain' => 'copied', 'mac' => AuditChain::anchorMac('4', 'other', self::CHAIN_KEY)];
        $this->assertStoredWithoutLink();
    }

    public function testEachEventHasItsOwnTransactionAndSetsTheLockWait(): void
    {
        $this->connection->expects($this->exactly(2))->method('beginTransaction');
        $this->connection->expects($this->exactly(2))->method('commit');
        $this->connection->method('lastInsertId')->willReturnOnConsecutiveCalls('10', '11');
        $statements = [];
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = $sql;
                if (str_starts_with($sql, 'UPDATE log_chain_anchor')) {
                    $this->anchor = [
                        'log_id' => self::field($params, '0'),
                        'chain' => self::field($params, '1'),
                        'mac' => self::field($params, '2'),
                    ];
                    self::assertSame(self::anchor($this->anchor['log_id'], $this->anchor['chain']), $this->anchor);
                }

                return 1;
            },
        );

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);
        $sink->record($this->createEvent());
        $sink->record($this->createEvent());

        self::assertSame([
            'SET SESSION innodb_lock_wait_timeout = 1',
            'UPDATE log_chain_anchor SET log_id = ?, chain = ?, mac = ? WHERE id = 1',
            'SET SESSION innodb_lock_wait_timeout = 1',
            'UPDATE log_chain_anchor SET log_id = ?, chain = ?, mac = ? WHERE id = 1',
        ], $statements);
    }

    public function testABusyAnchorStoresASealedRow(): void
    {
        $driver = PdoDriverException::new(new \PDOException('lock wait', 1205));
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK') ? 1 : null,
        );
        $connection->method('fetchAssociative')->willThrowException(new LockWaitTimeoutException($driver, null));
        $connection->method('lastInsertId')->willReturn('9');
        $stored = [];
        $connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$stored): int {
            if ($table === 'log_comment_encrypt') {
                $stored = $data;
            }

            return 1;
        });

        (new LogTablesSink(conn: $connection, chainKey: self::CHAIN_KEY, logger: new NullLogger()))->record($this->createEvent());

        self::assertSame('7', $stored['version'] ?? null);
        self::assertSame(AuditChain::deferredSeal('9', self::field($stored, 'checksum'), self::CHAIN_KEY), $stored['chain'] ?? null);
    }

    public function testOnlyAValidDeferredRowIsLinked(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['log_id' => '7', 'version' => '7', 'checksum' => 'forged', 'checksum_api' => '', 'chain' => 'forged'],
            ['log_id' => '8', 'version' => '7', 'checksum' => 'real', 'checksum_api' => '', 'chain' => AuditChain::deferredSeal('8', 'real', self::CHAIN_KEY)],
        ]);
        $this->connection->method('lastInsertId')->willReturn('9');
        $linked = [];
        $writtenChain = '';
        $this->connection->method('insert')->willReturnCallback(
            static function (string $table, array $data = []) use (&$writtenChain): int {
                if ($table === 'log_comment_encrypt') {
                    $writtenChain = is_string($data['chain'] ?? null) ? $data['chain'] : '';
                }

                return 1;
            },
        );
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$linked): int {
                self::assertStringNotContainsString('UPDATE log_comment_encrypt', $sql);
                if (str_starts_with($sql, 'INSERT INTO log_chain_link')) {
                    $linked[] = $params;
                }

                return 1;
            },
        );

        (new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY))->record($this->createEvent());

        self::assertNotSame('', $writtenChain);
        self::assertSame([['8', '9', AuditChain::link($writtenChain, '8', 'real', self::CHAIN_KEY)]], $linked);
    }

    public function testAFailedWriteNamesTheUser(): void
    {
        $logger = new RecordingAuditLogger();
        $this->connection->method('beginTransaction')->willThrowException(new \Doctrine\DBAL\Exception\NoActiveTransaction());
        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);

        $sink->record($this->createEvent());
        self::assertSame('Audit events were not written', $logger->records[0]['message']);
        self::assertSame([$this->createEvent()->committedContext()], $logger->records[0]['context']['events']);

        $this->expectException(\RuntimeException::class);
        $sink->record($this->createEvent(committedWrite: true));
    }

    public function testARejectedCommittedWriteIsRaised(): void
    {
        $logger = new RecordingAuditLogger();
        $cause = new \PDOException('too long');
        $cause->errorInfo = ['22001', 1406, 'too long'];
        $driver = PdoDriverException::new($cause);
        $this->connection->method('insert')->willThrowException(new \Doctrine\DBAL\Exception\DriverException($driver, null));
        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);

        $sink->record($this->createEvent());
        self::assertSame('An audit event was rejected', $logger->records[0]['message']);
        self::assertSame($this->createEvent()->committedContext(), $logger->records[0]['context']['event']);

        $this->expectException(\RuntimeException::class);
        $sink->record($this->createEvent(committedWrite: true));
    }

    public function testACommitThatLandedIsNotReportedAsLost(): void
    {
        $logger = new RecordingAuditLogger();
        $this->connection->method('lastInsertId')->willReturn('15');
        $driver = PdoDriverException::new(new \PDOException('committed', 2006));
        $this->connection->method('commit')->willThrowException(new ConnectionException($driver, null));
        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);

        $this->storedLogId = '15';
        $sink->record($this->createEvent());
        self::assertSame([], $logger->records);
    }

    public function testARestoredKeyIsUsedByARunningProcess(): void
    {
        $site = sys_get_temp_dir() . '/oe-chain-restored-' . bin2hex(random_bytes(4));
        $keyFile = $site . '/documents/logs_and_misc/audit-chain.key';
        mkdir(dirname($keyFile), 0700, true);
        $key = str_repeat('c', 64);
        $this->anchor = ['log_id' => '0', 'chain' => AuditChain::genesis(), 'mac' => AuditChain::anchorMac('0', AuditChain::genesis(), $key)];
        $versions = [];
        $this->connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$versions): int {
            if ($table === 'log_comment_encrypt') {
                $versions[] = $data['version'] ?? null;
            }

            return 1;
        });
        $this->connection->method('lastInsertId')->willReturn('1');
        try {
            $sink = new LogTablesSink(conn: $this->connection, siteDir: $site, logger: new NullLogger());
            $sink->record($this->createEvent());
            file_put_contents($keyFile, $key);
            $sink->record($this->createEvent());
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($site);
        }

        self::assertSame(['6', '5'], $versions);
    }

    public function testAnUnclearCommitIsRaisedOnlyForACommittedWrite(): void
    {
        $logger = new RecordingAuditLogger();
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK') ? 1 : null,
        );
        $connection->method('lastInsertId')->willReturn('15');
        $driver = PdoDriverException::new(new \PDOException('lost', 2006));
        $connection->method('commit')->willThrowException(new ConnectionException($driver, null));
        $connection->method('fetchAssociative')->willThrowException(new ConnectionException($driver, null));
        $sink = new LogTablesSink(conn: $connection, chainKey: '', logger: $logger);

        $sink->record($this->createEvent());
        self::assertSame('unknown', $logger->records[0]['context']['outcome']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The audit log may not have been written');
        $sink->record($this->createEvent(committedWrite: true));
    }

    public function testMissingChainKeyWritesWithoutTouchingTheAnchor(): void
    {
        $this->connection->expects($this->never())->method('executeStatement');
        $this->connection->expects($this->exactly(2))->method('insert')->willReturn(1);
        $this->connection->method('lastInsertId')->willReturn('101');

        (new LogTablesSink(conn: $this->connection, chainKey: '', logger: new NullLogger()))->record($this->createEvent());
    }

    private function assertStoredWithoutLink(): void
    {
        $logger = new RecordingAuditLogger();
        $stored = [];
        $this->connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$stored): int {
            $stored = $data;

            return 1;
        });
        $this->connection->method('lastInsertId')->willReturn('5');
        $this->connection->expects($this->once())->method('executeStatement')->with('SET SESSION innodb_lock_wait_timeout = 1');

        (new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger))->record($this->createEvent());

        self::assertSame('6', $stored['version'] ?? null);
        self::assertNull($stored['chain']);
        self::assertCount(1, $logger->records);
    }

    public function testAnchorLockRunsBeforeEpochQuery(): void
    {
        $queries = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchOne')->willReturnCallback(
            static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK') ? 1 : null,
        );
        $conn->method('fetchAssociative')->willReturnCallback(
            function (string $sql) use (&$queries): array|false {
                $queries[] = $sql;
                return str_contains($sql, 'log_chain_epoch') ? false : $this->anchor;
            },
        );
        $conn->method('fetchAllAssociative')->willReturn([]);
        $conn->method('lastInsertId')->willReturn('12');

        (new LogTablesSink(conn: $conn, chainKey: self::CHAIN_KEY))->record($this->createEvent());

        self::assertCount(2, $queries);
        self::assertStringContainsString('FROM log_chain_anchor WHERE id = 1 FOR UPDATE', $queries[0]);
        self::assertStringNotContainsString('log_chain_epoch', $queries[0]);
        self::assertStringContainsString('FROM log_chain_epoch ORDER BY epoch_no DESC LIMIT 1', $queries[1]);
    }

    public function testBusyWriteQueuesPendingRowAndLinkingClearsIt(): void
    {
        $driver = PdoDriverException::new(new \PDOException('lock wait', 1205));
        $busyConn = $this->createStub(Connection::class);
        $busyConn->method('fetchOne')->willReturnCallback(
            static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK') ? 1 : null,
        );
        $busyConn->method('fetchAssociative')->willThrowException(new LockWaitTimeoutException($driver, null));
        $busyConn->method('lastInsertId')->willReturn('9');
        $queued = [];
        $busyConn->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$queued): int {
                if (str_starts_with($sql, 'INSERT INTO log_chain_pending')) {
                    $queued[] = $params;
                }
                return 1;
            },
        );

        (new LogTablesSink(conn: $busyConn, chainKey: self::CHAIN_KEY, logger: new NullLogger()))->record($this->createEvent());
        self::assertSame([['9']], $queued);

        $this->connection->method('fetchAllAssociative')->willReturn([
            ['log_id' => '9', 'version' => '7', 'checksum' => 'real', 'checksum_api' => '', 'chain' => AuditChain::deferredSeal('9', 'real', self::CHAIN_KEY)],
        ]);
        $this->connection->method('lastInsertId')->willReturn('10');
        $deleted = [];
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$deleted): int {
                if (str_starts_with($sql, 'DELETE FROM log_chain_pending')) {
                    $deleted[] = $params;
                }
                return 1;
            },
        );

        (new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY))->record($this->createEvent());
        self::assertSame([['9']], $deleted);
    }
}
