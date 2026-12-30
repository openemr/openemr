<?php

/**
 * Creating and working tasks from the task list: what is written, what is refused, and what
 * listeners are told.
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
use OpenEMR\Events\Task\TaskChangedEvent;
use OpenEMR\Events\Task\TaskCreatedEvent;
use OpenEMR\Services\FHIR\FhirTaskWriteRules;
use OpenEMR\Task\NewTask;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskAccessLevel;
use OpenEMR\Task\TaskAction;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskClosing;
use OpenEMR\Task\TaskCreated;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskManager;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskRecurrence;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskStore;
use OpenEMR\Task\TaskSummary;
use OpenEMR\Task\TaskWriteOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
final class TaskManagerTest extends TestCase
{
    private const TASK = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';
    private const ME = '95e8d830-3068-48cf-930a-2fefb18c2bcf';
    private const NURSE = '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5c';
    /** A referral's ServiceRequest (a transactions row). */
    private const REFERRAL = '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5d';
    /** A lab order's ServiceRequest (a procedure_order row). */
    private const LAB_ORDER = '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5e';

    private TaskStore&MockObject $tasks;

    private TaskList&MockObject $list;

    /** @var list<object> */
    private array $events = [];

    private TaskManager $manager;

    private TaskActor $me;

    /** Two users, two queues, one patient, and a dispatcher that records every event. */
    protected function setUp(): void
    {
        $this->tasks = $this->createMock(TaskStore::class);
        // One transaction in the database; here, the work run as it is.
        $this->tasks->method('atomically')->willReturnCallback(static fn(callable $action): mixed => $action());
        $this->list = $this->createMock(TaskList::class);
        $this->list->method('queues')->willReturn(['nursing' => 'Nursing', 'front_desk' => 'Front Desk']);
        // The database matches a queue as the list's join does: here, without case.
        $this->list->method('activeQueueId')->willReturnCallback(static fn(string $queue): ?string => array_find(['nursing', 'front_desk'], static fn(string $id): bool => mb_strtolower($id) === mb_strtolower($queue)));
        $this->list->method('patientName')->willReturnCallback(static fn(int $pid): ?string => $pid === 7 ? 'Lovelace, Ada' : null);
        $this->list->method('actor')->willReturnCallback(static fn(int $id): ?TaskActor => match ($id) {
            1 => new TaskActor(1, self::ME),
            2 => new TaskActor(2, self::NURSE),
            default => null,
        });
        $dispatcher = new EventDispatcher();
        foreach ([TaskCreatedEvent::EVENT_NAME, TaskChangedEvent::EVENT_NAME] as $name) {
            $dispatcher->addListener($name, function (object $event): void {
                $this->events[] = $event;
            });
        }
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $this->manager = new TaskManager($this->tasks, $this->list, $dispatcher, $clock, new NullLogger());
        $this->me = new TaskActor(1, self::ME);
    }

    /** A task as the list reads it, with what a test changes. */
    private function stored(
        TaskStatus $status = TaskStatus::Requested,
        ?string $ownerType = null,
        ?int $ownerUserId = null,
        ?int $patientId = 7,
        ?TaskRecurrence $recurrence = null,
        string $queue = 'nursing',
        ?\DateTimeImmutable $snoozedUntil = null,
        ?int $requesterUserId = null,
        ?int $updatedBy = null,
        bool $queueActive = true,
        int $version = 3,
    ): TaskSummary {
        $due = $recurrence === null ? null : new \DateTimeImmutable('2026-12-01 23:59:59');
        return new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            $status,
            TaskPriority::Routine,
            $due,
            $patientId,
            'Lovelace, Ada',
            'T001',
            $ownerType,
            $ownerUserId,
            null,
            $queue,
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            $version,
            $recurrence,
            snoozedUntil: $snoozedUntil,
            requesterUserId: $requesterUserId,
            updatedBy: $updatedBy,
            queueActive: $queueActive,
        );
    }

    /**
     * An accepted fulfill task owned by a practitioner, whose focus is the given ServiceRequest.
     *
     * @param bool $isReferral whether that ServiceRequest is a referral rather than a lab order
     */
    private function fulfilling(string $focus, bool $isReferral): TaskSummary
    {
        return new TaskSummary(
            self::TASK,
            'Cardiology referral',
            'fulfill',
            TaskStatus::Accepted,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            1,
            null,
            null,
            null,
            'ServiceRequest',
            $focus,
            'Admin',
            null,
            null,
            3,
            focusIsReferral: $isReferral,
        );
    }

    private static function everything(): TaskAccess
    {
        return TaskAccess::everything();
    }

    #[Test]
    public function aNewTaskIsRequestedByItsCreatorAndToldToListeners(): void
    {
        $this->tasks->expects(self::once())->method('insert')
            ->with(
                self::callback(static function (array $fields): bool {
                    self::assertSame('requested', $fields['status']);
                    self::assertSame('order', $fields['intent']);
                    self::assertSame('urgent', $fields['priority']);
                    self::assertSame(['Practitioner', self::NURSE], [$fields['owner_type'], $fields['owner_uuid']]);
                    self::assertSame(['Practitioner', self::ME], [$fields['requester_type'], $fields['requester_uuid']]);
                    self::assertSame('nursing', $fields['queue']);
                    self::assertSame('2026-12-07 23:59:59', $fields['due_date']);
                    self::assertSame('2026-12-06 09:30:00', $fields['authored_on']);
                    return true;
                }),
                7,
                1
            )
            ->willReturn(self::TASK);

        $created = $this->manager->create(
            new NewTask('Call the patient', 7, TaskPriority::Urgent, new \DateTimeImmutable('2026-12-07 23:59:59'), 2, 'nursing'),
            $this->me
        );

        self::assertEquals(new TaskCreated(self::TASK, TaskWriteOutcome::Done), $created);
        self::assertEquals([new TaskCreatedEvent(self::TASK, 7, 2, 'nursing', 1)], $this->events);
    }

    /** A missing patient, owner or queue is refused before anything is written. */
    #[Test]
    public function aNewTaskMustNameAPatientOwnerAndQueueThatExist(): void
    {
        $this->tasks->expects(self::never())->method('insert');
        foreach (
            [
            new NewTask('x', 999),
            new NewTask('x', 7, ownerUserId: 99),
            new NewTask('x', 7, queue: 'billing'),
            ] as $task
        ) {
            try {
                $this->manager->create($task, $this->me);
                self::fail('refused');
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function takingATaskNoOneHasMakesItYours(): void
    {
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, [
                'status' => 'accepted',
                'status_reason' => null,
                'owner_type' => 'Practitioner',
                'owner_uuid' => self::ME,
            ], 1, 3, null, null, null)
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Accept, $this->me, self::everything(), 3, null));
        self::assertEquals([new TaskChangedEvent(self::TASK, 7, 'requested', 'accepted', 1)], $this->events);
    }

    /** Resuming a held task no one has makes it yours, or it would sit in progress with no one to take it. */
    #[Test]
    public function resumingATaskNoOneHasMakesItYours(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::OnHold));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, [
                'status' => 'in-progress',
                'status_reason' => null,
                'owner_type' => 'Practitioner',
                'owner_uuid' => self::ME,
            ], 1, 3, null, null, null)
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Resume, $this->me, self::everything(), 3, null));
    }

    /** Put back while snoozed, a task wakes, so the queue's members see it in their inbox to take. */
    #[Test]
    public function aSnoozedTaskPutBackWakes(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Accepted, 'Practitioner', 1, snoozedUntil: new \DateTimeImmutable('2026-12-20 00:00:00')));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, self::callback(static fn(array $fields): bool => array_key_exists('snoozed_until', $fields)
                && $fields['snoozed_until'] === null && $fields['owner_uuid'] === null && $fields['queue'] === 'nursing'))
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->putBack(self::TASK, $this->me, self::everything(), 3));
    }

    /** A task can't be put back into a queue that was retired after it was taken; nothing is written. */
    #[Test]
    public function aTaskIsNotPutBackIntoARetiredQueue(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Accepted, 'Practitioner', 1, queueActive: false));
        $this->tasks->expects(self::never())->method('update');

        self::assertFalse($this->stored(TaskStatus::Accepted, 'Practitioner', 1, queueActive: false)->canPutBack());
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->putBack(self::TASK, $this->me, self::everything(), 3));
    }

    /** A requested task its owner snoozed wakes when put back, though its status stays requested. */
    #[Test]
    public function aSnoozedRequestedTaskPutBackWakes(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Requested, 'Practitioner', 1, snoozedUntil: new \DateTimeImmutable('2026-12-20 00:00:00')));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, self::callback(static fn(array $fields): bool => array_key_exists('snoozed_until', $fields)
                && $fields['snoozed_until'] === null && !array_key_exists('status', $fields) && $fields['owner_uuid'] === null))
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->putBack(self::TASK, $this->me, self::everything(), 3));
    }

    /** A repeating task made part of another later (through the API) gets no standalone copy. */
    #[Test]
    public function aRepeatingTaskMadePartOfAnotherHasNoNextCopy(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Fax the records',
            'Fax them',
            TaskStatus::Completed,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            1,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            3,
            TaskRecurrence::Weekly,
            isSubtask: true,
        ));
        $this->tasks->expects(self::never())->method('insert');
        // The series ends for good: the repeat comes off, so the sweep doesn't retry it every run.
        $this->tasks->expects(self::once())->method('update')->with(self::TASK, ['recurrence' => null], null, 3)->willReturn(true);

        $this->expectException(\DomainException::class);
        $this->manager->repeatClosed(self::TASK);
    }

    /**
     * A listener that fails after a change is saved doesn't make the saved change look failed, nor
     * hide that it failed: the change, the note and the new task come back saved with a listener's
     * failure, and each failure is logged.
     */
    #[Test]
    public function aListenerThatFailsIsReportedWithoutUndoingTheSave(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            /** Keeps the level of each entry. */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = is_string($level) ? $level : '';
            }
        };
        $manager = $this->failingManager(new \RuntimeException('The listener is down'), $logger);
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('addNote')->willReturn('requested');
        $this->tasks->expects(self::once())->method('insert')->willReturn(self::TASK);

        self::assertSame(TaskWriteOutcome::DoneListenerFailed, $manager->act(self::TASK, TaskAction::Accept, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::DoneListenerFailed, $manager->note(self::TASK, 'Called', $this->me, self::everything()));
        self::assertEquals(new TaskCreated(self::TASK, TaskWriteOutcome::DoneListenerFailed), $manager->create(new NewTask('Call', 7), $this->me));
        self::assertSame(['error', 'error', 'error'], $logger->levels);
    }

    /** A defect in a listener, a LogicException or an \Error, still propagates, after the save. */
    #[Test]
    #[DataProvider('listenerDefects')]
    public function aListenersDefectStillPropagates(\Throwable $defect): void
    {
        $manager = $this->failingManager($defect, new NullLogger());
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('update')->willReturn(true);

        $this->expectException($defect::class);
        $manager->act(self::TASK, TaskAction::Accept, $this->me, self::everything(), 3, null);
    }

    /**
     * @return array<string, array{\Throwable}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function listenerDefects(): array
    {
        return [
            'a LogicException' => [new \DomainException('The listener has a bug')],
            'an Error' => [new \TypeError('The listener was given the wrong thing')],
        ];
    }

    /**
     * A closed repeating task whose copy's listener fails comes back saved with that failure, so
     * the list warns, though the close's own listener was told.
     */
    #[Test]
    public function aListenerThatFailsForTheNextCopyIsReportedOnTheClose(): void
    {
        $manager = $this->failingManager(new \RuntimeException('The listener is down'), new NullLogger(), [TaskCreatedEvent::EVENT_NAME]);
        // Read to close it, then again as the close committed it, to copy.
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Accepted, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly),
            $this->stored(TaskStatus::Completed, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly, version: 4),
        );
        $this->tasks->expects(self::exactly(2))->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertSame(TaskWriteOutcome::DoneListenerFailed, $manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
    }

    /**
     * When taking the repeat off misses because the closed task changed meanwhile, the copy is
     * rolled back with it, so no listener is told of a copy that isn't there; the close is saved,
     * and the sweep makes the copy from the task as it is then.
     */
    #[Test]
    public function aCopyRolledBackWithItsRepeatTellsNoListener(): void
    {
        $manager = $this->failingManager(new \RuntimeException('The listener is down'), new NullLogger(), [TaskCreatedEvent::EVENT_NAME]);
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Accepted, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly),
            $this->stored(TaskStatus::Completed, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly, version: 4),
        );
        $this->tasks->expects(self::exactly(2))->method('update')->willReturnOnConsecutiveCalls(true, false);
        $this->tasks->expects(self::once())->method('insert')->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertSame(TaskWriteOutcome::Done, $manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
    }

    /**
     * A manager whose listeners for the named events throw $failure.
     *
     * @param list<string> $events
     */
    private function failingManager(
        \Throwable $failure,
        \Psr\Log\LoggerInterface $logger,
        array $events = [TaskChangedEvent::EVENT_NAME, TaskCreatedEvent::EVENT_NAME],
    ): TaskManager {
        $dispatcher = new EventDispatcher();
        $throw = static function () use ($failure): never {
            throw $failure;
        };
        foreach ($events as $name) {
            $dispatcher->addListener($name, $throw);
        }
        return new TaskManager($this->tasks, $this->list, $dispatcher, new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        }, $logger);
    }

    /** A due date a datetime column can't hold is refused by schedule() itself, whoever calls it. */
    #[Test]
    public function aScheduleDueOutsideTheStorableYearsIsRefused(): void
    {
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::never())->method('update');

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->schedule(self::TASK, TaskPriority::Routine, new \DateTimeImmutable('0999-12-31'), null, $this->me, self::everything(), 3));
    }

    /** A task that is part of another doesn't repeat on its own; it can still be rescheduled. */
    #[Test]
    public function aSubtaskDoesNotRepeat(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Fax the records',
            'Fax them',
            TaskStatus::Accepted,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            1,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            3,
            isSubtask: true,
        ));
        $this->tasks->expects(self::once())->method('update')->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->schedule(self::TASK, TaskPriority::Routine, null, TaskRecurrence::Weekly, $this->me, self::everything(), 3));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->schedule(self::TASK, TaskPriority::Urgent, null, null, $this->me, self::everything(), 3));
    }

    #[Test]
    public function startingSomeoneElsesTaskLeavesItTheirs(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Accepted, 'Practitioner', 2));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'in-progress', 'status_reason' => null], 1, 3, null, null, null)
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Start, $this->me, self::everything(), 3, ''));
    }

    #[Test]
    public function aHoldKeepsItsReasonAndNeedsOne(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::InProgress, 'Practitioner', 1));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'on-hold', 'status_reason' => 'Waiting on the payer'], 1, 3, null, null, 'Waiting on the payer')
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Hold, $this->me, self::everything(), 3, '  '));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Hold, $this->me, self::everything(), 3, ' Waiting on the payer '));
    }

    #[Test]
    public function aChangeToATaskThatMovedOnIsAConflict(): void
    {
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('update')->willReturn(false);

        self::assertSame(TaskWriteOutcome::Conflict, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 2, null), 'the page saw an older version');
        self::assertSame(TaskWriteOutcome::Conflict, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null), 'it moved on while saving');
        self::assertSame([], $this->events);
    }

    #[Test]
    public function aReferralOrPatientsTaskIsNotMovedFromTheList(): void
    {
        $this->tasks->expects(self::never())->method('update');
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Requested, 'Organization'),
            $this->stored(TaskStatus::Requested, 'Patient'),
            $this->stored(TaskStatus::Completed),
        );

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->assign(self::TASK, 2, null, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Cancel, $this->me, self::everything(), 3, 'done already'));
    }

    #[Test]
    public function aTaskTheUserMayNotSeeIsNotFound(): void
    {
        $this->tasks->expects(self::never())->method('update');
        $this->tasks->expects(self::never())->method('addNote');
        $this->list->method('task')->willReturnOnConsecutiveCalls($this->stored(), $this->stored(patientId: null), null);
        $officeOnly = new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change);
        $patientOnly = new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::None);

        self::assertSame(TaskWriteOutcome::NotFound, $this->manager->note(self::TASK, 'Hello', $this->me, $officeOnly));
        self::assertSame(TaskWriteOutcome::NotFound, $this->manager->note(self::TASK, 'Hello', $this->me, $patientOnly));
        self::assertSame(TaskWriteOutcome::NotFound, $this->manager->note(self::TASK, 'Hello', $this->me, self::everything()));
    }

    #[Test]
    public function backInTheQueueATakenTaskWaitsToBeTakenAgain(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Accepted, 'Practitioner', 1));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['owner_type' => null, 'owner_uuid' => null, 'queue' => 'front_desk', 'status' => 'requested', 'status_reason' => null], 1, 3, null, null, 'Out this afternoon')
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->assign(self::TASK, null, 'front_desk', $this->me, self::everything(), 3, 'Out this afternoon'));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->assign(self::TASK, null, null, $this->me, self::everything(), 3, null), 'someone or a queue');
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->assign(self::TASK, 99, null, $this->me, self::everything(), 3, null), 'no such user');
    }

    /** Started or on hold, a task put back in a queue is requested again, so a queue member can take it. */
    #[Test]
    public function aStartedOrHeldTaskPutBackInTheQueueCanBeTakenAgain(): void
    {
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::InProgress, 'Practitioner', 1),
            $this->stored(TaskStatus::OnHold, 'Practitioner', 1),
        );
        $written = [];
        $this->tasks->method('update')->willReturnCallback(static function (string $uuid, array $fields) use (&$written): bool {
            $written[] = [$fields['status'] ?? null, array_key_exists('status_reason', $fields) ? $fields['status_reason'] : 'kept'];
            return true;
        });

        $this->manager->assign(self::TASK, null, 'nursing', $this->me, self::everything(), 3, null);
        $this->manager->assign(self::TASK, null, 'nursing', $this->me, self::everything(), 3, null);
        self::assertSame([['requested', null], ['requested', null]], $written);
    }

    /** A referral's own task keeps its recipient; a lab order's task of the same shape can be handed on. */
    #[Test]
    public function aReferralsTaskIsNotReassignedFromTheList(): void
    {
        $referral = $this->fulfilling(self::REFERRAL, true);
        $labOrder = $this->fulfilling(self::LAB_ORDER, false);
        self::assertFalse($referral->mayReassign());
        self::assertTrue($labOrder->mayReassign());
        $this->list->method('task')->willReturnOnConsecutiveCalls($referral, $labOrder);
        $this->list->method('isReferral')->willReturnCallback(static fn(string $uuid): bool => $uuid === self::REFERRAL);
        $this->tasks->expects(self::once())->method('update')->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->assign(self::TASK, 2, null, $this->me, self::everything(), 3, null), 'a referral');
        self::assertSame(TaskWriteOutcome::Done, $this->manager->assign(self::TASK, 2, null, $this->me, self::everything(), 3, null), 'a lab order');
    }

    /**
     * A task shaped like a referral's own with no owner yet isn't taken or handed on: an owner would
     * make it the referral's, which no one could then work from the list.
     */
    #[Test]
    public function anUnownedReferralsTaskIsNotTaken(): void
    {
        $task = new TaskSummary(
            self::TASK,
            'Cardiology referral',
            'fulfill',
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            'ServiceRequest',
            '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5d',
            'Admin',
            null,
            null,
            3,
            focusIsReferral: true,
        );
        self::assertSame([], array_filter($task->actions(), static fn(TaskAction $action): bool => $action->claims()), 'the list offers no take or start');
        self::assertFalse($task->mayReassign());
        $this->list->method('task')->willReturn($task);
        $this->list->method('isReferral')->willReturn(true);
        $this->tasks->expects(self::never())->method('update');

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Accept, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->assign(self::TASK, 2, null, $this->me, self::everything(), 3, null));
    }

    /** An unowned referral-shaped task on hold isn't resumed: resuming would give it an owner. Others are. */
    #[Test]
    public function anUnownedReferralsTaskOnHoldIsNotResumed(): void
    {
        $task = new TaskSummary(
            self::TASK,
            'Cardiology referral',
            'fulfill',
            TaskStatus::OnHold,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            'ServiceRequest',
            '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5d',
            'Admin',
            null,
            null,
            3,
            focusIsReferral: true,
        );
        self::assertNotContains(TaskAction::Resume, $task->actions(), 'the list offers no resume');
        $this->list->method('task')->willReturnOnConsecutiveCalls($task, $this->stored(TaskStatus::OnHold));
        $this->list->method('isReferral')->willReturn(true);
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, self::callback(static fn(array $fields): bool => ($fields['owner_type'] ?? null) === 'Practitioner'))
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Resume, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Resume, $this->me, self::everything(), 3, null), 'an ordinary unowned task is resumed, and taken');
    }

    /** A handoff's reason longer than a note may be is refused, not cut short in the history. */
    #[Test]
    public function anOverlongHandoffReasonIsRefused(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Accepted, 'Practitioner', 1));
        $this->tasks->expects(self::never())->method('update');

        self::assertSame(
            TaskWriteOutcome::NotAllowed,
            $this->manager->assign(self::TASK, 2, null, $this->me, self::everything(), 3, str_repeat('a', FhirTaskWriteRules::MAX_TEXT + 1))
        );
    }

    /** A referral's own task isn't completed from the list, since its reply completes it; a lab order's task is. */
    #[Test]
    public function aReferralsTaskIsNotCompletedFromTheList(): void
    {
        $referral = $this->fulfilling(self::REFERRAL, true);
        self::assertTrue($referral->followsReferral());
        self::assertSame([], $referral->actions(), 'the list offers no status change');
        self::assertFalse($referral->mayReassign());
        $labOrder = $this->fulfilling(self::LAB_ORDER, false);
        self::assertFalse($labOrder->followsReferral());
        self::assertContains(TaskAction::Complete, $labOrder->actions(), 'the list offers Complete for a lab order');
        $this->list->method('task')->willReturnOnConsecutiveCalls($referral, $labOrder);
        $this->list->method('isReferral')->willReturnCallback(static fn(string $uuid): bool => $uuid === self::REFERRAL);
        $this->tasks->expects(self::once())->method('update')->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null), 'a referral');
        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null), 'a lab order');
    }

    /** A task an API client made part of a referral's task isn't one the reply completes, so it is worked from the list. */
    #[Test]
    public function aSubtaskOfAReferralIsWorkedFromTheList(): void
    {
        $task = new TaskSummary(
            self::TASK,
            'Fax the records',
            'fulfill',
            TaskStatus::Accepted,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            1,
            null,
            null,
            null,
            'ServiceRequest',
            '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5d',
            'Admin',
            null,
            null,
            3,
            focusIsReferral: true,
            isSubtask: true,
        );
        self::assertFalse($task->followsReferral());
        self::assertNotSame([], $task->actions());
        self::assertFalse($task->mayReassign(), 'its recipient comes from the referral');
        $this->list->method('task')->willReturn($task);
        $this->list->expects(self::never())->method('isReferral');
        $this->tasks->expects(self::once())->method('update')->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
    }

    /** A view grant lists tasks; addonly adds notes; only write changes a task. */
    #[Test]
    public function changingATaskNeedsWriteAccess(): void
    {
        $this->tasks->expects(self::never())->method('update');
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('addNote')->willReturn('requested');
        $view = new TaskAccess(TaskAccessLevel::View, TaskAccessLevel::View);
        $add = new TaskAccess(TaskAccessLevel::Add, TaskAccessLevel::Add);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Accept, $this->me, $view, 3, null));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->assign(self::TASK, 2, null, $this->me, $view, 3, null));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->schedule(self::TASK, TaskPriority::Stat, null, null, $this->me, $view, 3));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->note(self::TASK, 'Hello', $this->me, $view));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->act(self::TASK, TaskAction::Accept, $this->me, $add, 3, null));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->note(self::TASK, 'Hello', $this->me, $add));
    }

    /** The form picks a day: the same day keeps the time the task has, as an API client may have set one. */
    #[Test]
    public function reschedulingToTheSameDayKeepsItsTime(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            new \DateTimeImmutable('2026-12-08 09:00:00'),
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            3,
        ));
        $written = [];
        $this->tasks->expects(self::exactly(2))->method('update')
            ->willReturnCallback(static function (string $uuid, array $fields) use (&$written): bool {
                $written[] = $fields;
                return true;
            });

        self::assertSame(TaskWriteOutcome::Done, $this->manager->schedule(self::TASK, TaskPriority::Urgent, new \DateTimeImmutable('2026-12-08 23:59:59'), null, $this->me, self::everything(), 3));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->schedule(self::TASK, TaskPriority::Urgent, new \DateTimeImmutable('2026-12-09 23:59:59'), null, $this->me, self::everything(), 3));
        self::assertSame([
            ['priority' => 'urgent', 'due_date' => '2026-12-08 09:00:00', 'recurrence' => null, 'recurrence_day' => null],
            ['priority' => 'urgent', 'due_date' => '2026-12-09 23:59:59', 'recurrence' => null, 'recurrence_day' => null],
        ], $written, 'the same day keeps its time; another day is due by its end');
    }

    #[Test]
    public function reschedulingSetsThePriorityDueDateAndRepeat(): void
    {
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['priority' => 'stat', 'due_date' => null, 'recurrence' => 'weekly', 'recurrence_day' => null], 1, 3, null, null, null)
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->schedule(self::TASK, TaskPriority::Stat, null, TaskRecurrence::Weekly, $this->me, self::everything(), 3));
    }

    /**
     * A monthly series keeps the day it was set on: scheduling takes the due date's day, a copy
     * carries it on, and a copy due on February's last day is followed by one on that day again.
     */
    #[Test]
    public function aMonthlySeriesGoesBackToItsOwnDay(): void
    {
        $onFebruaryEnd = fn(TaskStatus $status, int $version): TaskSummary => new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            $status,
            TaskPriority::Routine,
            new \DateTimeImmutable('2027-02-28 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            $version,
            TaskRecurrence::Monthly,
            recurrenceDay: 30,
        );
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(),
            $onFebruaryEnd(TaskStatus::InProgress, 3),
            $onFebruaryEnd(TaskStatus::InProgress, 3),
            $onFebruaryEnd(TaskStatus::Completed, 4),
        );
        $written = [];
        $this->tasks->method('update')->willReturnCallback(static function (string $uuid, array $fields) use (&$written): bool {
            $written[] = $fields;
            return true;
        });
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static function (array $fields): bool {
                self::assertSame('2027-03-30 23:59:59', $fields['due_date'], 'back on the 30th after February');
                self::assertSame('30', $fields['recurrence_day']);
                return true;
            }))
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        $this->manager->schedule(self::TASK, TaskPriority::Routine, new \DateTimeImmutable('2027-01-30 23:59:59'), TaskRecurrence::Monthly, $this->me, self::everything(), 3);
        // Saved again on February's last day, the day it already has: the series keeps the 30th.
        $this->manager->schedule(self::TASK, TaskPriority::Urgent, new \DateTimeImmutable('2027-02-28 23:59:59'), TaskRecurrence::Monthly, $this->me, self::everything(), 3);
        $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null);

        self::assertSame(['30', '30'], [$written[0]['recurrence_day'], $written[1]['recurrence_day']]);
    }

    /**
     * Saving a series from before the day was kept, due on February's last day, without changing
     * its date (only its priority) keeps it a month-end series: the day stored is the 31st, not the 28th.
     */
    #[Test]
    public function savingAnOlderMonthEndSeriesUnchangedKeepsItOnTheLastDay(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::InProgress,
            TaskPriority::Routine,
            new \DateTimeImmutable('2027-02-28 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            3,
            TaskRecurrence::Monthly,
        ));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, self::callback(static function (array $fields): bool {
                self::assertSame(['urgent', '2027-02-28 23:59:59', '31'], [$fields['priority'], $fields['due_date'], $fields['recurrence_day']]);
                return true;
            }))
            ->willReturn(true);

        $this->manager->schedule(self::TASK, TaskPriority::Urgent, new \DateTimeImmutable('2027-02-28 00:00:00'), TaskRecurrence::Monthly, $this->me, self::everything(), 3);
    }

    /**
     * A task that doesn't repeat yet, due on February's last day, set to repeat monthly without a
     * new date starts its series on the 28th, as a new task would: it isn't taken for an older
     * month-end series.
     */
    #[Test]
    public function aTaskStartingToRepeatOnAShortMonthsLastDayKeepsThatDay(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::InProgress,
            TaskPriority::Routine,
            new \DateTimeImmutable('2027-02-28 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            3,
            null,
        ));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, self::callback(static function (array $fields): bool {
                self::assertSame(['monthly', '28'], [$fields['recurrence'], $fields['recurrence_day']]);
                return true;
            }))
            ->willReturn(true);

        $this->manager->schedule(self::TASK, TaskPriority::Routine, new \DateTimeImmutable('2027-02-28 00:00:00'), TaskRecurrence::Monthly, $this->me, self::everything(), 3);
    }

    /**
     * A copy takes the day its series is on, worked out from the closed task: a task from before
     * the day was kept, due on January 31, is followed by February 28 stored as the 31st (so March
     * is the 31st again, as it was before); one moved by the API off its stored day takes its new day.
     */
    #[Test]
    #[DataProvider('copiesOfOlderOrMovedSeries')]
    public function aCopyKeepsTheDayItsSeriesIsOn(string $due, ?int $stored, string $copyDue, string $copyDay): void
    {
        $closed = fn(TaskStatus $status, int $version): TaskSummary => new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            $status,
            TaskPriority::Routine,
            new \DateTimeImmutable($due . ' 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            $version,
            TaskRecurrence::Monthly,
            recurrenceDay: $stored,
        );
        $this->list->method('task')->willReturnOnConsecutiveCalls($closed(TaskStatus::InProgress, 3), $closed(TaskStatus::Completed, 4));
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static function (array $fields) use ($copyDue, $copyDay): bool {
                self::assertSame([$copyDue . ' 23:59:59', $copyDay], [$fields['due_date'], $fields['recurrence_day']]);
                return true;
            }))
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null);
    }

    /**
     * @return array<string, array{string, ?int, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function copiesOfOlderOrMovedSeries(): array
    {
        return [
            'from before the day was kept, on the 31st' => ['2027-01-31', null, '2027-02-28', '31'],
            "from before the day was kept, on February's last day" => ['2027-02-28', null, '2027-03-31', '31'],
            'moved by the API from the 30th to the 29th' => ['2027-01-29', 30, '2027-02-28', '29'],
            'on its own day' => ['2027-01-30', 30, '2027-02-28', '30'],
        ];
    }

    /**
     * A monthly task with no due date repeats from now: closed on January 30, its copy is due on
     * February 28 but its series is on the 30th, so the copy after it is due on March 30.
     */
    #[Test]
    public function aMonthlyTaskWithNoDueDateKeepsTheDayItWasClosedOn(): void
    {
        $closed = fn(TaskStatus $status, int $version): TaskSummary => new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            $status,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            $version,
            TaskRecurrence::Monthly,
        );
        $this->list->method('task')->willReturnOnConsecutiveCalls($closed(TaskStatus::InProgress, 3), $closed(TaskStatus::Completed, 4));
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static function (array $fields): bool {
                self::assertSame(['2027-02-28 10:00:00', '30'], [$fields['due_date'], $fields['recurrence_day']]);
                return true;
            }))
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');
        $manager = new TaskManager($this->tasks, $this->list, new EventDispatcher(), new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2027-01-30 10:00:00');
            }
        }, new NullLogger());

        $manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null);
        self::assertSame(
            '2027-03-30',
            TaskRecurrence::Monthly->nextDue(new \DateTimeImmutable('2027-02-28 10:00:00'), new \DateTimeImmutable('2027-03-01 09:00:00'), 30)->format('Y-m-d'),
        );
    }

    /**
     * A repeat the sweep makes later starts from the close, not from when it runs: a no-due monthly
     * task closed just before midnight on January 30 keeps the 30th, and the copy goes back to the
     * nurse who closed it (no requester of its own), though the sweep acts as no one and a
     * colleague edited the closed task since (its last change).
     */
    #[Test]
    public function aRepeatTheSweepMakesStartsFromTheClose(): void
    {
        $closed = new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::Completed,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            5,
            TaskRecurrence::Monthly,
            updatedBy: 1,
        );
        $this->list->method('task')->willReturn($closed);
        $this->list->method('closing')->with(self::TASK)->willReturn(new TaskClosing(new \DateTimeImmutable('2027-01-30 23:59:50'), 2));
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static function (array $fields): bool {
                self::assertSame('30', $fields['recurrence_day']);
                self::assertSame(self::NURSE, $fields['requester_uuid']);
                return true;
            }), 7, null)
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');
        $manager = new TaskManager($this->tasks, $this->list, new EventDispatcher(), new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2027-01-31 00:00:05');
            }
        }, new NullLogger());

        self::assertTrue($manager->repeatClosed(self::TASK));
    }

    /**
     * A no-due monthly series closed on April 30 is on the 30th, not month-end: its copy is due May
     * 30, a month from the close, though the sweep makes it days later.
     */
    #[Test]
    public function aNoDueSeriesClosedOnAMonthsLastDayKeepsThatDaysNumber(): void
    {
        $closed = new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::Completed,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            'Practitioner',
            2,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            5,
            TaskRecurrence::Monthly,
        );
        $this->list->method('task')->willReturn($closed);
        $this->list->method('closing')->willReturn(new TaskClosing(new \DateTimeImmutable('2027-04-30 15:00:00'), 2));
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static function (array $fields): bool {
                self::assertSame(['2027-05-30 15:00:00', '30'], [$fields['due_date'], $fields['recurrence_day']]);
                return true;
            }))
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');
        $manager = new TaskManager($this->tasks, $this->list, new EventDispatcher(), new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2027-05-03 08:00:00');
            }
        }, new NullLogger());

        self::assertTrue($manager->repeatClosed(self::TASK));
    }

    /**
     * Closing a repeating task makes the next copy, keyed to it, then takes the repeat off it at
     * the version the close left.
     */
    #[Test]
    public function closingARepeatingTaskMakesTheNextOne(): void
    {
        // Read to close it, then again as the close committed it, to copy.
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::InProgress, 'Practitioner', 2, recurrence: TaskRecurrence::Weekly),
            $this->stored(TaskStatus::Completed, 'Practitioner', 2, recurrence: TaskRecurrence::Weekly, version: 4),
        );
        $written = [];
        // One trace for both, so the order shows: the close, then the next copy, then the repeat off.
        $trace = [];
        $this->tasks->expects(self::exactly(2))->method('update')
            ->willReturnCallback(static function (string $uuid, array $fields, ?int $userId, ?int $version) use (&$written, &$trace): bool {
                $written[] = [$fields, $userId, $version];
                $trace[] = array_key_exists('recurrence', $fields) ? 'repeat off' : 'close';
                return true;
            });
        $this->tasks->expects(self::once())->method('insert')
            ->with(
                self::callback(static function (array $fields) use (&$trace): bool {
                    $trace[] = 'next copy';
                    self::assertSame('Call the patient', $fields['description']);
                    self::assertSame(['Practitioner', self::NURSE], [$fields['owner_type'], $fields['owner_uuid']]);
                    self::assertSame('nursing', $fields['queue']);
                    self::assertSame('weekly', $fields['recurrence']);
                    self::assertSame('repeat:' . self::TASK, $fields['source']);
                    // Due 2026-12-01, closed on the 6th: the next one is due on the 8th, not one already overdue.
                    self::assertSame('2026-12-08 23:59:59', $fields['due_date']);
                    return true;
                }),
                7,
                1
            )
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
        self::assertSame(['close', 'next copy', 'repeat off'], $trace);
        self::assertSame([
            [['status' => 'completed', 'status_reason' => null], 1, 3],
            // Taken off as whoever closed it, so the close stays theirs.
            [['recurrence' => null], 1, 4],
        ], $written);
    }

    /** When the next copy can't be made, the close is still saved and the task keeps its repeat for the sweep. */
    #[Test]
    public function aCloseIsSavedWhenTheNextCopyCannotBeMade(): void
    {
        // Read to close it, then as the close committed it, so the repeat reaches the patient check.
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Accepted, 'Practitioner', 1, patientId: 99, recurrence: TaskRecurrence::Weekly),
            $this->stored(TaskStatus::Completed, 'Practitioner', 1, patientId: 99, recurrence: TaskRecurrence::Weekly, version: 4),
        );
        $this->list->expects(self::atLeastOnce())->method('patientName')->with(99)->willReturn(null);
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['status' => 'completed', 'status_reason' => null], 1, 3, null, null, null)
            ->willReturn(true);
        $this->tasks->expects(self::never())->method('insert');

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
    }

    /**
     * A repeat's copy keeps whoever asked for the series as its requester, whether the person who
     * asked closes it or the sweep makes the copy later, so it stays in their "I asked for".
     */
    #[Test]
    public function aRepeatsCopyKeepsTheSeriesRequester(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Completed, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly, requesterUserId: 2));
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::exactly(2))->method('insert')
            ->with(self::callback(static function (array $fields): bool {
                self::assertSame(['Practitioner', self::NURSE], [$fields['requester_type'], $fields['requester_uuid']]);
                return true;
            }))
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertTrue($this->manager->repeatClosed(self::TASK), 'made by the sweep');
        self::assertTrue($this->manager->repeatClosed(self::TASK), 'and again');
    }

    /** Closed on the spot by someone other than who asked (user 1 closing user 2's series): the copy is still the asker's. */
    #[Test]
    public function aRepeatClosedByAnotherUserKeepsTheSeriesRequester(): void
    {
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::InProgress, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly, requesterUserId: 2),
            $this->stored(TaskStatus::Completed, 'Practitioner', 1, recurrence: TaskRecurrence::Weekly, requesterUserId: 2, version: 4),
        );
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(self::callback(static function (array $fields): bool {
                self::assertSame(['Practitioner', self::NURSE], [$fields['requester_type'], $fields['requester_uuid']]);
                return true;
            }))
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
    }

    /** A repeating task closed through the API is repeated by the sweep, with no one as its requester. */
    #[Test]
    public function aRepeatingTaskClosedElsewhereIsRepeated(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Cancelled, recurrence: TaskRecurrence::Daily));
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['recurrence' => null], null, 3)
            ->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(
                self::callback(static function (array $fields): bool {
                    self::assertSame([null, null], [$fields['requester_type'], $fields['requester_uuid']]);
                    // Daily from 2026-12-01, closed on the morning of the 6th: due by the end of the 6th.
                    self::assertSame('2026-12-06 23:59:59', $fields['due_date']);
                    return true;
                }),
                7,
                null
            )
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertTrue($this->manager->repeatClosed(self::TASK));
    }

    /**
     * The sweep takes a repeat off as whoever closed the task, as a close made straight away does,
     * so the requester's own close doesn't turn new to them.
     */
    #[Test]
    public function theSweepTakesARepeatOffAsWhoeverClosedIt(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily, updatedBy: 6));
        $this->tasks->method('insert')->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['recurrence' => null], 6, 3)
            ->willReturn(true);

        self::assertTrue($this->manager->repeatClosed(self::TASK));
    }

    /** A task stored in NURSING, the queue Lists now has as nursing, puts its next copy in nursing; a retired queue, in none. */
    #[Test]
    public function theNextCopyGoesToItsQueueAsListsHasItNow(): void
    {
        // Each run reads it, and reads it again to copy it.
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily, queue: 'NURSING'),
            $this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily, queue: 'NURSING'),
            $this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily, queue: 'retired'),
            $this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily, queue: 'retired'),
        );
        $this->tasks->method('update')->willReturn(true);
        $queues = [];
        $this->tasks->expects(self::exactly(2))->method('insert')
            ->willReturnCallback(static function (array $fields) use (&$queues): string {
                $queues[] = $fields['queue'];
                return '2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10';
            });

        self::assertTrue($this->manager->repeatClosed(self::TASK));
        self::assertTrue($this->manager->repeatClosed(self::TASK));
        self::assertSame(['nursing', null], $queues);
    }

    /** A repeating task handed to the patient through the API ends its series rather than becoming staff work. */
    #[Test]
    public function aRepeatOwnedOutsideThePracticeEndsItsSeries(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Completed, 'Patient', null, recurrence: TaskRecurrence::Weekly));
        $this->tasks->expects(self::never())->method('insert');
        $this->tasks->expects(self::once())->method('update')->with(self::TASK, ['recurrence' => null], null, 3)->willReturn(true);

        $this->expectException(\DomainException::class);
        $this->manager->repeatClosed(self::TASK);
    }

    /** One late occurrence's escalation isn't copied: the next one has the priority, queue and owner from before it. */
    #[Test]
    public function theNextCopyLeavesThisOnesEscalationBehind(): void
    {
        $escalated = new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::Completed,
            TaskPriority::Stat,
            new \DateTimeImmutable('2026-12-01 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'front_desk',
            'Front Desk',
            null,
            null,
            'Admin',
            null,
            null,
            3,
            TaskRecurrence::Weekly,
        );
        $this->list->method('task')->willReturn($escalated);
        $this->list->method('beforeEscalation')->with(self::TASK)->willReturn(['priority' => 'routine', 'queue' => 'Nursing', 'ownerUserId' => 2]);
        $this->tasks->method('update')->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')
            ->with(
                self::callback(static function (array $fields): bool {
                    self::assertSame('routine', $fields['priority']);
                    self::assertSame('nursing', $fields['queue']);
                    self::assertSame(['Practitioner', self::NURSE], [$fields['owner_type'], $fields['owner_uuid']]);
                    return true;
                }),
                7,
                null
            )
            ->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');

        self::assertTrue($this->manager->repeatClosed(self::TASK));
    }

    /** A copy made before, by a run that failed to take the repeat off, is found rather than made again. */
    #[Test]
    public function aCopyMadeBeforeIsNotMadeAgain(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily));
        $this->list->method('taskForSource')->with('repeat:' . self::TASK)->willReturn('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');
        // Looked up first, so no insert is tried and no uuid is registered for it.
        $this->tasks->expects(self::never())->method('insert');
        $this->tasks->expects(self::once())->method('update')->with(self::TASK, ['recurrence' => null], null, 3)->willReturn(true);

        self::assertTrue($this->manager->repeatClosed(self::TASK));
    }

    /**
     * Another request made the copy at the same time: this one's insert is refused (task.source is
     * unique) and rolled back with its clear, and the other request, which made the copy, takes the
     * repeat off.
     */
    #[Test]
    public function aCopyMadeAtTheSameTimeIsLeftToTheRequestThatMadeIt(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily));
        $this->list->method('taskForSource')->willReturnOnConsecutiveCalls(null, '2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10');
        $this->tasks->expects(self::once())->method('insert')->willThrowException(new SqlQueryException('INSERT INTO task', 'Duplicate entry'));
        $this->tasks->expects(self::never())->method('update');

        self::assertFalse($this->manager->repeatClosed(self::TASK));
        self::assertSame([], $this->events, 'no copy was made here');
    }

    /**
     * The copy is made from the task as the close committed it, so a correction saved in between
     * is in it; one saved after that read makes the version-checked clear miss, and the copy goes
     * back out with it (rolled back, and no one told of it) for the sweep to make again.
     */
    #[Test]
    public function theCopyIsMadeFromTheCommittedTaskOrNotAtAll(): void
    {
        $corrected = new TaskSummary(
            self::TASK,
            'Call the patient about the MRI',
            null,
            TaskStatus::Completed,
            TaskPriority::Routine,
            new \DateTimeImmutable('2026-12-01 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            4,
            TaskRecurrence::Daily,
        );
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::InProgress, recurrence: TaskRecurrence::Daily),
            $corrected,
            $this->stored(TaskStatus::InProgress, recurrence: TaskRecurrence::Daily),
            $corrected,
        );
        $descriptions = [];
        $this->tasks->expects(self::exactly(2))->method('insert')
            ->willReturnCallback(static function (array $fields) use (&$descriptions): string {
                $descriptions[] = $fields['description'];
                return '2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10';
            });
        // The first close and its clear go through; the second close does, and its clear misses.
        $this->tasks->method('update')->willReturnOnConsecutiveCalls(true, true, true, false);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));

        self::assertSame(['Call the patient about the MRI', 'Call the patient about the MRI'], $descriptions, 'copied as committed');
        $made = array_values(array_filter($this->events, static fn(object $event): bool => $event instanceof TaskCreatedEvent));
        self::assertCount(1, $made, 'the copy rolled back with the missed clear is not told');
    }

    /** A task read at another version than the close left isn't copied here: the sweep copies it as it is. */
    #[Test]
    public function aTaskChangedSinceItsCloseIsLeftForTheSweep(): void
    {
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::InProgress, recurrence: TaskRecurrence::Daily),
            $this->stored(TaskStatus::Completed, recurrence: TaskRecurrence::Daily, version: 5),
        );
        $this->tasks->expects(self::once())->method('update')->willReturn(true);
        $this->tasks->expects(self::never())->method('insert');

        self::assertSame(TaskWriteOutcome::Done, $this->manager->act(self::TASK, TaskAction::Complete, $this->me, self::everything(), 3, null));
    }

    /** Only done or cancelled repeats: a draft, a refusal or a failure doesn't. */
    #[Test]
    public function onlyADoneOrCancelledTaskRepeats(): void
    {
        $this->tasks->expects(self::never())->method('insert');
        $this->tasks->expects(self::never())->method('update');
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Draft, recurrence: TaskRecurrence::Daily),
            $this->stored(TaskStatus::Rejected, recurrence: TaskRecurrence::Daily),
            $this->stored(TaskStatus::Failed, recurrence: TaskRecurrence::Daily),
        );

        self::assertFalse($this->manager->repeatClosed(self::TASK));
        self::assertFalse($this->manager->repeatClosed(self::TASK));
        self::assertFalse($this->manager->repeatClosed(self::TASK));
    }

    #[Test]
    public function aNoteIsKeptAndToldToListeners(): void
    {
        $this->list->method('task')->willReturn($this->stored(TaskStatus::OnHold));
        $this->tasks->expects(self::once())->method('addNote')->with(self::TASK, 'Left a voicemail', 1)->willReturn('in-progress');

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->note(self::TASK, '   ', $this->me, self::everything()));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->note(self::TASK, ' Left a voicemail ', $this->me, self::everything()));
        self::assertCount(1, $this->events);
        self::assertInstanceOf(TaskChangedEvent::class, $this->events[0]);
        self::assertFalse($this->events[0]->statusChanged());
        // Started by someone else after the read: the event gives the status the note was saved on.
        self::assertSame(['in-progress', 'in-progress'], [$this->events[0]->oldStatus, $this->events[0]->newStatus]);
    }

    /** A task an API client made without a description has nothing to copy, so it can't be set to repeat. */
    #[Test]
    public function aTaskWithoutADescriptionCantRepeat(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            null,
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            null,
            null,
            null,
            3,
        ));
        $this->tasks->expects(self::once())->method('update')->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->schedule(self::TASK, TaskPriority::Stat, null, TaskRecurrence::Monthly, $this->me, self::everything(), 3));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->schedule(self::TASK, TaskPriority::Stat, null, null, $this->me, self::everything(), 3), 'its priority still changes');
    }

    /** A repeating task whose description an API client cleared has nothing to copy: the sweep takes the repeat off and says why. */
    #[Test]
    public function aRepeatWithNothingToCopyIsTakenOffAndSaysWhy(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            null,
            null,
            TaskStatus::Completed,
            TaskPriority::Routine,
            null,
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            null,
            null,
            null,
            3,
            TaskRecurrence::Weekly,
        ));
        $this->tasks->expects(self::never())->method('insert');
        $this->tasks->expects(self::once())->method('update')->with(self::TASK, ['recurrence' => null], null, 3)->willReturn(true);

        $this->expectException(\DomainException::class);
        $this->manager->repeatClosed(self::TASK);
    }

    /** An owner who leaves between the copy's checks keeps the repeat: the next run routes around them. */
    #[Test]
    public function aRoutingRaceKeepsTheRepeatForTheNextRun(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->method('task')->willReturn($this->stored(TaskStatus::Completed, 'Practitioner', 2, recurrence: TaskRecurrence::Weekly));
        $list->method('queues')->willReturn(['nursing' => 'Nursing']);
        // The database matches a queue as the list's join does: here, without case.
        $list->method('activeQueueId')->willReturnCallback(static fn(string $queue): ?string => array_find(['nursing'], static fn(string $id): bool => mb_strtolower($id) === mb_strtolower($queue)));
        $list->method('patientName')->willReturn('Lovelace, Ada');
        $list->method('actor')->willReturnOnConsecutiveCalls(new TaskActor(2, self::NURSE), null);
        $this->tasks->expects(self::never())->method('insert');
        $this->tasks->expects(self::never())->method('update');
        $manager = new TaskManager($this->tasks, $list, new EventDispatcher(), new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        }, new NullLogger());

        $this->expectException(\DomainException::class);
        $manager->repeatClosed(self::TASK);
    }

    /** Put back: a task someone took goes back to its queue as a new request; one no one has taken can't. */
    #[Test]
    public function aTakenTaskIsPutBackInItsQueue(): void
    {
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::InProgress, 'Practitioner', 1),
            $this->stored(TaskStatus::InProgress, 'Practitioner', 1),
            $this->stored(),
        );
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['owner_type' => null, 'owner_uuid' => null, 'queue' => 'nursing', 'status' => 'requested', 'status_reason' => null], 1, 3, null, null, null)
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::Done, $this->manager->putBack(self::TASK, $this->me, self::everything(), 3));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->putBack(self::TASK, $this->me, self::everything(), 3));
    }

    /** Return to sender: back to who asked, as a new request, awake, with why; a reason is needed. */
    #[Test]
    public function aTaskGoesBackToWhoAskedForItWithWhy(): void
    {
        $this->list->method('task')->willReturn(
            $this->stored(TaskStatus::OnHold, 'Practitioner', 1, snoozedUntil: new \DateTimeImmutable('2026-12-09'), requesterUserId: 2)
        );
        $this->tasks->expects(self::once())->method('update')
            ->with(
                self::TASK,
                ['owner_type' => 'Practitioner', 'owner_uuid' => self::NURSE, 'status' => 'requested', 'status_reason' => null, 'snoozed_until' => null],
                1,
                3,
                null,
                null,
                'Wrong patient'
            )
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->returnToRequester(self::TASK, $this->me, self::everything(), 3, '  '));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->returnToRequester(self::TASK, $this->me, self::everything(), 3, ' Wrong patient '));
    }

    /** A task OpenEMR opened has no one to go back to, and neither does one its requester already has. */
    #[Test]
    public function aTaskWithNoOneElseWhoAskedCannotGoBack(): void
    {
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(TaskStatus::Requested, 'Practitioner', 1),
            $this->stored(TaskStatus::Requested, 'Practitioner', 2, requesterUserId: 2),
        );
        $this->tasks->expects(self::never())->method('update');

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->returnToRequester(self::TASK, $this->me, self::everything(), 3, 'Not mine'));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->returnToRequester(self::TASK, $this->me, self::everything(), 3, 'Not mine'));
    }

    /** Snooze: until a time to come, not one past; waking clears it, and a task not snoozed has nothing to wake. */
    #[Test]
    public function aTaskIsSnoozedUntilATimeToComeAndWoken(): void
    {
        $this->list->method('task')->willReturnOnConsecutiveCalls(
            $this->stored(),
            $this->stored(),
            $this->stored(),
            $this->stored(snoozedUntil: new \DateTimeImmutable('2026-12-09')),
        );
        $written = [];
        $this->tasks->method('update')->willReturnCallback(static function (string $uuid, array $fields) use (&$written): bool {
            $written[] = $fields;
            return true;
        });

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->snooze(self::TASK, new \DateTimeImmutable('2026-12-06 09:00:00'), $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->snooze(self::TASK, new \DateTimeImmutable('2026-12-08 00:00:00'), $this->me, self::everything(), 3, 'Waiting on the fax'));
        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->snooze(self::TASK, null, $this->me, self::everything(), 3, null));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->snooze(self::TASK, null, $this->me, self::everything(), 3, null));
        self::assertSame([['snoozed_until' => '2026-12-08 00:00:00'], ['snoozed_until' => null]], $written);
    }

    /** Edit: new wording for an open staff task; blank is refused and the same wording writes nothing. */
    #[Test]
    public function whatATaskAsksForCanBeRewritten(): void
    {
        $this->list->method('task')->willReturn($this->stored());
        $this->tasks->expects(self::once())->method('update')
            ->with(self::TASK, ['description' => 'Call the patient back about the MRI'], 1, 3, null, null, null)
            ->willReturn(true);

        self::assertSame(TaskWriteOutcome::NotAllowed, $this->manager->describe(self::TASK, ' ', $this->me, self::everything(), 3));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->describe(self::TASK, 'Call the patient', $this->me, self::everything(), 3));
        self::assertSame(TaskWriteOutcome::Done, $this->manager->describe(self::TASK, ' Call the patient back about the MRI ', $this->me, self::everything(), 3));
    }

    /** A series whose next copy would be due past the year 9999 ends there rather than storing a date the column can't hold. */
    #[Test]
    public function aSeriesEndsWhereADatetimeEnds(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Renew the certificate',
            null,
            TaskStatus::Completed,
            TaskPriority::Routine,
            new \DateTimeImmutable('9999-12-31 23:59:59'),
            7,
            'Lovelace, Ada',
            'T001',
            null,
            null,
            null,
            'nursing',
            'Nursing',
            null,
            null,
            'Admin',
            null,
            null,
            3,
            TaskRecurrence::Daily,
        ));
        $this->tasks->expects(self::never())->method('insert');
        $this->tasks->expects(self::once())->method('update')->with(self::TASK, ['recurrence' => null], null, 3)->willReturn(true);

        $this->expectException(\DomainException::class);
        $this->manager->repeatClosed(self::TASK);
    }
}
