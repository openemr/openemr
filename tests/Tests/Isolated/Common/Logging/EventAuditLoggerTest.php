<?php

/**
 * Isolated tests for EventAuditLogger sink dispatch
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Database\Middleware\QueryAuditor;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\EventCategory;
use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class EventAuditLoggerTest extends TestCase
{
    private SessionInterface&MockObject $session;
    private AuditConfig $config;
    private BreakglassCheckerInterface&MockObject $breakglassChecker;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        $this->session = $this->createMock(SessionInterface::class);
        $this->config = new AuditConfig(
            enabled: true,
            forceBreakglass: false,
            queryEvents: true,
            httpRequestEvents: true,
            enabledEventTypes: [],
        );
        $this->breakglassChecker = $this->createMock(BreakglassCheckerInterface::class);
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-01-15 10:30:00'));
    }

    public function testAnUnreachableBreakglassCheckIsTriedOnce(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))->method('record');
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'testuser',
                'authProvider' => 'default',
                default => null,
            });
        $driver = \Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException('refused', 2002));
        $this->breakglassChecker->expects($this->once())
            ->method('isBreakglassUser')
            ->willThrowException(new \Doctrine\DBAL\Exception\ConnectionException($driver, null));

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: false,
                forceBreakglass: true,
                queryEvents: false,
                httpRequestEvents: false,
                enabledEventTypes: [],
            ),
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        $logger->auditSQLEvent('SELECT * FROM patient_data', true);
        $logger->auditSQLEvent('SELECT * FROM patient_data', true);
    }

    public function testRecordLogItemPassesCorrectEventData(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->with(self::callback(function (Event $event): bool {
                self::assertSame('patient-record-select', $event->event);
                self::assertSame('drsmith', $event->user);
                self::assertSame('physicians', $event->group);
                self::assertSame(12345, $event->patientId);
                self::assertSame(1, $event->success);
                self::assertSame('patient-record', $event->category);
                return true;
            }));

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $this->config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        $logger->recordLogItem(
            success: 1,
            event: 'patient-record-select',
            user: 'drsmith',
            group: 'physicians',
            comments: 'Viewed patient record',
            patientId: 12345,
            category: 'patient-record',
        );
    }

    public function testRecordLogItemBase64EncodesComments(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->with(self::callback(function (Event $event): bool {
                self::assertSame(base64_encode('Plain text'), $event->comments);
                return true;
            }));

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $this->config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        $logger->recordLogItem(
            success: 1,
            event: 'login',
            user: 'testuser',
            group: 'testgroup',
            comments: 'Plain text',
        );
    }

    public function testRecordLogItemConvertsNullPatientIdString(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->with(self::callback(function (Event $event): bool {
                self::assertNull($event->patientId);
                return true;
            }));

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $this->config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        // Legacy code sometimes passes "NULL" as a string
        $logger->recordLogItem(
            success: 1,
            event: 'test-event',
            user: 'testuser',
            group: 'testgroup',
            comments: 'Test comments',
            patientId: 'NULL',
        );
    }

    /**
     * @return array<string, array{
     *   sql: string,
     *   enabled: bool,
     *   forceBreakglass: bool,
     *   isBreakglassUser: bool,
     *   expectLog: bool,
     * }>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function breakglassOverrideProvider(): array
    {
        return [
            'breakglass active: logs despite disabled config' => [
                'sql' => 'SELECT * FROM patient_data WHERE pid = 1',
                'enabled' => false,
                'forceBreakglass' => true,
                'isBreakglassUser' => true,
                'expectLog' => true,
            ],
            'breakglass config off: skips even if user in group' => [
                'sql' => 'SELECT * FROM patient_data WHERE pid = 1',
                'enabled' => false,
                'forceBreakglass' => false,
                'isBreakglassUser' => true,
                'expectLog' => false,
            ],
            'user not in breakglass group: skips even if config on' => [
                'sql' => 'SELECT * FROM patient_data WHERE pid = 1',
                'enabled' => false,
                'forceBreakglass' => true,
                'isBreakglassUser' => false,
                'expectLog' => false,
            ],
            'breakglass does not override select from unknown table' => [
                'sql' => 'SELECT * FROM some_unknown_table',
                'enabled' => false,
                'forceBreakglass' => true,
                'isBreakglassUser' => true,
                'expectLog' => false,
            ],
        ];
    }

    #[DataProvider('breakglassOverrideProvider')]
    public function testAuditSQLEventBreakglassOverride(
        string $sql,
        bool $enabled,
        bool $forceBreakglass,
        bool $isBreakglassUser,
        bool $expectLog,
    ): void {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($expectLog ? $this->once() : $this->never())
            ->method('record');

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'testuser',
                'authProvider' => 'default',
                default => null,
            });

        $this->breakglassChecker->method('isBreakglassUser')
            ->willReturn($isBreakglassUser);

        $config = new AuditConfig(
            enabled: $enabled,
            forceBreakglass: $forceBreakglass,
            queryEvents: true,
            httpRequestEvents: false,
            enabledEventTypes: [EventCategory::PatientRecord, EventCategory::Other],
        );

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        $logger->auditSQLEvent($sql, true);
    }

    /**
     * Statements emitted by the two database layers to control transactions.
     *
     * ADODB emits BEGIN/COMMIT/ROLLBACK; the DBAL logging middleware emits
     * START TRANSACTION/COMMIT/ROLLBACK plus SAVEPOINT statements for nested
     * transactions. Legacy call sites additionally toggle autocommit directly.
     *
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function transactionControlStatementProvider(): array
    {
        return [
            'adodb begin' => ['BEGIN'],
            'dbal start transaction' => ['START TRANSACTION'],
            'commit' => ['COMMIT'],
            'rollback' => ['ROLLBACK'],
            'dbal savepoint' => ['SAVEPOINT DOCTRINE_1'],
            'dbal release savepoint' => ['RELEASE SAVEPOINT DOCTRINE_1'],
            'dbal rollback to savepoint' => ['ROLLBACK TO SAVEPOINT DOCTRINE_1'],
            'autocommit off' => ['SET autocommit=0'],
            'autocommit on' => ['SET autocommit=1'],
            'autocommit with spaces' => ['SET AUTOCOMMIT = 1'],
            'trailing semicolon' => ['START TRANSACTION;'],
            'lowercase' => ['start transaction'],
            'leading whitespace' => ["  COMMIT\n"],
        ];
    }

    #[DataProvider('transactionControlStatementProvider')]
    public function testAuditSQLEventSkipsTransactionControl(string $sql): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())
            ->method('record');

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'testuser',
                'authProvider' => 'default',
                default => null,
            });

        // Maximally permissive config plus breakglass, so nothing but the
        // transaction-control check itself can be responsible for the skip.
        $this->breakglassChecker->method('isBreakglassUser')
            ->willReturn(true);

        $config = new AuditConfig(
            enabled: true,
            forceBreakglass: true,
            queryEvents: true,
            httpRequestEvents: true,
            enabledEventTypes: EventCategory::cases(),
        );

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        $logger->auditSQLEvent($sql, true);
    }

    /**
     * Guards the provider above against becoming vacuous: a statement that
     * merely starts with a transaction-control keyword must still be audited.
     */
    public function testAuditSQLEventStillLogsStatementsWithTransactionKeywordPrefix(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record');

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'testuser',
                'authProvider' => 'default',
                default => null,
            });

        $config = new AuditConfig(
            enabled: true,
            forceBreakglass: false,
            queryEvents: true,
            httpRequestEvents: true,
            enabledEventTypes: EventCategory::cases(),
        );

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );

        $logger->auditSQLEvent('UPDATE patient_data SET committed = 1 WHERE pid = 1', true);
    }

    public function testPatientRecordEventUsesSessionPatientByDefault(): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, '7');

        $logger->auditSQLEvent('SELECT * FROM patient_data WHERE pid = ?', true, [42]);

        self::assertCount(1, $events);
        self::assertSame(7, $events[0]->patientId);
    }

    public function testPatientRecordEventUsesRequestPatientOverSession(): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, '7');

        $logger->setRequestPatientId(42);
        $logger->auditSQLEvent('SELECT * FROM patient_data WHERE pid = ?', true, [42]);

        self::assertCount(1, $events);
        self::assertSame(42, $events[0]->patientId);
    }

    public function testClearingRequestPatientFallsBackToSession(): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, 7);

        $logger->setRequestPatientId(42);
        $logger->setRequestPatientId(null);
        $logger->auditSQLEvent('SELECT * FROM patient_data WHERE pid = ?', true, [42]);

        self::assertCount(1, $events);
        self::assertSame(7, $events[0]->patientId);
    }

    public function testNonPatientRecordEventIgnoresRequestPatient(): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, '7');

        $logger->setRequestPatientId(42);
        $logger->auditSQLEvent('UPDATE users SET active = ? WHERE id = ?', true, [1, 3]);

        self::assertCount(1, $events);
        self::assertSame(0, $events[0]->patientId);
    }

    public function testSqlEventCommentQuotesEachBind(): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, '7');

        $logger->auditSQLEvent('UPDATE users SET active = ? WHERE id = ? AND note = ?', true, [1, null, ['x']]);

        self::assertCount(1, $events);
        self::assertSame(
            base64_encode("UPDATE users SET active = ? WHERE id = ? AND note = ? ('1','','array')"),
            $events[0]->comments,
        );
    }

    #[DataProvider('unusableSessionPidProvider')]
    public function testPatientRecordEventRecordsZeroWithoutUsableSessionPatient(mixed $sessionPid): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, $sessionPid);

        $logger->auditSQLEvent('SELECT * FROM patient_data WHERE pid = ?', true, [42]);

        self::assertCount(1, $events);
        self::assertSame(0, $events[0]->patientId);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableSessionPidProvider(): array
    {
        return [
            'unset' => [null],
            'empty string' => [''],
            'non-numeric string' => ['abc'],
            'negative int' => [-1],
        ];
    }

    #[DataProvider('nonPositivePidProvider')]
    public function testSetRequestPatientIdRejectsNonPositive(int $pid): void
    {
        $events = [];
        $logger = $this->patientRecordLogger($events, null);

        $this->expectException(\InvalidArgumentException::class);
        $logger->setRequestPatientId($pid);
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonPositivePidProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    /**
     * A logger with patient-record and security-administration events on that
     * appends every recorded event to $events.
     *
     * @param list<Event> $events
     */
    /**
     * A logger with patient-record and security-administration events on that
     * appends every recorded event to $events.
     *
     * @param list<Event> $events
     */
    private function patientRecordLogger(array &$events, mixed $sessionPid): EventAuditLogger
    {
        $this->session->method('get')->willReturnCallback(
            fn (string $name): mixed => $name === 'pid' ? $sessionPid : null
        );
        $sink = $this->createMock(SinkInterface::class);
        $sink->method('record')->willReturnCallback(
            function (Event $event) use (&$events): void {
                $events[] = $event;
            }
        );

        return new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: false,
                queryEvents: true,
                httpRequestEvents: false,
                enabledEventTypes: [EventCategory::PatientRecord, EventCategory::SecurityAdministration],
            ),
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );
    }

    public function testRequestModeRecordsOneSummaryForSeveralSelects(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [4]);
        $logger->auditSQLEvent('SELECT id FROM forms WHERE pid = ?', true, [4]);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('selects=2', $comments);
        self::assertStringContainsString('tables=patient_data,forms', $comments);
        self::assertStringNotContainsString('pid = ?', $comments);
    }

    public function testRequestModeFlushesWhenTheAttributedPatientChanges(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->setRequestPatientId(4);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [4]);
        $logger->setRequestPatientId(9);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [9]);
        $logger->flushPendingQuerySummary();

        self::assertCount(2, $captured);
        self::assertSame(4, $captured[0]->patientId);
        self::assertSame(9, $captured[1]->patientId);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame('patient-record-select', $captured[1]->event);
    }

    public function testRequestModeSeparatesASessionPatientChange(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method("record")
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $pid = "4";
        $this->session->method("get")
            ->willReturnCallback(function (string $key) use (&$pid): ?string {
                return match ($key) {
                    "authUser" => "drwho",
                    "authProvider" => "default",
                    "pid" => $pid,
                    default => null,
                };
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent("SELECT id FROM patient_data WHERE pid = ?", true, [4]);
        $pid = "9";
        $logger->auditSQLEvent("SELECT id FROM forms WHERE pid = ?", true, [9]);
        $logger->flushPendingQuerySummary();

        self::assertCount(2, $captured);
        self::assertSame(4, $captured[0]->patientId);
        self::assertSame(9, $captured[1]->patientId);
    }

    public function testStatementModeStillRecordsEachSelect(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))->method('record');

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Statement, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [4]);
        $logger->auditSQLEvent('SELECT id FROM forms WHERE pid = ?', true, [4]);
    }

    public function testBreakglassKeepsARowPerSelect(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))->method('record');

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                default => null,
            });
        $this->breakglassChecker->method('isBreakglassUser')->willReturn(true);

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, true);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true);
        $logger->auditSQLEvent('SELECT id FROM forms WHERE pid = ?', true);
    }

    public function testAChangeFlushesTheSelectSummaryFirst(): void
    {
        $events = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$events): void {
                $events[] = $event->event;
            });

        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true);
        $logger->auditSQLEvent('UPDATE patient_data SET fname = ? WHERE pid = ?', true, ['A', 4]);

        self::assertSame(['patient-record-select', 'patient-record-update'], $events);
    }

    public function testRequestModeHoldsOneSummaryPerPatientAndOneForNoPatientAcrossAlternatingReads(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'admin',
                'authProvider' => 'default',
                'pid' => '1',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, EventCategory::cases());
        // Simulate demographics.php alternating patient-record and non-patient reads
        $logger->auditSQLEvent('SELECT * FROM patient_data WHERE pid = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM users WHERE username = ?', true, ['admin']);
        $logger->auditSQLEvent('SELECT * FROM forms WHERE pid = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM prescriptions WHERE patient_id = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM lists WHERE pid = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM openemr_postcalendar_events WHERE pc_pid = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM billing WHERE pid = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM users WHERE id = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM insurance_data WHERE pid = ?', true, [1]);
        $logger->auditSQLEvent('SELECT * FROM prescriptions WHERE active = 1', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(2, $captured);
        self::assertSame(1, $captured[0]->patientId);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertStringContainsString('selects=5;', Base64::decode($captured[0]->comments));
        self::assertStringContainsString('patient_data', Base64::decode($captured[0]->comments));
        self::assertStringContainsString('insurance_data', Base64::decode($captured[0]->comments));

        self::assertNull($captured[1]->patientId);
        self::assertStringContainsString('selects=5;', Base64::decode($captured[1]->comments));
        self::assertStringContainsString('users', Base64::decode($captured[1]->comments));
        self::assertStringContainsString('prescriptions', Base64::decode($captured[1]->comments));
        self::assertStringContainsString('openemr_postcalendar_events', Base64::decode($captured[1]->comments));
    }

    public function testRequestModeFlushesAllKeyedSummariesInFirstReadOrderBeforeWrite(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(4))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, EventCategory::cases());
        $logger->auditSQLEvent('SELECT id FROM users WHERE id = ?', true, [1]);
        $logger->setRequestPatientId(4);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [4]);
        $logger->setRequestPatientId(9);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [9]);
        $logger->setRequestPatientId(4);
        $logger->auditSQLEvent('SELECT id FROM forms WHERE pid = ?', true, [4]);
        $logger->auditSQLEvent('SELECT id FROM prescriptions WHERE id = ?', true, [2]);
        $logger->auditSQLEvent('UPDATE patient_data SET fname = ? WHERE pid = ?', true, ['A', 4]);

        self::assertCount(4, $captured);
        self::assertNull($captured[0]->patientId);
        self::assertStringContainsString('selects=2;', Base64::decode($captured[0]->comments));
        self::assertSame(4, $captured[1]->patientId);
        self::assertStringContainsString('selects=2;', Base64::decode($captured[1]->comments));
        self::assertSame(9, $captured[2]->patientId);
        self::assertStringContainsString('selects=1;', Base64::decode($captured[2]->comments));
        self::assertSame('patient-record-update', $captured[3]->event);
    }

    public function testRequestModeFlushesAllKeyedSummariesWhenUserOrGroupChanges(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(3))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $user = 'drwho';
        $group = 'default';
        $this->session->method('get')
            ->willReturnCallback(function (string $key) use (&$user, &$group): ?string {
                return match ($key) {
                    'authUser' => $user,
                    'authProvider' => $group,
                    'pid' => '4',
                    default => null,
                };
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, EventCategory::cases());
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [4]);
        $logger->auditSQLEvent('SELECT id FROM users WHERE id = ?', true, [1]);
        $user = 'nurse';
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [4]);
        $logger->flushPendingQuerySummary();

        self::assertCount(3, $captured);
        self::assertSame('drwho', $captured[0]->user);
        self::assertSame(4, $captured[0]->patientId);
        self::assertSame('drwho', $captured[1]->user);
        self::assertNull($captured[1]->patientId);
        self::assertSame('nurse', $captured[2]->user);
        self::assertSame(4, $captured[2]->patientId);
    }

    public function testAPatientReadDoesNotKeepAnUnattributedSummary(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data', true);
        $logger->setRequestPatientId(4);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(2, $captured);
        self::assertNull($captured[0]->patientId);
        self::assertSame(4, $captured[1]->patientId);
    }

    /**
     * @param list<EventCategory> $types
     */
    private function loggerWith(
        SinkInterface&MockObject $sink,
        AuditQueryDetail $detail,
        bool $forceBreakglass,
        array $types = [EventCategory::PatientRecord],
    ): EventAuditLogger {
        return new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: $forceBreakglass,
                queryEvents: true,
                httpRequestEvents: false,
                enabledEventTypes: $types,
                queryDetail: $detail,
            ),
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );
    }

    public function testRequestModeNamesVitalsAndAMedicationList(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent("SELECT id FROM lists WHERE type = 'medication' AND pid = 4", true);
        $logger->auditSQLEvent('SELECT id FROM form_vitals WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame(4, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=lists,form_vitals', $comments);
        self::assertStringContainsString('data=Medication,Billing', $comments);
    }

    public function testAnUnknownFormTableIsStillNamed(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM form_echo WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=form_echo', $comments);
        self::assertStringContainsString('data=Billing', $comments);
    }

    public function testAFailedSummaryDoesNotJoinTheNextRead(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                if ($captured === []) {
                    $captured[] = $event;
                    throw new class ('The audit database is down') extends \RuntimeException implements
                        \Doctrine\DBAL\Exception
                    {
                    };
                }
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();
        $logger->auditSQLEvent('SELECT id FROM forms WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(2, $captured);
        $comments = Base64::decode($captured[1]->comments, true);
        self::assertStringContainsString('tables=forms', $comments);
        self::assertStringNotContainsString('patient_data', $comments);
    }

    /**
     * A form table after FROM stays a patient record when users is joined.
     */
    public function testAFormReadJoinedToUsersStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id FROM form_echo JOIN users ON users.id = 1 WHERE pid = 4',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=users,form_echo', $comments);
    }

    /**
     * A users row joined to a chart is the chart read, not security administration.
     */
    public function testAUsersReadJoinedToAPatientStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT u.id FROM users JOIN patient_data ON patient_data.providerID = users.id WHERE patient_data.pid = 4',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=patient_data,users', $comments);
    }

    /**
     * A comma join is still a join. FROM users, patient_data is the chart.
     */
    public function testAUsersCommaJoinToAPatientStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT u.id FROM users u, patient_data WHERE patient_data.providerID = u.id AND patient_data.pid = 4',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=patient_data,users', $comments);
    }

    /**
     * A column named in the select list is not a joined table.
     */
    public function testANestedFromStaysOnTheOuterPatient(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT p.*, (SELECT username FROM users LIMIT 1) AS provider_name FROM patient_data p',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=patient_data,users', $comments);
    }

    public function testAUnionReadOfTheChartIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id FROM users UNION SELECT pid FROM patient_data',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testAnIntersectArmStillSeesItsFromTable(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id FROM users INTERSECT SELECT pid FROM billing',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testASelectListSubqueryOfTheChartIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id, (SELECT pid FROM patient_data LIMIT 1) AS pid FROM users',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testAUnionReadOfTheChartIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id FROM users UNION SELECT pid FROM patient_data',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testASelectListSubqueryOfTheChartIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id, (SELECT pid FROM patient_data LIMIT 1) AS pid FROM users',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testAJoinedReadNamesEveryOuterTable(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT p.* FROM patient_data p JOIN insurance_data i ON i.pid = p.pid',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('patient_data', $comments);
        self::assertStringContainsString('insurance_data', $comments);
    }

    public function testAChangedGroupStartsANewSelectSummary(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $provider = 'default';
        $this->session->method('get')
            ->willReturnCallback(function (string $key) use (&$provider): ?string {
                return match ($key) {
                    'authUser' => 'drwho',
                    'authProvider' => $provider,
                    'pid' => '4',
                    default => null,
                };
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = 4', true);
        $provider = 'physicians';
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(2, $captured);
        self::assertSame('default', $captured[0]->group);
        self::assertSame('physicians', $captured[1]->group);
    }

    public function testRecordLogItemWritesTheSelectSummaryFirst(): void
    {
        $events = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$events): void {
                $events[] = $event->event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true);
        $logger->recordLogItem(1, 'api', 'drwho', 'default', 'api', 4, 'other');

        self::assertSame(['patient-record-select', 'api'], $events);
    }

    /**
     * A real prescription join is an order read. A comment is not.
     */
    public function testARealPrescriptionJoinIsAnOrderRead(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith(
            $sink,
            AuditQueryDetail::Request,
            false,
            [EventCategory::PatientRecord, EventCategory::Order],
        );
        $logger->auditSQLEvent(
            'SELECT id FROM users u JOIN prescriptions p ON p.provider_id = u.id',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('order-select', $captured[0]->event);
    }

    public function testAChainColumnNameDoesNotSkipAPatientRead(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT fname AS log_chain_anchor FROM patient_data WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testAJoinInsideACommentIsNotAPrescription(): void
    {
        $types = [EventCategory::PatientRecord, EventCategory::Order];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, $types);
        $logger->auditSQLEvent('SELECT id FROM users /* JOIN prescriptions */', true);
        $logger->flushPendingQuerySummary();

        $captured = [];
        $real = $this->createMock(SinkInterface::class);
        $real->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $joined = $this->loggerWith($real, AuditQueryDetail::Request, false, $types);
        $joined->auditSQLEvent('SELECT id FROM prescriptions WHERE patient_id = 4', true);
        $joined->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('order-select', $captured[0]->event);
    }

    public function testAChainColumnNameDoesNotSkipAPatientRead(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('SELECT fname AS log_chain_anchor FROM patient_data WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    /**
     * A users row joined only to another security table stays security administration.
     */
    public function testAUsersReadJoinedToSecurityStaysSecurity(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith(
            $sink,
            AuditQueryDetail::Request,
            false,
            [EventCategory::SecurityAdministration],
        );
        $logger->auditSQLEvent(
            'SELECT id FROM users JOIN gacl_aro ON gacl_aro.value = users.username',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('security-administration-select', $captured[0]->event);
    }

    public function testAPrescriptionReadDoesNotUseTheOpenChart(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: false,
                queryEvents: true,
                httpRequestEvents: false,
                enabledEventTypes: [EventCategory::Order],
                queryDetail: AuditQueryDetail::Request,
            ),
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );
        $logger->auditSQLEvent('SELECT id, drug FROM prescriptions WHERE patient_id = 4', true);
        $logger->flushPendingQuerySummary();

        self::assertSame('order-select', $captured[0]->event);
        self::assertNull($captured[0]->patientId);
    }

    /**
     * A database-qualified chart table is still the chart.
     */
    public function testAQualifiedPatientTableStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT u.id FROM users JOIN `openemr` . `patient_data` ON patient_data.providerID = users.id',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    /**
     * A prescription change keeps its own patient. The open chart is for reads.
     */
    public function testAPrescriptionWriteDoesNotUseTheOpenChart(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: false,
                queryEvents: true,
                httpRequestEvents: false,
                enabledEventTypes: [EventCategory::Order],
                queryDetail: AuditQueryDetail::Statement,
            ),
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
        );
        $logger->auditSQLEvent("UPDATE prescriptions SET drug = 'x' WHERE patient_id = 9", true);

        self::assertSame('order-update', $captured[0]->event);
        self::assertSame(0, $captured[0]->patientId);
    }

    public function testABacktickAssignmentStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE `users` u JOIN `patient_data` p ON p.providerID = u.id SET `p`.`fname` = 'a' WHERE p.pid = 9",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
    }

    public function testClearingALayoutFormFieldStaysAPatientRecordDelete(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '7',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Statement, false);
        $logger->auditSQLEvent(
            'DELETE FROM lbf_data WHERE form_id = ? AND field_id = ?',
            true,
            [1, 'field'],
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(7, $captured[0]->patientId);
    }

    public function testAMultiTableDeleteStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE users, patient_data FROM users JOIN patient_data ON patient_data.providerID = users.id WHERE users.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testADeleteUsingStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM users, patient_data USING users JOIN patient_data ON patient_data.providerID = users.id WHERE users.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAJoinUsingDoesNotHideTheDeletedPatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE patient_data FROM users JOIN helper USING (id) JOIN patient_data ON patient_data.pid = helper.pid WHERE users.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testADeleteUsingStillWinsWhenALaterJoinUsesColumns(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM users, patient_data USING users JOIN patient_data USING (providerID) WHERE users.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAFormUpdateJoinedThroughAHelperStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u JOIN helper h ON h.uid = u.id JOIN form_echo f ON f.pid = h.pid SET h.flag = 1, f.note = 'a'",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testASchemaQualifiedPatientUpdateStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users JOIN openemr.patient_data ON openemr.patient_data.providerID = users.id SET openemr.patient_data.fname = 'a'",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAParenthesizedJoinStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT u.id FROM users u JOIN (patient_data p JOIN insurance_data i ON i.pid = p.pid) ON p.providerID = u.id',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('insurance_data', $comments);
    }

    public function testACommonTableInsideAJoinListStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH cte_p AS (SELECT pid FROM patient_data) SELECT t.id FROM temp_queue t JOIN (helper h JOIN cte_p c ON c.pid = h.pid) ON h.tid = t.id',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAQuotedCommonTableInsideAJoinListStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH cte_p AS (SELECT pid FROM patient_data) SELECT t.id FROM temp_queue t JOIN (helper h JOIN `cte_p` c ON c.pid = h.pid) ON h.tid = t.id',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testADeleteUsingAParenthesizedJoinStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM users, patient_data USING (users JOIN patient_data ON patient_data.providerID = users.id) WHERE users.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testACommaInsideAJoinListStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT u.id FROM users u JOIN (helper h, patient_data p) ON p.providerID = u.id',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testADeleteOfAScratchTableIsNotAPatientDelete(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM temp_queue WHERE pid IN (SELECT pid FROM patient_data)',
            true,
        );
    }

    public function testASecondUnionArmKeepsTheChart(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH t AS (SELECT id FROM temp_queue), p AS (SELECT pid FROM patient_data) (SELECT id FROM t LIMIT 1) UNION (SELECT pid FROM p LIMIT 1)',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testADeleteOfAFormAliasStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE f FROM users u JOIN form_echo f ON f.user = u.username WHERE u.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testACommaUpdateStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users, patient_data SET patient_data.fname = 'a' WHERE patient_data.providerID = users.id",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAStraightJoinReadStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT u.id FROM users u STRAIGHT_JOIN patient_data p ON p.providerID = u.id WHERE p.pid = 4',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testAScratchTableJoinedToACommonTableIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH cte_p AS (SELECT pid FROM patient_data) SELECT t.id FROM temp_queue t JOIN cte_p c ON c.pid = t.pid',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testACommonTableJoinedToTheChartIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH recent AS (SELECT t.id, p.pid FROM temp_queue t JOIN patient_data p ON p.pid = t.pid) SELECT * FROM recent',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }


    /**
     * A chart read that also joins audit metadata is still the chart.
     */
    public function testAChartReadJoinedToTheChainIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT patient_data.pid FROM patient_data JOIN log_comment_encrypt ON log_comment_encrypt.log_id = 1',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
    }

    /**
     * Updating the chart stays on the chart when the statement also joins users.
     */
    public function testAnUpdateOfTheChartJoinedToUsersStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'UPDATE patient_data p JOIN users u ON u.id = p.providerID SET p.providerID = 1 WHERE p.pid = 9',
            true,
        );

        self::assertSame('patient-record-update', $captured[0]->event);
    }

    /**
     * A WHERE subquery is part of the summary. The category stays on the outer table.
     */
    public function testAWhereSubqueryIsNamedWithoutReplacingTheCategory(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT * FROM lists WHERE pid IN (SELECT pid FROM form_encounter WHERE pid = 1)',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=lists,form_encounter', $comments);
    }

    /**
     * SET names the chart, even when users is the first joined table.
     */
    public function testAnUpdateAssignsTheChartWhenUsersIsJoinedFirst(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u JOIN patient_data p ON p.providerID = u.id SET p.fname = 'a' WHERE p.pid = 9",
            true,
        );

        self::assertSame('patient-record-update', $captured[0]->event);
    }

    /**
     * An unrecognized statement is its own row. It is not held until shutdown.
     */
    public function testAnUnrecognizedStatementIsNotASelectSummary(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('OPTIMIZE TABLE form_vitals', true);

        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('OPTIMIZE TABLE form_vitals', $comments);
        self::assertStringNotContainsString('user action', $comments);
    }

    public function testACreateAsSelectIsNotASelectSummary(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $statement = 'CREATE TEMPORARY TABLE tmp AS SELECT * FROM patient_data WHERE pid = 4';
        $logger->auditSQLEvent($statement, true);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString($statement, $comments);
        self::assertStringNotContainsString('user action', $comments);
    }

    public function testLegacyAndDbalReadsShareOneSummaryWithTheRequestPatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            default => null,
        });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $auditor = new QueryAuditor($logger);
        $logger->setRequestPatientId(7);

        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = ?', true, [7]);
        $auditor->startQuery('SELECT id FROM insurance_data WHERE pid = ?', [7]);
        $auditor->stopQuery(null);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(7, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('selects=2', $comments);
        self::assertStringContainsString('tables=patient_data,insurance_data', $comments);
    }

    public function testResolveSiteDirFallsBackToOpenemrSiteWhenOeSiteDirIsUnset(): void
    {
        $bag = new \OpenEMR\Core\OEGlobalsBag();
        $resolved = EventAuditLogger::resolveSiteDir($bag, envSite: 'default');

        $this->assertStringEndsWith('/sites/default', $resolved);
    }

    public function testDisabledCategoryWriteSplitsBufferedReadSummariesAndKeepsFirstReadTime(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(static function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(static fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $times = [
            new \DateTimeImmutable('2026-12-27 10:00:00'),
            new \DateTimeImmutable('2026-12-27 10:05:00'),
            new \DateTimeImmutable('2026-12-27 10:10:00'),
        ];
        $idx = 0;
        $clock = new class ($times, $idx) implements \Psr\Clock\ClockInterface
        {
            /** @param list<\DateTimeImmutable> $times */
            public function __construct(private array $times, private int &$idx)
            {
            }

            public function now(): \DateTimeImmutable
            {
                $t = $this->times[min($this->idx, count($this->times) - 1)];
                $this->idx++;
                return $t;
            }
        };

        // PatientRecord enabled; Other (e.g. users/list_options) disabled
        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: false,
                queryEvents: true,
                httpRequestEvents: false,
                enabledEventTypes: [EventCategory::PatientRecord],
                queryDetail: AuditQueryDetail::Request,
            ),
            breakglassChecker: $this->breakglassChecker,
            clock: $clock,
        );

        $logger->auditSQLEvent('SELECT id FROM patient_data WHERE pid = 4', true);
        // Disabled-category write must flush the first read summary
        $logger->auditSQLEvent('UPDATE list_options SET title = ? WHERE option_id = ?', true, ['X', 'y']);
        $logger->auditSQLEvent('SELECT fname FROM patient_data WHERE pid = 4', true);
        $logger->flushPendingQuerySummary();

        $this->assertCount(2, $captured);
        $this->assertSame('2026-12-27 10:00:00', $captured[0]->current_datetime);
        $this->assertSame('2026-12-27 10:05:00', $captured[1]->current_datetime);
    }

    public function testResolveSiteDirRespectsExplicitEmptyEnvSiteOverride(): void
    {
        $previous = getenv('OPENEMR_SITE');
        putenv('OPENEMR_SITE=env-site');
        try {
            $resolved = EventAuditLogger::resolveSiteDir(new \OpenEMR\Core\OEGlobalsBag(), envSite: '');
            self::assertStringEndsWith('/sites/default', $resolved);
        } finally {
            putenv($previous === false ? 'OPENEMR_SITE' : 'OPENEMR_SITE=' . $previous);
        }
    }

    public function testResolveSiteDirReadsOpenemrSiteFromEnvArray(): void
    {
        $hadEnv = array_key_exists('OPENEMR_SITE', $_ENV);
        $previousEnv = $_ENV['OPENEMR_SITE'] ?? null;
        $previous = getenv('OPENEMR_SITE');
        $_ENV['OPENEMR_SITE'] = 'env-array-site';
        putenv('OPENEMR_SITE=getenv-site');
        try {
            $resolved = EventAuditLogger::resolveSiteDir(new \OpenEMR\Core\OEGlobalsBag());
            self::assertStringEndsWith('/sites/env-array-site', $resolved);
        } finally {
            if ($hadEnv) {
                $_ENV['OPENEMR_SITE'] = $previousEnv;
            } else {
                unset($_ENV['OPENEMR_SITE']);
            }
            if ($previous === false) {
                putenv('OPENEMR_SITE');
            } else {
                putenv('OPENEMR_SITE=' . $previous);
            }
        }
    }

    #[BackupGlobals(true)]
    public function testFailedCliSettingsReadDoesNotCacheInstallDefaults(): void
    {
        $bag = new \OpenEMR\Core\OEGlobalsBag();
        $bag->remove('audit_events_query');
        $bag->remove('enable_auditlog');
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchAllAssociative')->willThrowException(
            new class ('settings read failed') extends \Exception implements \Doctrine\DBAL\Exception {
            }
        );
        $method = new \ReflectionMethod(EventAuditLogger::class, 'loadAuditGlobalsFromSite');
        try {
            $method->invoke(null, $bag, $conn);
            self::fail('A failed settings read must be rethrown');
        } catch (\Doctrine\DBAL\Exception) {
            self::assertFalse($bag->has('audit_events_query'));
            self::assertFalse($bag->has('enable_auditlog'));
        }
    }

    #[BackupGlobals(true)]
    public function testLoadAuditGlobalsFromSitePrefersStoredValuesAndDefaultsMissingRows(): void
    {
        $bag = new \OpenEMR\Core\OEGlobalsBag();
        $bag->remove('audit_events_scheduling');
        $bag->remove('audit_events_patient-record');
        $conn = $this->createStub(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchAllAssociative')->willReturn([
            ['gl_name' => 'audit_events_scheduling', 'gl_value' => '0'],
        ]);
        $method = new \ReflectionMethod(EventAuditLogger::class, 'loadAuditGlobalsFromSite');
        $method->invoke(null, $bag, $conn);

        self::assertSame('0', $bag->getString('audit_events_scheduling'));
        self::assertSame('1', $bag->getString('audit_events_patient-record'));
    }

    public function testLocalAuditRowsAreWrittenBeforeForwardingToAtna(): void
    {
        $order = [];
        $localSink = new class ($order) implements \OpenEMR\Common\Logging\Audit\SinkInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order)
            {
            }

            public function record(\OpenEMR\Common\Logging\Audit\Event $event): void
            {
                $this->order[] = 'local:' . $event->event;
            }
        };
        $forwarder = new class ($order) implements \OpenEMR\Common\Logging\Audit\SinkInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order)
            {
            }

            public function record(\OpenEMR\Common\Logging\Audit\Event $event): void
            {
                $this->order[] = 'forward:' . $event->event;
            }
        };

        $session = new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage(),
        );
        $session->set('authUser', 'admin');
        $session->set('authProvider', 'Default');

        $config = new AuditConfig(
            enabled: true,
            forceBreakglass: false,
            queryEvents: true,
            httpRequestEvents: false,
            enabledEventTypes: [EventCategory::SecurityAdministration],
            queryDetail: AuditQueryDetail::Request,
        );

        $breakglass = $this->createStub(BreakglassCheckerInterface::class);
        $breakglass->method('isBreakglassUser')->willReturn(false);

        $clock = $this->createStub(\Psr\Clock\ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2027-01-01 12:00:00', new \DateTimeZone('UTC')));

        $logger = new EventAuditLogger(
            sink: $localSink,
            session: $session,
            config: $config,
            breakglassChecker: $breakglass,
            clock: $clock,
            forwarder: $forwarder,
        );

        $logger->auditSQLEvent('SELECT id FROM users WHERE id = 1', true, []);
        $logger->auditSQLEvent('UPDATE users SET fname = ? WHERE id = 1', true, ['Alice']);

        self::assertSame([
            'local:security-administration-select',
            'local:security-administration-update',
            'forward:security-administration-select',
            'forward:security-administration-update',
        ], $order);
    }

    public function testFlushAuditWritesForwardsPendingSummary(): void
    {
        $order = [];
        $localSink = new class ($order) implements \OpenEMR\Common\Logging\Audit\SinkInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order)
            {
            }

            public function record(\OpenEMR\Common\Logging\Audit\Event $event): void
            {
                $this->order[] = 'local:' . $event->event;
            }
        };
        $forwarder = new class ($order) implements \OpenEMR\Common\Logging\Audit\SinkInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order)
            {
            }

            public function record(\OpenEMR\Common\Logging\Audit\Event $event): void
            {
                $this->order[] = 'forward:' . $event->event;
            }
        };

        $session = new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage(),
        );
        $session->set('authUser', 'admin');
        $session->set('authProvider', 'Default');

        $config = new AuditConfig(
            enabled: true,
            forceBreakglass: false,
            queryEvents: true,
            httpRequestEvents: false,
            enabledEventTypes: [EventCategory::SecurityAdministration],
            queryDetail: AuditQueryDetail::Request,
        );

        $breakglass = $this->createStub(BreakglassCheckerInterface::class);
        $breakglass->method('isBreakglassUser')->willReturn(false);

        $clock = $this->createStub(\Psr\Clock\ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2027-01-01 12:00:00', new \DateTimeZone('UTC')));

        $logger = new EventAuditLogger(
            sink: $localSink,
            session: $session,
            config: $config,
            breakglassChecker: $breakglass,
            clock: $clock,
            forwarder: $forwarder,
        );

        $logger->auditSQLEvent('SELECT id FROM users WHERE id = 1', true, []);
        $logger->flushAuditWrites();

        self::assertSame([
            'local:security-administration-select',
            'forward:security-administration-select',
        ], $order);
    }

    public function testAChainReadWithAPatientSubqueryIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT (SELECT fname FROM patient_data WHERE pid = 9) AS name, chain FROM log_chain_anchor',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testACommonTableExpressionReadKeepsTheChart(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH chart AS (SELECT pid FROM patient_data) SELECT * FROM chart',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testAnIgnoredPatientUpdateStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE IGNORE patient_data p SET p.fname = 'x' WHERE p.pid = 9",
            true,
        );

        self::assertSame('patient-record-update', $captured[0]->event);
    }

    public function testAStraightJoinReadOfTheChartIsNotDropped(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT p.pid FROM users u STRAIGHT_JOIN patient_data p ON p.providerID = u.id WHERE p.pid = 9',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAStraightJoinDeleteStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE users, p FROM users STRAIGHT_JOIN patient_data p ON p.providerID = users.id WHERE p.pid = 9',
            true,
        );

        self::assertSame('patient-record-delete', $captured[0]->event);
    }

    public function testADeleteOfThePatientAliasBesideUsersStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE users, p FROM users JOIN patient_data p ON p.providerID = users.id WHERE p.pid = 9',
            true,
        );

        self::assertSame('patient-record-delete', $captured[0]->event);
    }

    public function testAnUpdateOfThePatientThroughAUsersJoinIsRecorded(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u JOIN patient_data p ON p.providerID = u.id SET p.fname = 'x' WHERE p.pid = 9",
            true,
        );

        self::assertSame('patient-record-update', $captured[0]->event);
    }

    public function testACommaJoinedFormUpdateStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u, form_custom f SET f.note = 'x' WHERE f.pid = 9",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testACommaInsideTheJoinDoesNotReplaceTheForm(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u JOIN form_custom f ON f.pid IN (1, f) SET f.note = 'x' WHERE f.pid = 9",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testACommaJoinedOrderUpdateStaysOnTheOrder(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, [EventCategory::LabOrder]);
        $logger->auditSQLEvent(
            "UPDATE users u, procedure_order o SET o.order_status = 'x' WHERE o.provider_id = u.id",
            true,
        );
        self::assertSame('lab-order-update', $captured[0]->event);
    }

    public function testADeleteOfAJoinedFormAliasStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE f FROM users u JOIN form_custom f ON f.user = u.username WHERE f.pid = 9',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testADeleteOfAJoinedOrderAliasStaysOnTheOrder(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, [EventCategory::LabOrder]);
        $logger->auditSQLEvent(
            'DELETE o FROM users u JOIN procedure_order o ON o.provider_id = u.id WHERE o.procedure_order_id = 9',
            true,
        );
        self::assertSame('lab-order-delete', $captured[0]->event);
    }

    public function testADeleteOfTheUsersAliasIsNotAPatientDelete(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE u FROM users u JOIN patient_data p ON p.providerID = u.id WHERE p.pid = 9',
            true,
        );
    }

    public function testADeleteUsingNamesTheJoinedForm(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM users, form_custom USING users JOIN form_custom ON form_custom.user = users.username WHERE users.id = 1',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testASchemaQualifiedUsersDeleteIsNotAPatientDelete(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM openemr.users USING openemr.users JOIN patient_data ON patient_data.providerID = openemr.users.id WHERE patient_data.pid = 9',
            true,
        );
    }

    public function testAUsersDeleteBesideAScratchTableIsNotAPatientDelete(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM u, t USING users u JOIN temp_table t ON t.uid = u.id JOIN patient_data p ON p.providerID = u.id WHERE p.pid = 9',
            true,
        );
    }

    public function testAStarDeleteOfAFormAliasStaysOnThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE f.* FROM users u JOIN form_custom f ON f.user = u.username WHERE f.pid = 9',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testASchemaNamedUsersDeleteIsNotAPatientDelete(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'DELETE FROM form_billing.users USING form_billing.users JOIN patient_data ON patient_data.providerID = form_billing.users.id WHERE patient_data.pid = 9',
            true,
        );
    }

    public function testAStarDeleteOfAnOrderStaysOnTheOrder(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, [EventCategory::LabOrder]);
        $logger->auditSQLEvent(
            'DELETE FROM users.*, procedure_order.* USING users JOIN procedure_order ON procedure_order.provider_id = users.id WHERE users.id = 1',
            true,
        );
        self::assertSame('lab-order-delete', $captured[0]->event);
    }

    public function testANewlineBeforeSetStillRecordsThePatient(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->willReturnCallback(
            function (Event $event) use (&$captured): void {
                $captured[] = $event;
            }
        );
        $this->session->method('get')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'authUser' => 'drwho',
            'authProvider' => 'default',
            'pid' => '4',
            default => null,
        });
        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u\nJOIN patient_data p ON p.providerID = u.id\nSET p.fname = 'x' WHERE p.pid = 9",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    /**
     * A line comment ends at the newline, so the join is still a read.
     */
    public function testALineCommentDoesNotHideTheNextJoin(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "SELECT p.* FROM patient_data p -- chart\nJOIN insurance_data i ON i.pid = p.pid",
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
        self::assertStringContainsString('tables=patient_data,insurance_data', $comments);
    }

    /**
     * A WHERE subquery is part of the summary. The category stays on the outer table.
     */
    public function testAWhereSubqueryIsNamedWithoutReplacingTheCategory(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT * FROM lists WHERE pid IN (SELECT pid FROM form_encounter WHERE pid = 1)',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
        self::assertStringContainsString('tables=lists,form_encounter', $comments);
    }

    /**
     * ALTER is a schema change, not a chart read held until shutdown.
     */
    public function testAnAlterOfTheChartIsNotASelect(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('ALTER TABLE patient_data ADD COLUMN middle varchar(255)', true);

        self::assertSame('patient-record-alter', $captured[0]->event);
    }

    /**
     * An unrecognized statement is its own row. It is not held until shutdown.
     */
    public function testAnUnrecognizedStatementIsNotASelectSummary(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent('OPTIMIZE TABLE form_vitals', true);

        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
        self::assertStringContainsString('OPTIMIZE TABLE form_vitals', $comments);
        self::assertStringNotContainsString('user action', $comments);
    }

    public function testACommonTableExpressionSourceTableIsInTheSummary(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'WITH meds AS (SELECT patient_id FROM prescriptions) SELECT p.pid FROM patient_data p JOIN meds m ON m.patient_id = p.pid',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
        self::assertStringContainsString('prescriptions', $comments);
    }

    public function testAStringLiteralInsideSetDoesNotRedirectAUsersUpdate(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false, [EventCategory::SecurityAdministration]);
        $logger->auditSQLEvent(
            "UPDATE users\nSET username = 'demo, patient_data.fname = x'\nWHERE id = 1",
            true,
        );

        self::assertSame('security-administration-update', $captured[0]->event);
        self::assertSame(0, $captured[0]->patientId);
    }

    public function testAWhereInsideASetStringDoesNotHideALaterPatientAssignment(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willReturnCallback(function (Event $event) use (&$captured): void {
                $captured[] = $event;
            });
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            "UPDATE users u JOIN patient_data p ON p.providerID = u.id SET u.username = 'a where b', p.fname = 'x' WHERE p.pid = 9",
            true,
        );

        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }
}
