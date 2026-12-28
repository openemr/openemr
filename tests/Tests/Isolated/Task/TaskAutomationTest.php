<?php

/**
 * The tasks OpenEMR opens and closes on its own: one per source, for the sources turned on, and
 * for modules through TaskRequestedEvent and TaskResolvedEvent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Events\PatientFlags\PatientFlagChangedEvent;
use OpenEMR\Events\Task\TaskCreatedEvent;
use OpenEMR\Events\Task\TaskRequestedEvent;
use OpenEMR\Events\Task\TaskResolvedEvent;
use OpenEMR\Services\PatientFlags\FlagChangeSource;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientId;
use OpenEMR\Services\PatientFlags\UserId;
use OpenEMR\Task\NewTask;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskAutomation;
use OpenEMR\Task\TaskAutoReason;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskManager;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskRecurrence;
use OpenEMR\Task\TaskRequestSubscriber;
use OpenEMR\Task\TaskSourceKind;
use OpenEMR\Task\TaskSourceQueries;
use OpenEMR\Task\TaskSourceRecord;
use OpenEMR\Task\TaskSourceSetup;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskStore;
use OpenEMR\Task\TaskSummary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
final class TaskAutomationTest extends TestCase
{
    private const TASK = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';
    private const DOCTOR = '95e8d830-3068-48cf-930a-2fefb18c2bcf';
    private const REPORT = '2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10';

    private TaskStore&MockObject $tasks;

    private TaskList&MockObject $list;

    private TaskSourceQueries&MockObject $sources;

    private TaskAutomation $automation;

    /** One provider, user 4; two queues; one patient, 7. */
    protected function setUp(): void
    {
        $this->tasks = $this->createMock(TaskStore::class);
        // One transaction in the database; here, the work run as it is.
        $this->tasks->method('atomically')->willReturnCallback(static fn(callable $action): mixed => $action());
        $this->list = $this->createMock(TaskList::class);
        $this->list->method('queues')->willReturn(['providers' => 'Providers', 'records' => 'Medical Records']);
        // The database matches a queue as the list's join does: here, without case.
        $this->list->method('activeQueueId')->willReturnCallback(static fn(string $queue): ?string => array_find(['providers', 'records'], static fn(string $id): bool => mb_strtolower($id) === mb_strtolower($queue)));
        $this->list->method('patientName')->willReturnCallback(static fn(int $pid): ?string => $pid === 7 ? 'Lovelace, Ada' : null);
        $this->list->method('actor')->willReturnCallback(static fn(int $id): ?TaskActor => $id === 4 ? new TaskActor(4, self::DOCTOR) : null);
        $this->sources = $this->createMock(TaskSourceQueries::class);
        // Every queue is active except one called retired.
        $this->sources->method('activeQueue')->willReturnCallback(static fn(string $queue): ?string => $queue === 'retired' ? null : mb_strtolower($queue));
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $this->automation = new TaskAutomation(
            new TaskManager($this->tasks, $this->list, new EventDispatcher(), $clock, new NullLogger()),
            $this->sources,
            new NullLogger(),
        );
    }

    /** A task as the list reads it. */
    private static function open(TaskStatus $status = TaskStatus::Requested): TaskSummary
    {
        return new TaskSummary(
            self::TASK,
            'CBC',
            null,
            $status,
            TaskPriority::Routine,
            null,
            7,
            null,
            null,
            'Practitioner',
            4,
            null,
            null,
            null,
            'DiagnosticReport',
            self::REPORT,
            null,
            null,
            null,
            2,
            null,
            'result:12',
        );
    }

    /**
     * A result gets one task, for its ordering provider, keyed to it; one already with a task, or
     * whose patient is gone, is passed over; the cursor moves past all of them.
     */
    #[Test]
    public function newResultsGetOneTaskEachForTheirOrderingProvider(): void
    {
        $this->sources->method('sourceSetups')->willReturn([
            new TaskSourceSetup(TaskSourceKind::Result, true, 'providers'),
            new TaskSourceSetup(TaskSourceKind::PatientRequest, false, 'records'),
        ]);
        $this->sources->expects(self::once())->method('newSourceRecords')->with(TaskSourceKind::Result)->willReturn([
            new TaskSourceRecord(12, 'result:12', 7, 4, 'CBC', TaskPriority::Urgent, 'DiagnosticReport', self::REPORT),
            new TaskSourceRecord(13, 'result:13', 7, null, 'Lipid panel'),
            new TaskSourceRecord(14, 'result:14', 99, null, 'A1c'),
        ]);
        $this->sources->method('taskForSource')->willReturnCallback(static fn(string $key): ?string => $key === 'result:13' ? self::TASK : null);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);
        $this->sources->expects(self::once())->method('advanceSource')->with(TaskSourceKind::Result, 14);
        $this->tasks->expects(self::once())->method('insert')
            ->with(
                self::callback(static function (array $fields): bool {
                    self::assertSame('result:12', $fields['source']);
                    self::assertSame('CBC', $fields['description']);
                    self::assertSame('urgent', $fields['priority']);
                    self::assertSame(['Practitioner', self::DOCTOR], [$fields['owner_type'], $fields['owner_uuid']]);
                    self::assertNull($fields['queue'], "the provider's own, not the queue's");
                    self::assertSame(['DiagnosticReport', self::REPORT], [$fields['focus_type'], $fields['focus_uuid']]);
                    self::assertSame([null, null], [$fields['requester_type'], $fields['requester_uuid']]);
                    return true;
                }),
                7,
                null
            )
            ->willReturn(self::TASK);

        self::assertSame(['opened' => 1, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /** A provider who left after the result was read: the task waits in the source's queue instead of being dropped. */
    #[Test]
    public function aResultWhoseProviderLeftWaitsInTheQueue(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::Result, true, 'providers')]);
        $this->sources->method('newSourceRecords')->willReturn([new TaskSourceRecord(15, 'result:15', 7, 5, 'TSH')]);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);
        $this->sources->expects(self::once())->method('advanceSource')->with(TaskSourceKind::Result, 15);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static fn(array $fields): bool => $fields['owner_uuid'] === null && $fields['queue'] === 'providers'), 7, null)
            ->willReturn(self::TASK);

        self::assertSame(['opened' => 1, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /** A reviewed result's task is completed by OpenEMR, with why; one closed meanwhile isn't touched. */
    #[Test]
    public function aTaskClosesOnceItsSourceIsDealtWith(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::Result, false, null)]);
        $this->sources->expects(self::never())->method('newSourceRecords');
        $this->sources->method('resolvedSourceTasks')->willReturn([
            ['uuid' => self::TASK, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::ResultReviewed],
        ]);
        $this->list->method('task')->willReturnOnConsecutiveCalls(self::open(), self::open(TaskStatus::Completed));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'completed', 'status_reason' => null], null, 2, null, null, 'openemr:result-reviewed')
            ->willReturn(true);

        self::assertSame(['opened' => 0, 'closed' => 1, 'raised' => 0], $this->automation->run());
        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /**
     * A module's request opens one task for its key, found again on a second request; resolving
     * it closes it. Core's own keys, and keys that aren't a module's, are refused.
     */
    #[Test]
    public function aModuleOpensAndClosesItsOwnTaskThroughEvents(): void
    {
        $known = null;
        $lookup = function (string $key) use (&$known): ?string {
            return $key === 'weno:refill:8812' ? $known : null;
        };
        $this->sources->method('taskForSource')->willReturnCallback($lookup);
        $this->list->method('taskForSource')->willReturnCallback($lookup);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static fn(array $fields): bool => $fields['source'] === 'weno:refill:8812' && $fields['queue'] === 'records'), 7, null)
            ->willReturnCallback(function () use (&$known): string {
                $known = self::TASK;
                return self::TASK;
            });
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Refill request',
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            7,
            null,
            null,
            null,
            null,
            null,
            'records',
            null,
            null,
            null,
            null,
            null,
            null,
            1,
            null,
            'weno:refill:8812',
        ));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'completed', 'status_reason' => null], null, 1, null, null, 'openemr:source-resolved')
            ->willReturn(true);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TaskRequestSubscriber(fn(): TaskAutomation => $this->automation));
        $refill = new NewTask('Refill request: lisinopril 10 mg', 7, queue: 'records');

        $first = $dispatcher->dispatch(new TaskRequestedEvent('weno:refill:8812', $refill), TaskRequestedEvent::EVENT_NAME);
        $again = $dispatcher->dispatch(new TaskRequestedEvent('weno:refill:8812', $refill), TaskRequestedEvent::EVENT_NAME);
        self::assertSame([self::TASK, self::TASK], [$first->taskUuid, $again->taskUuid]);

        foreach (['result:12', 'app-request:3', 'no key', 'weno:'] as $bad) {
            $refused = $dispatcher->dispatch(new TaskRequestedEvent($bad, $refill), TaskRequestedEvent::EVENT_NAME);
            self::assertNull($refused->taskUuid, $bad);
            self::assertNotNull($refused->refusal, $bad);
        }

        $resolved = $dispatcher->dispatch(new TaskResolvedEvent('weno:refill:8812'), TaskResolvedEvent::EVENT_NAME);
        self::assertTrue($resolved->closed);
        self::assertFalse($dispatcher->dispatch(new TaskResolvedEvent('weno:refill:0000'), TaskResolvedEvent::EVENT_NAME)->closed);
    }

    /** Turned off in Features, a module's request opens nothing and says why. */
    #[Test]
    public function turnedOffAModulesRequestOpensNothing(): void
    {
        $this->tasks->expects(self::never())->method('insert');
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TaskRequestSubscriber(fn(): TaskAutomation => $this->automation, static fn(): bool => false));

        $refused = $dispatcher->dispatch(new TaskRequestedEvent('weno:refill:8812', new NewTask('Refill request', 7, queue: 'records')), TaskRequestedEvent::EVENT_NAME);
        self::assertNull($refused->taskUuid);
        self::assertSame('Tasks are turned off', $refused->refusal);
    }

    /** The same event dispatched again gets that dispatch's answer, with nothing left from the first. */
    #[Test]
    public function aRequestDispatchedAgainGetsOnlyItsOwnAnswer(): void
    {
        $on = false;
        $this->tasks->method('insert')->willReturn(self::TASK);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TaskRequestSubscriber(fn(): TaskAutomation => $this->automation, static function () use (&$on): bool {
            return $on;
        }));
        $event = new TaskRequestedEvent('weno:refill:8812', new NewTask('Refill request', 7, queue: 'records'));

        $dispatcher->dispatch($event, TaskRequestedEvent::EVENT_NAME);
        self::assertSame('Tasks are turned off', $event->refusal);
        $on = true;
        $again = $dispatcher->dispatch($event, TaskRequestedEvent::EVENT_NAME);
        self::assertSame([self::TASK, null], [$again->taskUuid, $again->refusal]);
    }

    /** A due date a datetime column can't hold (before 1000, after 9999) is refused, not stored as a zero date. */
    #[Test]
    public function aDueDateOutOfRangeIsRefused(): void
    {
        foreach ([new \DateTimeImmutable('0999-12-31'), (new \DateTimeImmutable('9999-12-31'))->modify('+1 day')] as $due) {
            try {
                new NewTask('Call back', 7, due: $due);
                self::fail('Accepted ' . $due->format('Y-m-d'));
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('9999-12-31', (new NewTask('Call back', 7, due: new \DateTimeImmutable('9999-12-31')))->due?->format('Y-m-d'));
    }

    /**
     * A listener that fails after the module's task was stored gives the module that task, not a
     * refusal, and nothing is stored twice.
     */
    #[Test]
    public function aFailureAfterTheTaskIsStoredStillGivesTheModuleItsTask(): void
    {
        $stored = null;
        $this->tasks->expects(self::once())->method('insert')->willReturnCallback(static function () use (&$stored): string {
            $stored = self::TASK;
            return self::TASK;
        });
        $this->sources->method('taskForSource')->with('weno:refill:8812')->willReturnCallback(static function () use (&$stored): ?string {
            return $stored;
        });
        $dispatcher = new EventDispatcher();
        // Told of the task once it is stored, a listener refuses it.
        $dispatcher->addListener(TaskCreatedEvent::EVENT_NAME, static function (): never {
            throw new \DomainException('A listener refused');
        });
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $automation = new TaskAutomation(new TaskManager($this->tasks, $this->list, $dispatcher, $clock, new NullLogger()), $this->sources, new NullLogger());

        self::assertSame(self::TASK, $automation->request('weno:refill:8812', new NewTask('Refill request', 7, queue: 'records')));
    }

    /** With tasks turned off, a module's repeating task still closes, but its next occurrence waits for the sweep. */
    #[Test]
    public function turnedOffAResolvedRepeatingTaskClosesWithoutTheNextOne(): void
    {
        $this->sources->method('taskForSource')->willReturn(self::TASK);
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Weekly refill review',
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            7,
            null,
            null,
            null,
            null,
            null,
            'records',
            null,
            null,
            null,
            null,
            null,
            null,
            1,
            TaskRecurrence::Weekly,
            'weno:refill:8812',
        ));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'completed', 'status_reason' => null], null, 1, null, null, 'openemr:source-resolved')
            ->willReturn(true);
        $this->tasks->expects(self::never())->method('insert');
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TaskRequestSubscriber(fn(): TaskAutomation => $this->automation, static fn(): bool => false));

        self::assertTrue($dispatcher->dispatch(new TaskResolvedEvent('weno:refill:8812'), TaskResolvedEvent::EVENT_NAME)->closed);
    }

    /** A task the run can't close or raise (held past the lock wait, say) is left for the next run; the rest goes on. */
    #[Test]
    public function aTaskThatCannotBeClosedOrRaisedDoesNotStopTheRun(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::Result, false, null)]);
        $this->sources->method('resolvedSourceTasks')->willReturn([
            ['uuid' => self::TASK, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::ResultReviewed],
        ]);
        $this->sources->method('abnormalRoutineResultTasks')->willReturn([self::TASK]);
        $this->list->method('task')->willReturn(self::open());
        $this->tasks->expects(self::exactly(2))->method('update')
            ->willThrowException(new SqlQueryException('UPDATE task', 'Lock wait timeout exceeded'));

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /** A resolved task is a closed one. */
    #[Test]
    public function aResolvedTaskIsClosed(): void
    {
        $this->expectException(\DomainException::class);
        new TaskResolvedEvent('weno:refill:8812', TaskStatus::InProgress);
    }

    /** A draft isn't an end either: it would leave the task neither open nor done. */
    #[Test]
    public function aDraftIsNotAResolution(): void
    {
        $this->expectException(\DomainException::class);
        new TaskResolvedEvent('weno:refill:8812', TaskStatus::Draft);
    }

    /** A result's routine task becomes urgent, as OpenEMR, once an abnormal value arrives for it; one already urgent is left. */
    #[Test]
    public function aRoutineResultTaskIsRaisedWhenAnAbnormalValueArrives(): void
    {
        $this->sources->method('sourceSetups')->willReturn([]);
        $this->sources->method('abnormalRoutineResultTasks')->willReturn([self::TASK]);
        $urgent = new TaskSummary(
            self::TASK,
            'CBC',
            null,
            TaskStatus::Requested,
            TaskPriority::Urgent,
            null,
            7,
            null,
            null,
            'Practitioner',
            4,
            null,
            null,
            null,
            'DiagnosticReport',
            self::REPORT,
            null,
            null,
            null,
            3,
            null,
            'result:12',
        );
        $this->list->method('task')->willReturnOnConsecutiveCalls(self::open(), $urgent);
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['priority' => 'urgent'], null, 2, null, null, 'openemr:abnormal-result')
            ->willReturn(true);

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 1], $this->automation->run());
        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /**
     * A sweep that finds nothing new still moves the cursor on, so the rows it reads again next time
     * are only those since this sweep.
     */
    #[Test]
    public function aSweepWithNothingNewStillMovesTheCursor(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::Result, true, 'providers')]);
        $this->sources->method('activeQueue')->willReturn('providers');
        $this->sources->method('newSourceRecords')->willReturn([]);
        $this->sources->expects(self::once())->method('advanceSource')->with(TaskSourceKind::Result, 0);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /**
     * Turned on with days ahead, patient flags also open a task, in the queue, to renew each answer
     * about to lapse; one the database refuses is passed over. Without days ahead, none are looked for.
     */
    #[Test]
    public function patientFlagAnswersAboutToLapseGetATaskToRenewThem(): void
    {
        $this->sources->method('sourceSetups')->willReturn([
            new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'Records', 14),
            new TaskSourceSetup(TaskSourceKind::PortalMessage, true, 'records', 14),
        ]);
        $this->sources->method('newSourceRecords')->willReturn([]);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);
        $this->sources->expects(self::once())->method('flagRenewals')->with(14)->willReturn([
            new TaskSourceRecord(3, 'core/flag-renew:3:20261215120000', 7, null, 'Renew a patient flag'),
            new TaskSourceRecord(4, 'core/flag-renew:4:20261216120000', 7, null, 'Renew a patient flag'),
        ]);
        $inserted = [];
        $this->tasks->method('insert')->willReturnCallback(static function (array $fields) use (&$inserted): string {
            if ($fields['source'] === 'core/flag-renew:4:20261216120000') {
                throw new SqlQueryException('', 'Deadlock found');
            }
            $inserted[] = [$fields['source'], $fields['queue'], $fields['owner_uuid']];
            return self::TASK;
        });

        self::assertSame(['opened' => 1, 'closed' => 0, 'raised' => 0], $this->automation->run());
        self::assertSame([['core/flag-renew:3:20261215120000', 'records', null]], $inserted);
    }

    /** With no days ahead, patient flags look for no answers about to lapse. */
    #[Test]
    public function withoutDaysAheadNoRenewalsAreLookedFor(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'records', 0)]);
        $this->sources->method('newSourceRecords')->willReturn([]);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);
        $this->sources->expects(self::never())->method('flagRenewals');

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /**
     * Told a patient's flag changed, the task its answer calls for opens at once, in the source's
     * queue, and flag tasks the change ended close; turned off, nothing opens, but ended ones still
     * close; a database failure is logged, not passed on to the flag's save.
     */
    #[Test]
    public function aFlagChangeOpensAndClosesItsTasksAtOnce(): void
    {
        $enabled = true;
        $this->sources->method('sourceSetups')->willReturnCallback(static function () use (&$enabled): array {
            return [new TaskSourceSetup(TaskSourceKind::PatientFlag, $enabled, 'records', 14)];
        });
        $this->sources->method('flagAnswerRecord')->with(7, 2)->willReturn(new TaskSourceRecord(31, 'core/flag:31', 7, null, 'Follow up on a patient flag'));
        $this->sources->expects(self::never())->method('resolvedSourceTasks');
        $this->sources->method('resolvedFlagTasksFor')->with(7)->willReturn([
            ['uuid' => self::TASK, 'status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged],
        ]);
        $this->sources->method('currentEnding')->with(TaskSourceKind::PatientFlag, self::TASK)
            ->willReturn(['status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged]);
        $this->list->method('task')->willReturn(self::open());
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static fn(array $fields): bool => $fields['source'] === 'core/flag:31' && $fields['queue'] === 'records' && $fields['owner_uuid'] === null), 7, null)
            ->willReturn(self::TASK);
        $this->tasks->expects(self::exactly(2))->method('update')
            ->with(self::TASK, ['status' => 'cancelled', 'status_reason' => null], null, 2, null, null, 'openemr:flag-changed')
            ->willReturn(true);

        $this->automation->flagChanged(7, 2);
        $enabled = false;
        $this->automation->flagChanged(7, 2);
    }

    /**
     * A flag task found ended, but whose flag was answered back again before it was closed, stays
     * open: it is read again just before the close, by the listener and by the sweep.
     */
    #[Test]
    public function aFlagTaskWhoseAnswerCameBackStaysOpen(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'records', 0)]);
        $this->sources->method('activeQueue')->willReturn('records');
        $this->sources->method('flagAnswerRecord')->willReturn(null);
        $this->sources->method('newSourceRecords')->willReturn([]);
        $this->sources->method('flagRenewals')->willReturn([]);
        $this->sources->method('abnormalRoutineResultTasks')->willReturn([]);
        $resolved = [['uuid' => self::TASK, 'status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged]];
        $this->sources->method('resolvedFlagTasksFor')->willReturn($resolved);
        $this->sources->method('resolvedSourceTasks')->willReturn($resolved);
        $this->sources->expects(self::exactly(2))->method('currentEnding')->with(TaskSourceKind::PatientFlag, self::TASK)->willReturn(null);
        $this->tasks->expects(self::never())->method('update');

        $this->automation->flagChanged(7, 2);
        $this->automation->run();
    }

    /**
     * The sweep closes a flag task as it ends now, not as first read: a renewal whose flag was
     * cleared since is changed, not renewed. A recheck the database refuses leaves that task open
     * and the sweep goes on to the next.
     */
    #[Test]
    public function aFlagTaskClosesAsItEndsNowAndARefusedRecheckLetsTheSweepGoOn(): void
    {
        $other = '0d2b3c4e-5f60-4718-9a2b-3c4d5e6f7081';
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, false, 'records', 0)]);
        $this->sources->method('activeQueue')->willReturn('records');
        $this->sources->method('abnormalRoutineResultTasks')->willReturn([]);
        $this->sources->method('resolvedSourceTasks')->willReturn([
            ['uuid' => $other, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::FlagRenewed],
            ['uuid' => self::TASK, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::FlagRenewed],
        ]);
        $this->sources->method('currentEnding')->willReturnCallback(static function (TaskSourceKind $kind, string $uuid) use ($other): array {
            if ($uuid === $other) {
                throw new SqlQueryException('SELECT', 'Lock wait timeout exceeded');
            }
            return ['status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged];
        });
        $this->list->method('task')->willReturn(self::open());
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'cancelled', 'status_reason' => null], null, 2, null, null, 'openemr:flag-changed')
            ->willReturn(true);

        self::assertSame(1, $this->automation->run()['closed']);
    }

    /** A portal message found handled but deleted before its task is closed ends as deleted. */
    #[Test]
    public function aPortalMessageDeletedAfterItWasReadClosesAsDeleted(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PortalMessage, false, 'records')]);
        $this->sources->method('abnormalRoutineResultTasks')->willReturn([]);
        $this->sources->method('resolvedSourceTasks')->willReturn([
            ['uuid' => self::TASK, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::MessageHandled],
        ]);
        $this->sources->method('currentEnding')->with(TaskSourceKind::PortalMessage, self::TASK)
            ->willReturn(['status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::MessageDeleted]);
        $this->list->method('task')->willReturn(self::open());
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'cancelled', 'status_reason' => null], null, 2, null, null, 'openemr:message-deleted')
            ->willReturn(true);

        self::assertSame(1, $this->automation->run()['closed']);
    }

    /** The subscriber passes a saved flag change on while tasks are on, and ignores it while they're off. */
    #[Test]
    public function theSubscriberActsOnAFlagChangeOnlyWhileTasksAreOn(): void
    {
        $on = false;
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'records')]);
        $this->sources->expects(self::once())->method('flagAnswerRecord')->with(7, 2)->willReturn(null);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TaskRequestSubscriber(fn(): TaskAutomation => $this->automation, static function () use (&$on): bool {
            return $on;
        }));
        $event = new PatientFlagChangedEvent(
            new PatientId(7),
            new FlagDefinitionId(2),
            null,
            new FlagOptionId(5),
            null,
            new UserId(1),
            FlagChangeSource::Staff,
            null,
            new \DateTimeImmutable('2026-12-06 09:00:00'),
            null,
        );

        $dispatcher->dispatch($event, PatientFlagChangedEvent::EVENT_NAME);
        $on = true;
        $dispatcher->dispatch($event, PatientFlagChangedEvent::EVENT_NAME);
    }

    /** A flag change the database can't act on now is logged and left for the sweep. */
    #[Test]
    public function aFlagChangeTheDatabaseRefusesIsLeftForTheSweep(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'records')]);
        $this->sources->method('flagAnswerRecord')->willThrowException(new SqlQueryException('', 'Lock wait timeout'));
        $this->sources->method('resolvedSourceTasks')->willReturn([]);
        $this->tasks->expects(self::never())->method('insert');

        $this->automation->flagChanged(7, 2);
    }

    /** A stale task the database won't close on a flag change still lets this patient's task open. */
    #[Test]
    public function aRefusedCloseOnAFlagChangeStillOpensThePatientsTask(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'records')]);
        $this->sources->method('activeQueue')->willReturn('records');
        $this->sources->method('resolvedFlagTasksFor')->with(7)->willReturn([
            ['uuid' => self::TASK, 'status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged],
        ]);
        $this->sources->method('currentEnding')->willThrowException(new SqlQueryException('SELECT', 'Lock wait timeout exceeded'));
        $this->sources->expects(self::once())->method('flagAnswerRecord')->with(7, 2)->willReturn(null);

        $this->automation->flagChanged(7, 2);
    }

    /**
     * A flag answered back while its old task was being closed: the answer's task, which the old
     * one kept from opening, opens in the same pass, since closing comes before looking for answers.
     */
    #[Test]
    public function aFlagChangeClosesStaleTasksBeforeLookingForTheAnswer(): void
    {
        $order = [];
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'records')]);
        $this->sources->method('activeQueue')->willReturn('records');
        $closes = static function () use (&$order): array {
            $order[] = 'close';
            return [];
        };
        $this->sources->method('resolvedFlagTasksFor')->willReturnCallback($closes);
        $this->sources->method('resolvedSourceTasks')->willReturnCallback($closes);
        $this->sources->method('flagAnswerRecord')->willReturnCallback(static function () use (&$order): null {
            $order[] = 'open';
            return null;
        });

        $this->automation->flagChanged(7, 2);
        self::assertSame(['close', 'open'], $order);

        $order = [];
        $this->sources->method('newSourceRecords')->willReturnCallback(static function () use (&$order): array {
            $order[] = 'open';
            return [];
        });
        $this->sources->method('abnormalRoutineResultTasks')->willReturn([]);
        $this->automation->run();
        self::assertSame(['close', 'open'], $order);
    }

    /** A source whose queue was retired opens nothing and leaves its cursor, so what arrived waits for a new queue. */
    #[Test]
    public function aSourceWhoseQueueWasRetiredWaits(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientRequest, true, 'retired')]);
        $this->sources->expects(self::never())->method('newSourceRecords');
        $this->sources->expects(self::never())->method('advanceSource');
        $this->sources->method('resolvedSourceTasks')->willReturn([]);

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /**
     * A queue retired while a run opens tasks stops the run at the first record it can't open,
     * keeping the cursor before that record, so it and what follows wait for a new queue.
     */
    #[Test]
    public function aQueueRetiredMidRunKeepsTheRestForLater(): void
    {
        $list = $this->createMock(TaskList::class);
        // Retired by the time the task is made: the manager finds no such queue.
        $list->method('activeQueueId')->willReturn(null);
        $list->method('patientName')->willReturn('Lovelace, Ada');
        $sources = $this->createMock(TaskSourceQueries::class);
        $calls = 0;
        // Active when the run starts, retired from then on.
        $sources->method('activeQueue')->willReturnCallback(static function () use (&$calls): ?string {
            return $calls++ === 0 ? 'records' : null;
        });
        $sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientRequest, true, 'records')]);
        $sources->method('newSourceRecords')->willReturn([
            new TaskSourceRecord(20, 'patient-request:20', 7, null, 'Review a document'),
            new TaskSourceRecord(21, 'patient-request:21', 7, null, 'Review a questionnaire'),
        ]);
        $sources->method('taskForSource')->willReturn(null);
        $sources->method('resolvedSourceTasks')->willReturn([]);
        $sources->expects(self::never())->method('advanceSource');
        $this->tasks->expects(self::never())->method('insert');
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $automation = new TaskAutomation(new TaskManager($this->tasks, $list, new EventDispatcher(), $clock, new NullLogger()), $sources, new NullLogger());

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $automation->run());
    }

    /**
     * A queue retired part way through a run moves the cursor past only what was dealt with, and
     * tells the store the run stopped, so the rows still to be read again aren't dropped.
     */
    #[Test]
    public function aQueueRetiredPartWayKeepsTheRowsToReadAgain(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->method('activeQueueId')->willReturn(null);
        $sources = $this->createMock(TaskSourceQueries::class);
        $calls = 0;
        $sources->method('activeQueue')->willReturnCallback(static function () use (&$calls): ?string {
            return $calls++ === 0 ? 'records' : null;
        });
        $sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientRequest, true, 'records')]);
        $sources->method('newSourceRecords')->willReturn([
            new TaskSourceRecord(20, 'patient-request:20', 7, null, 'Review a document'),
            new TaskSourceRecord(21, 'patient-request:21', 7, null, 'Review a questionnaire'),
        ]);
        // The first already has its task; the second can't be opened in the retired queue.
        $sources->method('taskForSource')->willReturnCallback(static fn(string $key): ?string => $key === 'patient-request:20' ? 'a1b2c3d4-0000-4000-8000-000000000020' : null);
        $sources->method('resolvedSourceTasks')->willReturn([]);
        $sources->expects(self::once())->method('advanceSource')->with(TaskSourceKind::PatientRequest, 20, false);
        $this->tasks->expects(self::never())->method('insert');
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $automation = new TaskAutomation(new TaskManager($this->tasks, $list, new EventDispatcher(), $clock, new NullLogger()), $sources, new NullLogger());

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $automation->run());
    }

    /**
     * A record the database refuses doesn't stop the run: the other records and the other source
     * get their tasks, closures and raises still run, and the refused source's cursor keeps the
     * rows to read again, so the next sweep tries that record once more.
     */
    #[Test]
    public function aRecordTheDatabaseRefusesDoesNotStopTheRun(): void
    {
        $this->sources->method('sourceSetups')->willReturn([
            new TaskSourceSetup(TaskSourceKind::Result, true, 'providers'),
            new TaskSourceSetup(TaskSourceKind::PatientRequest, true, 'records'),
        ]);
        $this->sources->method('newSourceRecords')->willReturnCallback(static fn(TaskSourceKind $kind): array => match ($kind) {
            TaskSourceKind::Result => [
                new TaskSourceRecord(30, 'result:30', 7, null, 'Review a result'),
                new TaskSourceRecord(31, 'result:31', 7, null, 'Review another result'),
            ],
            TaskSourceKind::PatientRequest => [new TaskSourceRecord(40, 'patient-request:40', 7, null, 'Review a document')],
            TaskSourceKind::PortalMessage, TaskSourceKind::PatientFlag => [],
        });
        $this->sources->method('taskForSource')->willReturn(null);
        $this->sources->expects(self::exactly(2))->method('resolvedSourceTasks')->willReturn([]);
        $this->sources->expects(self::once())->method('abnormalRoutineResultTasks')->willReturn([]);
        $inserted = [];
        $this->tasks->method('insert')->willReturnCallback(static function (array $fields) use (&$inserted): string {
            if ($fields['description'] === 'Review a result') {
                throw new SqlQueryException('INSERT INTO task', 'Lock wait timeout exceeded');
            }
            $inserted[] = $fields['description'];
            return 'a1b2c3d4-0000-4000-8000-0000000000' . count($inserted);
        });
        $advanced = [];
        $this->sources->method('advanceSource')->willReturnCallback(static function (TaskSourceKind $kind, int $lastId, bool $finished = true) use (&$advanced): void {
            $advanced[] = [$kind, $lastId, $finished];
        });

        self::assertSame(['opened' => 2, 'closed' => 0, 'raised' => 0], $this->automation->run());
        self::assertSame(['Review another result', 'Review a document'], $inserted);
        self::assertEquals([
            [TaskSourceKind::Result, 31, false],
            [TaskSourceKind::PatientRequest, 40, true],
        ], $advanced, 'the refused source keeps the rows to read again; the other moves on');
    }

    /** A queue Lists renamed only in case (Providers to providers) keeps its source opening tasks. */
    #[Test]
    public function aSourceWhoseQueueWasRenamedInCaseKeepsOpening(): void
    {
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::PatientRequest, true, 'Records')]);
        $this->sources->expects(self::once())->method('newSourceRecords')->willReturn([]);
        $this->sources->method('resolvedSourceTasks')->willReturn([]);

        self::assertSame(['opened' => 0, 'closed' => 0, 'raised' => 0], $this->automation->run());
    }

    /** A key with a trailing newline isn't the same key: it is refused. */
    #[Test]
    public function aModuleKeyWithATrailingNewlineIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        $this->automation->request("weno:refill:8812
", new NewTask('Refill request', 7, queue: 'records'));
    }
}
