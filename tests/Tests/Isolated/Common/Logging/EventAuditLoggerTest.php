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

use Doctrine\DBAL\Exception\InvalidArgumentException;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Database\Middleware\QueryAuditor;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\AuditQueryDetail;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\EventCategory;
use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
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
     * Statement detail is required. The branch default summarizes selects and
     * would leave these assertions with an empty event list.
     *
     * @param list<Event> $events
     */
    private function patientRecordLogger(array &$events, mixed $sessionPid): EventAuditLogger
    {
        $this->session->method('get')->willReturnCallback(
            fn (string $name): mixed => match ($name) {
                'pid' => $sessionPid,
                'authUser' => 'drwho',
                'authProvider' => 'default',
                default => null,
            }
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
                queryDetail: AuditQueryDetail::Statement,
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
        self::assertStringContainsString('data=Medication,Vitals', $comments);
    }

    public function testAJoinedPrescriptionReadKeepsThePrescription(): void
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
        $logger->auditSQLEvent(
            'SELECT id FROM prescriptions JOIN form_echo ON form_echo.pid = prescriptions.patient_id',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('order-select', $captured[0]->event);
        self::assertNull($captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=prescriptions,form_echo', $comments);
        self::assertSame('order-select', $captured[0]->event);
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
        self::assertStringContainsString('data=Encounter Form', $comments);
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
        self::assertStringContainsString('tables=form_echo,users', $comments);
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

    public function testAnIntersectColumnIsNotTheBillingTable(): void
    {
        $captured = [];
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())
            ->method('record');
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id, owner FROM users INTERSECT SELECT id, billing FROM helper',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(0, $captured);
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
        self::assertStringContainsString('tables=patient_data,insurance_data', $comments);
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

    public function testASelectListNameIsNotAJoinedTable(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'SELECT id, patient_data.fname FROM users WHERE username = ?',
            true,
        );
        $logger->flushPendingQuerySummary();
    }

    public function testAJoinInsideACommentIsNotAPrescription(): void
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
            [EventCategory::PatientRecord, EventCategory::Order, EventCategory::SecurityAdministration],
        );
        $logger->auditSQLEvent('SELECT id FROM users /* JOIN prescriptions */', true);
        $logger->flushPendingQuerySummary();

        self::assertSame('security-administration-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringNotContainsString('prescriptions', $comments);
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
        $logger->auditSQLEvent('UPDATE prescriptions SET drug = \'x\' WHERE patient_id = 9', true);

        self::assertSame('order-update', $captured[0]->event);
        self::assertSame(0, $captured[0]->patientId);
    }

    /**
     * A comment before a write does not turn the write into a select summary.
     */
    public function testACommentedWriteIsNotASelectSummary(): void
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
        $logger->auditSQLEvent('/* note */ UPDATE patient_data SET fname = \'a\' WHERE pid = 9', true);

        self::assertSame('patient-record-update', $captured[0]->event);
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

    public function testASelectListInsideADerivedTableIsNotTheBillingTable(): void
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
            'SELECT u.id FROM users u JOIN (SELECT id, billing FROM helper) h ON h.id = u.id',
            true,
        );
        $logger->flushPendingQuerySummary();
    }

    public function testACommaInsideAFunctionIsNotTheBillingTable(): void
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
            'SELECT u.id FROM users u JOIN helper h ON COALESCE(h.owner, billing) = u.id',
            true,
        );
        $logger->flushPendingQuerySummary();
    }

    public function testADeleteFromAJoinListStaysOnThePatient(): void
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
            'DELETE p FROM (helper h JOIN patient_data p ON p.pid = h.pid)',
            true,
        );
        self::assertSame('patient-record-delete', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAnUpdateInsideAJoinListStaysOnThePatient(): void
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
            "UPDATE temp_queue t JOIN (helper h JOIN patient_data p ON p.pid = h.pid) ON h.tid = t.id SET p.fname = 'a'",
            true,
        );
        self::assertSame('patient-record-update', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    public function testAnUpdateOfAScratchTableIsNotAPatientWrite(): void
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
            "UPDATE temp_queue t JOIN patient_data p ON p.pid = t.pid SET t.status = 'done'",
            true,
        );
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

    public function testAWhereSubqueryOnAScratchTableStaysOnThePatient(): void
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
            'SELECT t.id FROM temp_queue t WHERE t.pid IN (SELECT pid FROM patient_data)',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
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

    public function testAWrappedUnionAfterACommonTableIsOneSummary(): void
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
        $sql = 'WITH p AS (SELECT pid FROM patient_data) (SELECT pid FROM p LIMIT 1) UNION (SELECT pid FROM p LIMIT 1)';
        $logger->auditSQLEvent($sql, true);
        $logger->auditSQLEvent($sql, true);
        self::assertSame([], $captured);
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

    public function testAParenthesizedUnionIsOneChartRead(): void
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
            '(SELECT id FROM users WHERE id = 1 LIMIT 1) UNION (SELECT pid FROM patient_data WHERE pid = 4 LIMIT 1)',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
    }

    public function testExtractDoesNotReplaceTheChartTable(): void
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
            'WITH ages AS (SELECT EXTRACT(YEAR FROM dob) AS y FROM patient_data) SELECT y FROM ages',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=patient_data', $comments);
        self::assertStringNotContainsString('tables=dob', $comments);
    }

    public function testAWhereSubqueryOfTheChartIsNotDropped(): void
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
            'SELECT id FROM users WHERE (id = 1 AND pid IN (SELECT pid FROM patient_data))',
            true,
        );
        $logger->flushPendingQuerySummary();
        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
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

    public function testAnAlterOfAFormTableStaysOnThePatient(): void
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
        $logger->auditSQLEvent('ALTER TABLE form_echo ADD COLUMN users_id INT', true);
        self::assertSame('patient-record-alter', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
    }

    /**
     * A comment before ALTER is still a schema change, not a chart read.
     */
    public function testACommentedAlterOfTheChartIsNotASelect(): void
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
        $logger->auditSQLEvent('/* maintenance */ ALTER TABLE patient_data ADD COLUMN middle varchar(255)', true);

        self::assertSame('patient-record-alter', $captured[0]->event);
    }

    /**
     * A committed write stays saved when the audit insert fails.
     */
    public function testCommittedEventLogsTheAuditFailureAndReturns(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())
            ->method('record')
            ->willThrowException(new InvalidArgumentException('insert failed'));
        $failure = $this->createMock(LoggerInterface::class);
        $failure->expects($this->once())->method('error')->with(
            'Committed audit write failed',
            self::callback(static function (array $context): bool {
                return ($context['event'] ?? null) === 'update'
                    && ($context['user'] ?? null) === 'drwho'
                    && ($context['group'] ?? null) === 'default'
                    && ($context['success'] ?? null) === 1
                    && ($context['comments'] ?? null) === 'saved row'
                    && ($context['exception'] ?? null) instanceof InvalidArgumentException;
            }),
        );
        $logger = new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: $this->config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
            failureLogger: $failure,
        );

        $logger->newCommittedEvent('update', 'drwho', 'default', 1, 'saved row');
    }

    /**
     * A WITH clause that updates is the update, not a select summary.
     */
    public function testACommonTableExpressionUpdateIsNotASelectSummary(): void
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
            'WITH chosen AS (SELECT 9 AS pid) UPDATE patient_data SET fname = \'a\' WHERE pid = (SELECT pid FROM chosen)',
            true,
        );

        self::assertSame('patient-record-update', $captured[0]->event);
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
            'WITH chart AS (SELECT pid FROM patient_data) SELECT pid FROM chart',
            true,
        );
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=patient_data', $comments);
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
     * Updating a user stays a security write even when the chart is joined.
     */
    public function testAnUpdateOfUsersJoinedToTheChartIsNotAPatientWrite(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        $this->session->method('get')
            ->willReturnCallback(fn (string $key): ?string => match ($key) {
                'authUser' => 'drwho',
                'authProvider' => 'default',
                'pid' => '4',
                default => null,
            });

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent(
            'UPDATE users u JOIN patient_data p ON p.providerID = u.id SET u.username = \'x\' WHERE p.pid = 9',
            true,
        );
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
        $comments = Base64::decode($captured[0]->comments, true);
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

    public function testDeepRepeatedCteDependenciesResolveOnce(): void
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

        $parts = ['c0 AS (SELECT pid FROM patient_data)'];
        for ($level = 1; $level <= 18; $level++) {
            $prev = 'c' . ($level - 1);
            $parts[] = sprintf('c%d AS (SELECT a.pid FROM %s a JOIN %s b ON b.pid = a.pid)', $level, $prev, $prev);
        }
        $statement = 'WITH ' . implode(', ', $parts) . ' SELECT pid FROM c18';

        $logger = $this->loggerWith($sink, AuditQueryDetail::Request, false);
        $logger->auditSQLEvent($statement, true);
        $logger->flushPendingQuerySummary();

        self::assertCount(1, $captured);
        self::assertSame('patient-record-select', $captured[0]->event);
        self::assertSame(4, $captured[0]->patientId);
        $comments = Base64::decode($captured[0]->comments, true);
        self::assertStringContainsString('tables=patient_data', $comments);
    }
}
