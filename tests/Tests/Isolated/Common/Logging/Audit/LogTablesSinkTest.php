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
use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\LogTablesSink;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type ApiData from Event
 */
final class LogTablesSinkTest extends TestCase
{
    private const string CHAIN_KEY = 'audit-chain-test-key';

    private Connection&MockObject $connection;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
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
        $sink->flush();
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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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
        $sink->flush();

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

    public function testAMissingAnchorIsNotRecreatedWhenChainedRowsExist(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'The audit chain anchor is missing, so this batch was stored without a chain link',
                ['events' => 1],
            );
        $this->connection->method('fetchAssociative')->willReturnCallback(
            function (string $sql): array|false {
                if (str_contains($sql, 'log_comment_encrypt')) {
                    return ['found' => 1];
                }

                return false;
            }
        );
        $stored = null;
        $this->connection->expects($this->exactly(2))->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$stored): int {
                self::assertStringNotContainsString('log_chain_anchor', $table);
                if ($table === 'log_comment_encrypt') {
                    $stored = $data;
                }

                return 1;
            }
        );
        $this->connection->method('lastInsertId')->willReturn('4');
        $statements = [];
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            }
        );

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);
        $sink->record($this->createEvent());
        $sink->flush();

        self::assertIsArray($stored);
        self::assertSame('6', $stored['version']);
        self::assertNull($stored['chain']);
        foreach ($statements as $sql) {
            self::assertStringNotContainsString('INSERT INTO log_chain_anchor', $sql);
        }
    }

    public function testACommitThatAlreadyLandedIsNotWrittenAgain(): void
    {
        $chain = '';
        $this->connection->method('lastInsertId')->willReturn('15');
        $this->connection->expects($this->exactly(2))->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$chain): int {
                if ($table === 'log_comment_encrypt') {
                    $stored = $data['chain'] ?? '';
                    $chain = is_string($stored) ? $stored : '';
                }

                return 1;
            }
        );
        $reads = 0;
        $this->connection->method('fetchAssociative')->willReturnCallback(
            function () use (&$reads, &$chain): array {
                $reads++;
                if ($reads === 1) {
                    return ['chain' => AuditChain::genesis()];
                }

                return ['chain' => $chain];
            }
        );
        $this->connection->method('isTransactionActive')->willReturn(false);
        $driver = PdoDriverException::new(new \PDOException('committed', 2006));
        $this->connection->method('commit')->willThrowException(new ConnectionException($driver, null));

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);
        $sink->record($this->createEvent());
        $sink->flush();
        $sink->flush();

        self::assertNotSame('', $chain);
    }

    public function testARequestWritesItsRowsInOneTransaction(): void
    {
        $this->connection->expects($this->once())->method('beginTransaction');
        $this->connection->expects($this->once())->method('commit');
        $this->connection->method('lastInsertId')->willReturnOnConsecutiveCalls('10', '11');
        $this->connection->method('fetchAssociative')->willReturn(['chain' => \OpenEMR\Common\Logging\Audit\AuditChain::genesis()]);
        $checksums = [];
        $chains = [];
        $this->connection->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$checksums, &$chains): int {
                if ($table === 'log_comment_encrypt') {
                    $checksums[] = $data['checksum'];
                    $chains[] = $data['chain'];
                }
                return 1;
            }
        );

        $anchorUpdates = 0;
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use (&$anchorUpdates): int {
                if (str_contains($sql, 'UPDATE log_chain_anchor')) {
                    $anchorUpdates++;
                }

                return 1;
            }
        );

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);
        $sink->record($this->createEvent());
        $sink->record($this->createEvent());
        $sink->flush();

        self::assertSame(1, $anchorUpdates);
        self::assertCount(2, $checksums);
        self::assertIsString($checksums[0]);
        self::assertIsString($checksums[1]);
        self::assertIsString($chains[0]);
        self::assertCount(2, $chains);
        self::assertSame(
            \OpenEMR\Common\Logging\Audit\AuditChain::link(\OpenEMR\Common\Logging\Audit\AuditChain::genesis(), '10', $checksums[0], self::CHAIN_KEY),
            $chains[0],
        );
        self::assertSame(
            \OpenEMR\Common\Logging\Audit\AuditChain::link($chains[0], '11', $checksums[1], self::CHAIN_KEY),
            $chains[1],
        );
    }


    public function testAFailedFlushKeepsTheBufferedRow(): void
    {
        $event = $this->createEvent();
        $driver = \Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException('missing', 1146));
        $this->connection->expects($this->exactly(2))
            ->method('beginTransaction')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new \Doctrine\DBAL\Exception\ConnectionException($driver, null)),
                true,
            );
        $this->connection->expects($this->exactly(2))->method('insert')->willReturn(1);
        $this->connection->method('lastInsertId')->willReturn('7');
        $this->connection->method('fetchAssociative')->willReturn(['chain' => AuditChain::genesis()]);
        $this->connection->method('isTransactionActive')->willReturn(false);

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);
        $sink->record($event);
        try {
            $sink->flush();
            self::fail('A missing audit table must not look like a successful write');
        } catch (\RuntimeException) {
        }
        $sink->flush();
    }

    /**
     * A committed change that never reaches the audit table is still named.
     */
    public function testAFailedCommittedWriteNamesTheEvent(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Committed audit events were not written',
                $this->callback(function (array $context): bool {
                    $events = $context['events'] ?? null;
                    if (!is_array($events)) {
                        return false;
                    }
                    $first = $events[0] ?? null;

                    return is_array($first) && ($first['event'] ?? null) === 'test-event';
                }),
            );
        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);
        $sink->record($this->createEvent(committedWrite: true));
        $sink->reportUnwrittenCommitted(new \RuntimeException('The audit log could not be written'));
    }

    public function testAFailedOrdinaryWriteNamesTheEvent(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Audit events were not written',
                $this->callback(function (array $context): bool {
                    $events = $context['events'] ?? null;
                    $first = is_array($events) ? ($events[0] ?? null) : null;

                    return is_array($first) && ($first['event'] ?? null) === 'test-event';
                }),
            );
        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);
        $sink->record($this->createEvent());
        $sink->reportUnwrittenCommitted(new \RuntimeException('The audit log could not be written'));
    }

    public function testABusyAnchorStoresTheRowWithoutWaitingOutTheLock(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'The audit chain was busy, so this batch was stored without a chain link',
                ['events' => 1],
            );
        $driver = PdoDriverException::new(new \PDOException('lock wait', 1205));
        $this->connection->method('fetchAssociative')->willThrowException(
            new \Doctrine\DBAL\Exception\LockWaitTimeoutException($driver, null),
        );
        $this->connection->expects($this->exactly(2))->method('beginTransaction');
        $this->connection->expects($this->once())->method('commit');
        $this->connection->method('lastInsertId')->willReturn('9');
        $stored = null;
        $this->connection->expects($this->exactly(2))->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$stored): int {
                if ($table === 'log_comment_encrypt') {
                    $stored = $data;
                }

                return 1;
            }
        );
        $statements = [];
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            }
        );

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);
        $sink->record($this->createEvent());
        $sink->flush();

        self::assertIsArray($stored);
        self::assertSame('6', $stored['version']);
        self::assertNull($stored['chain']);
        self::assertContains('SET SESSION innodb_lock_wait_timeout = 1', $statements);
        foreach ($statements as $sql) {
            self::assertStringNotContainsString('UPDATE log_chain_anchor', $sql);
        }
    }

    public function testADeadlockStillStoresTheRowWhenSavepointCleanupFails(): void
    {
        $driver = PdoDriverException::new(new \PDOException('deadlock', 1213));
        $cleanup = PdoDriverException::new(new \PDOException('savepoint', 1305));
        $inserts = 0;
        $this->connection->method('fetchAssociative')->willReturn(['chain' => AuditChain::genesis()]);
        $this->connection->method('lastInsertId')->willReturn('9');
        $this->connection->method('isTransactionActive')->willReturn(true);
        $stored = null;
        $this->connection->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$inserts, &$stored, $driver): int {
                $inserts++;
                if ($inserts === 1) {
                    throw new \Doctrine\DBAL\Exception\DeadlockException($driver, null);
                }
                if ($table === 'log_comment_encrypt') {
                    $stored = $data;
                }

                return 1;
            }
        );
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use ($cleanup): int {
                if (str_contains($sql, 'ROLLBACK TO SAVEPOINT')) {
                    throw new \Doctrine\DBAL\Exception\DriverException($cleanup, null);
                }

                return 1;
            }
        );

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);
        $sink->record($this->createEvent());
        $sink->flush();

        self::assertIsArray($stored);
        self::assertSame('6', $stored['version']);
        self::assertNull($stored['chain']);
    }

    public function testAMovedAnchorDoesNotRewriteALandedBatch(): void
    {
        $chain = '';
        $inserts = 0;
        $this->connection->method('lastInsertId')->willReturn('15');
        $this->connection->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$chain, &$inserts): int {
                $inserts++;
                if ($table === 'log_comment_encrypt') {
                    $stored = $data['chain'] ?? '';
                    $chain = is_string($stored) ? $stored : '';
                }

                return 1;
            }
        );
        $this->connection->method('fetchAssociative')->willReturnCallback(
            function (string $sql) use (&$chain): array {
                if (str_contains($sql, 'log_comment_encrypt')) {
                    return ['chain' => $chain];
                }

                return ['chain' => 'a-later-writer-moved-the-anchor'];
            }
        );
        $this->connection->method('isTransactionActive')->willReturn(false);
        $driver = PdoDriverException::new(new \PDOException('committed', 2006));
        $this->connection->method('commit')->willThrowException(new ConnectionException($driver, null));

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY);
        $sink->record($this->createEvent());
        $sink->flush();
        $sink->flush();

        self::assertSame(2, $inserts);
        self::assertNotSame('', $chain);
    }

    public function testAnUnclearCommitNamesTheCommittedEvent(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'An audit batch was not written again after an unclear commit',
                $this->callback(function (array $context): bool {
                    $events = $context['events'] ?? null;
                    $first = is_array($events) ? ($events[0] ?? null) : null;

                    return ($context['outcome'] ?? null) === 'unknown'
                        && is_array($first)
                        && ($first['event'] ?? null) === 'test-event'
                        && ($first['current_datetime'] ?? null) === '2026-03-11 12:00:00'
                        && ($first['group'] ?? null) === 'testgroup'
                        && ($first['success'] ?? null) === 1;
                }),
            );
        $probe = PdoDriverException::new(new \PDOException('probe', 2006));
        $reads = 0;
        $this->connection->method('fetchAssociative')->willReturnCallback(
            function (string $sql) use (&$reads, $probe): array {
                $reads++;
                if ($reads === 1) {
                    return ['chain' => AuditChain::genesis()];
                }
                throw new ConnectionException($probe, null);
            }
        );
        $this->connection->method('lastInsertId')->willReturn('15');
        $this->connection->method('isTransactionActive')->willReturn(false);
        $driver = PdoDriverException::new(new \PDOException('gone', 2006));
        $this->connection->method('commit')->willThrowException(new ConnectionException($driver, null));

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);
        $sink->record($this->createEvent(committedWrite: true));
        $sink->flush();
    }

    public function testMissingAnchorWithClearedVersion5RowDoesNotSeedGenesis(): void
    {
        $executedSql = [];
        $this->connection->method('fetchAssociative')->willReturnCallback(
            static function (string $sql): array|false {
                if (str_contains($sql, 'log_chain_anchor')) {
                    return false;
                }
                if (str_contains($sql, 'OR version = 5')) {
                    return ['found' => 1];
                }

                return false;
            }
        );
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$executedSql): int {
                $executedSql[] = $sql;

                return 1;
            }
        );
        $this->connection->method('lastInsertId')->willReturn('99');

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: self::CHAIN_KEY, logger: $logger);
        $sink->record($this->createEvent());
        $sink->flush();

        foreach ($executedSql as $sql) {
            self::assertStringNotContainsString('INSERT INTO log_chain_anchor', $sql);
        }
    }

    public function testMissingChainKeyWritesWithoutTouchingOrSeedingAnchor(): void
    {
        $executedSql = [];
        $this->connection->expects($this->never())->method('fetchAssociative');
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$executedSql): int {
                $executedSql[] = $sql;

                return 1;
            }
        );
        $this->connection->method('lastInsertId')->willReturn('101');

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $sink = new LogTablesSink(conn: $this->connection, chainKey: '', logger: $logger);
        $sink->record($this->createEvent());
        $sink->flush();

        foreach ($executedSql as $sql) {
            self::assertStringNotContainsString('log_chain_anchor', $sql);
        }
    }
}
