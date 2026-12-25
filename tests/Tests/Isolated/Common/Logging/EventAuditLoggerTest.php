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
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\AuditQueryDetail;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\EventCategory;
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
     * @param list<EventCategory> $eventTypes
     */
    private function loggerWith(
        SinkInterface&MockObject $sink,
        AuditQueryDetail $detail,
        bool $forceBreakglass,
        array $eventTypes = [EventCategory::PatientRecord],
    ): EventAuditLogger {
        return new EventAuditLogger(
            sink: $sink,
            session: $this->session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: $forceBreakglass,
                queryEvents: true,
                httpRequestEvents: false,
                enabledEventTypes: $eventTypes,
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
        $comments = base64_decode($captured[0]->comments, true);
        self::assertIsString($comments);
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
            'SELECT id FROM users JOIN gacl_aro ON gacl_aro.value = users.username',
            true,
        );
        $logger->flushPendingQuerySummary();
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
