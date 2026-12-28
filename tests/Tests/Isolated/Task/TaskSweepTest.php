<?php

/**
 * The background sweep: escalating overdue tasks at the version it read, and repeating tasks
 * closed somewhere other than the task list.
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
use OpenEMR\Services\Background\BackgroundServiceDeferredException;
use OpenEMR\Task\TaskAutomation;
use OpenEMR\Task\TaskEscalation;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskManager;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskRecurrence;
use OpenEMR\Task\TaskSourceQueries;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskStore;
use OpenEMR\Task\TaskSummary;
use OpenEMR\Task\TaskSweep;
use OpenEMR\Task\TaskSweepQueries;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
final class TaskSweepTest extends TestCase
{
    private const LATE = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';
    private const MOVED = '2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10';

    private TaskStore&MockObject $tasks;

    private TaskSweepQueries&MockObject $queries;

    private TaskList&MockObject $list;

    /** @var list<TaskChangedEvent> */
    private array $events = [];

    private TaskSweep $sweep;

    private FakeTaskSettingsLock $settingsLock;

    private EventDispatcher $dispatcher;

    /** A sweep at 2026-12-06 09:30 whose dispatcher records each change it tells listeners about. */
    protected function setUp(): void
    {
        $this->tasks = $this->createMock(TaskStore::class);
        // One transaction in the database; here, the work run as it is.
        $this->tasks->method('atomically')->willReturnCallback(static fn(callable $action): mixed => $action());
        $this->queries = $this->createMock(TaskSweepQueries::class);
        $this->list = $this->createMock(TaskList::class);
        $this->list->method('queues')->willReturn(['nursing' => 'Nursing']);
        // The database matches a queue as the list's join does: here, without case.
        $this->list->method('activeQueueId')->willReturnCallback(static fn(string $queue): ?string => array_find(['nursing'], static fn(string $id): bool => mb_strtolower($id) === mb_strtolower($queue)));
        $this->list->method('patientName')->willReturn('Lovelace, Ada');
        $dispatcher = new EventDispatcher();
        $this->dispatcher = $dispatcher;
        $dispatcher->addListener(TaskChangedEvent::EVENT_NAME, function (TaskChangedEvent $event): void {
            $this->events[] = $event;
        });
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        $manager = new TaskManager($this->tasks, $this->list, $dispatcher, $clock, new NullLogger());
        // No automatic task source is turned on here; TaskAutomationTest covers them.
        $sources = $this->createMock(TaskSourceQueries::class);
        $sources->method('sourceSetups')->willReturn([]);
        $this->settingsLock = new FakeTaskSettingsLock();
        $this->sweep = new TaskSweep(
            $this->tasks,
            $this->queries,
            $manager,
            new TaskAutomation($manager, $sources, new NullLogger()),
            $dispatcher,
            $clock,
            new NullLogger(),
            $this->settingsLock,
        );
    }

    /**
     * A run holds the settings lock from before it reads anything until it ends, so a change to the
     * settings lands before it or after it; while a change is being saved, the run is deferred, for
     * the background runner to report so.
     */
    #[Test]
    public function aRunHoldsTheSettingsLockAndIsSkippedWhileAChangeIsSaved(): void
    {
        $this->queries->expects(self::once())->method('dueForEscalation')
            ->willReturnCallback(function (): array {
                self::assertTrue($this->settingsLock->held, 'the settings are read under the lock');
                return [];
            });
        $this->queries->method('closedRepeating')->willReturn([]);

        $this->sweep->run();
        self::assertSame(['acquire:0', 'release'], $this->settingsLock->calls, 'taken without waiting, and let go');

        $this->settingsLock->heldElsewhere = true;
        try {
            $this->sweep->run();
            self::fail('a run while the settings are being changed is deferred');
        } catch (BackgroundServiceDeferredException) {
            self::assertSame(['acquire:0', 'release', 'acquire:0'], $this->settingsLock->calls, 'deferred, reading nothing');
        }
    }

    /** A run that fails partway still lets the lock go, so the settings can be changed. */
    #[Test]
    public function aRunThatFailsLetsTheLockGo(): void
    {
        $this->queries->method('dueForEscalation')->willThrowException(new \RuntimeException('The database went away'));

        try {
            $this->sweep->run();
            self::fail('the failure reaches the background service');
        } catch (\RuntimeException) {
            self::assertSame(['acquire:0', 'release'], $this->settingsLock->calls);
        }
    }

    /** Each overdue task takes its step at the version read, as OpenEMR; one changed meanwhile is left for the next run. */
    #[Test]
    public function overdueTasksAreEscalatedAtTheVersionRead(): void
    {
        $this->queries->method('dueForEscalation')->willReturn([
            new TaskEscalation(self::LATE, 2, 7, TaskStatus::Requested, TaskPriority::Routine, 'nursing', null),
            new TaskEscalation(self::MOVED, 5, null, TaskStatus::Accepted, TaskPriority::Stat, 'nursing', 'providers'),
        ]);
        $this->queries->method('closedRepeating')->willReturn([]);
        $this->tasks->expects(self::exactly(2))->method('update')
            ->willReturnCallback(static function (string $uuid, array $fields, ?int $userId, ?int $version, ?array $inputs, ?array $outputs, ?string $reason): bool {
                self::assertNull($userId, 'OpenEMR, not a user');
                self::assertSame('openemr:escalated', $reason);
                self::assertSame('2026-12-06 09:30:00', $fields['escalated_at']);
                if ($uuid === self::LATE) {
                    self::assertSame([2, 'urgent'], [$version, $fields['priority']]);
                    return true;
                }
                self::assertSame([5, 'providers', 'requested'], [$version, $fields['queue'], $fields['status']]);
                return false;
            });

        self::assertSame(['escalated' => 1, 'repeated' => 0, 'opened' => 0, 'closed' => 0, 'raised' => 0], $this->sweep->run());
        self::assertCount(1, $this->events);
        self::assertSame([self::LATE, null, false], [$this->events[0]->taskUuid, $this->events[0]->actorUserId, $this->events[0]->statusChanged()]);
    }

    /** A repeating task closed through the API gets its next copy from the sweep. */
    #[Test]
    public function repeatingTasksClosedElsewhereAreRepeated(): void
    {
        $this->queries->method('dueForEscalation')->willReturn([]);
        $this->queries->method('closedRepeating')->willReturn([self::LATE]);
        $this->list->method('task')->willReturn(new TaskSummary(
            self::LATE,
            'Check the fridge log',
            null,
            TaskStatus::Completed,
            TaskPriority::Routine,
            null,
            null,
            null,
            null,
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
            TaskRecurrence::Daily,
        ));
        $this->tasks->expects(self::once())->method('update')->with(self::LATE, ['recurrence' => null], null, 3)->willReturn(true);
        $this->tasks->expects(self::once())->method('insert')->willReturn(self::MOVED);

        self::assertSame(['escalated' => 0, 'repeated' => 1, 'opened' => 0, 'closed' => 0, 'raised' => 0], $this->sweep->run());
    }

    /** A task held past the lock wait is left for the next run; the rest of the run goes on. */
    #[Test]
    public function aTaskThatCannotBeEscalatedDoesNotStopTheRun(): void
    {
        $this->queries->method('dueForEscalation')->willReturn([
            new TaskEscalation(self::LATE, 2, 7, TaskStatus::Requested, TaskPriority::Routine, 'nursing', null),
            new TaskEscalation(self::MOVED, 5, 7, TaskStatus::Requested, TaskPriority::Routine, 'nursing', null),
        ]);
        $this->queries->method('closedRepeating')->willReturn([]);
        $this->tasks->expects(self::exactly(2))->method('update')
            ->willReturnCallback(static function (string $uuid): bool {
                if ($uuid === self::LATE) {
                    throw new SqlQueryException('SELECT ... FOR UPDATE', 'Lock wait timeout exceeded');
                }
                return true;
            });

        self::assertSame(['escalated' => 1, 'repeated' => 0, 'opened' => 0, 'closed' => 0, 'raised' => 0], $this->sweep->run());
        self::assertCount(1, $this->events);
        self::assertSame(self::MOVED, $this->events[0]->taskUuid);
    }

    /** A listener that fails after an escalation is saved doesn't stop the sweep: repeats still run. */
    #[Test]
    public function aListenerThatFailsDoesNotStopTheRun(): void
    {
        $this->dispatcher->addListener(TaskChangedEvent::EVENT_NAME, static function (): never {
            throw new \RuntimeException('The listener is down');
        }, 10);
        $this->queries->method('dueForEscalation')->willReturn([
            new TaskEscalation(self::LATE, 2, 7, TaskStatus::Requested, TaskPriority::Routine, 'nursing', null),
            new TaskEscalation(self::MOVED, 5, 7, TaskStatus::Requested, TaskPriority::Routine, 'nursing', null),
        ]);
        $this->queries->expects(self::once())->method('closedRepeating')->willReturn([]);
        $this->tasks->expects(self::exactly(2))->method('update')->willReturn(true);

        self::assertSame(['escalated' => 2, 'repeated' => 0, 'opened' => 0, 'closed' => 0, 'raised' => 0], $this->sweep->run());
    }
}
