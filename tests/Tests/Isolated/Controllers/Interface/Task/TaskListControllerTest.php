<?php

/**
 * The task list page: which tasks it asks for, how a posted change is read and answered, and
 * who may see a task's history.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Task;

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Controllers\Interface\Task\TaskListController;
use OpenEMR\Services\PatientFlags\FlagAccess;
use OpenEMR\Task\NewTask;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskAccessLevel;
use OpenEMR\Task\TaskAction;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskCommands;
use OpenEMR\Task\TaskCoverage;
use OpenEMR\Task\TaskCreated;
use OpenEMR\Task\TaskDueFilter;
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskFlagAnswerChoice;
use OpenEMR\Task\TaskFlagDetails;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskNoteEntry;
use OpenEMR\Task\TaskPage;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskQueueAdmin;
use OpenEMR\Task\TaskQueueFigures;
use OpenEMR\Task\TaskQueueSetup;
use OpenEMR\Task\TaskScope;
use OpenEMR\Task\TaskSettings;
use OpenEMR\Task\TaskSourceKind;
use OpenEMR\Task\TaskSourceQueries;
use OpenEMR\Task\TaskSourceSetup;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskStatusFilter;
use OpenEMR\Task\TaskSummary;
use OpenEMR\Task\TaskTemplate;
use OpenEMR\Task\TaskWriteOutcome;
use OpenEMR\Tests\Isolated\Task\FakeTaskSettingsLock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[Group('isolated')]
final class TaskListControllerTest extends TestCase
{
    private const TASK = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';
    private const ME = '95e8d830-3068-48cf-930a-2fefb18c2bcf';

    private TaskList&MockObject $list;

    private TaskCommands&MockObject $commands;

    private TaskSettings&MockObject $settings;

    private Session $session;

    private TaskActor $me;

    private TaskQueueAdmin&MockObject $queueAdmin;

    private TaskSourceQueries&MockObject $sources;

    private FakeTaskSettingsLock $settingsLock;

    /** The signed-in user 7 with a queue, and a session holding a CSRF key. */
    protected function setUp(): void
    {
        $this->me = new TaskActor(7, self::ME);
        $this->list = $this->createMock(TaskList::class);
        // User 8 is a colleague who can cover; no one else is an active user.
        $this->list->method('actor')->willReturnCallback(fn(int $id): ?TaskActor => match ($id) {
            7 => $this->me,
            8 => new TaskActor(8, '1b4e28ba-2fa1-41d2-883f-0016d3cca427'),
            default => null,
        });
        $this->list->method('inboxCounts')->willReturn(['open' => 3, 'overdue' => 1, 'new' => 0, 'updates' => 0]);
        $this->list->method('queues')->willReturn(['nursing' => 'Nursing']);
        $this->list->method('queuesOf')->willReturn(['nursing']);
        $this->list->method('owners')->willReturn([7 => 'Ada Admin']);
        $this->commands = $this->createMock(TaskCommands::class);
        $this->queueAdmin = $this->createMock(TaskQueueAdmin::class);
        $this->sources = $this->createMock(TaskSourceQueries::class);
        $this->settings = $this->createMock(TaskSettings::class);
        $this->settingsLock = new FakeTaskSettingsLock();
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->set('csrf_private_key', 'controller-test-key');
        $this->session->set('authUserID', '7');
    }

    private function controller(?TaskAccess $access = null, bool $enabled = true, ?FlagAccess $flagAccess = null, bool $managesFlags = true): TaskListController
    {
        $access ??= TaskAccess::everything();
        $twig = new Environment(new ArrayLoader([
            TaskListController::TEMPLATE => '{{ rows|length }}/{{ total }}/{{ limit }}|{{ selfQuery|raw }}|{{ counts.open }},{{ counts.overdue }}'
                . '|{{ myQueues|join(",") }}|{{ patientName }}|{{ notice }}|{{ openNew ? "new" : "" }}|{{ today }}|{{ csrfToken is empty ? "" : "token" }}',
            TaskListController::OFF_TEMPLATE => 'off',
            TaskListController::HISTORY_TEMPLATE => '{{ task.uuid }}:{% for e in entries %}{{ e.kind }}{% endfor %}',
            TaskListController::REPORT_TEMPLATE => '{% for f in figures %}{{ f.title }}:{{ f.open }}/{{ f.done }},{% endfor %}{{ days }}',
            TaskListController::DETAIL_TEMPLATE => '{{ row.uuid }}|{{ selfQuery|raw }}|{% for e in entries %}{{ e.kind }}{% endfor %}|{{ tomorrow }}'
                . '|{{ flag is null ? "" : flag.flagTitle ~ ":" ~ flag.answerTitle }}|{{ flagHidden ? "hidden" : "" }}',
            TaskListController::QUEUES_TEMPLATE => '{% for s in sources %}{{ s.kind.value }}={{ s.enabled ? "on" : "off" }},{% endfor %}'
                . '{% for s in setups %}{{ s.queue }}:{{ s.members|join(",") }}:{{ s.escalateAfterHours }}:{{ s.escalateTo }}{% endfor %}|{{ notice }}'
                . '|{% for a in flagAnswers %}{{ a.flag }}:{{ a.answer }},{% endfor %}',
        ]));
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
        return new TaskListController($this->list, $this->commands, $this->queueAdmin, $this->sources, $this->settings, $twig, $this->session, $clock, $access, new NullLogger(), $this->settingsLock, $enabled, $flagAccess, $managesFlags);
    }

    private static function task(?int $patientId = 3, int $version = 1): TaskSummary
    {
        return new TaskSummary(
            self::TASK,
            'Call the patient',
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            $patientId,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $version,
        );
    }

    /** Turned off in Features, every view and every change says so and touches nothing. */
    #[Test]
    public function turnedOffEveryViewSaysSo(): void
    {
        $this->list->expects(self::never())->method('tasks');
        $this->commands->expects(self::never())->method('create');
        $off = $this->controller(enabled: false);

        foreach (['', '?view=history&uuid=' . self::TASK, '?scope=all'] as $query) {
            $response = $off->dispatchAction(Request::create('/interface/main/tasks/tasks.php' . $query));
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('off', $response->getContent());
        }
        $posted = $off->dispatchAction(Request::create('/interface/main/tasks/tasks.php', 'POST', ['action' => 'create', 'description' => 'Call']));
        self::assertSame('off', $posted->getContent());
    }

    #[Test]
    public function theListShowsWhatItsQueryStringAsksFor(): void
    {
        $this->list->expects(self::once())->method('tasks')
            ->with(new TaskFilter(TaskScope::All, TaskStatusFilter::Open, TaskDueFilter::Overdue, null, 3), $this->me, self::anything(), self::anything(), TaskListController::LIMIT)
            ->willReturn(new TaskPage([self::task()], 1));
        $this->list->method('patientName')->with(3)->willReturn('Lovelace, Ada');

        $response = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?scope=all&due=overdue&pid=3&notice=saved&new=1'));

        self::assertSame('1/1/500|scope=all&due=overdue&pid=3|3,1|nursing|Lovelace, Ada|saved|new|2026-12-06|token', $response->getContent());
        self::assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
    }

    /** Someone who sees only office tasks doesn't learn whose a pid is. */
    #[Test]
    public function thePatientsNameNeedsPatientAccess(): void
    {
        $this->list->method('tasks')->willReturn(new TaskPage([], 0));
        $this->list->expects(self::never())->method('patientName');
        $response = $this->controller(new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change))
            ->dispatchAction(Request::create('/interface/main/tasks/tasks.php?pid=3'));
        self::assertStringContainsString('|nursing||', (string)$response->getContent());
    }

    #[Test]
    public function aNoticeItDoesNotKnowIsNotShown(): void
    {
        $this->list->method('tasks')->willReturn(new TaskPage([], 0));
        $response = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?notice=<script>'));
        self::assertStringContainsString('||||2026-12-06', (string)$response->getContent());
    }

    #[Test]
    public function aPostedChangeGoesBackToTheSameListWithHowItWent(): void
    {
        $this->commands->expects(self::once())->method('act')
            ->with(self::TASK, TaskAction::Complete, $this->me, self::anything(), 4, '')
            ->willReturn(TaskWriteOutcome::Conflict);
        $request = Request::create('/interface/main/tasks/tasks.php?scope=mine&queue=nursing', 'POST', [
            'csrf_token_form' => CsrfUtils::collectCsrfToken($this->session),
            'action' => 'act',
            'act' => 'complete',
            'uuid' => self::TASK,
            'version' => '4',
        ]);

        $response = $this->controller()->dispatchAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('tasks.php?scope=mine&queue=nursing&notice=conflict', $response->getTargetUrl());
    }

    /**
     * Saved, but a listener failed after it: the page says so, so the person doesn't make it again,
     * and the change is still one they've seen.
     */
    #[Test]
    public function aListenersFailureAfterASaveIsShownAsSavedWithAWarning(): void
    {
        $this->commands->method('create')->willReturn(new TaskCreated(self::TASK, TaskWriteOutcome::DoneListenerFailed));
        $this->commands->method('note')->willReturn(TaskWriteOutcome::DoneListenerFailed);
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 0);
        $controller = $this->controller();

        self::assertSame('created-warned', $controller->change(new InputBag(['action' => 'create', 'description' => 'Call']), $this->me));
        self::assertSame('saved-warned', $controller->change(new InputBag(['action' => 'note', 'uuid' => self::TASK, 'text' => 'Called']), $this->me));
    }

    #[Test]
    public function aNewTaskGivenToNoOneAndNoQueueIsTheCreators(): void
    {
        $created = [];
        $this->commands->expects(self::exactly(2))->method('create')
            ->willReturnCallback(static function (NewTask $task) use (&$created): TaskCreated {
                $created[] = $task;
                return new TaskCreated(self::TASK, TaskWriteOutcome::Done);
            });
        $controller = $this->controller();

        self::assertSame('created', $controller->change(new InputBag(['action' => 'create', 'description' => 'Call', 'pid' => '3', 'due' => '2026-12-08', 'priority' => 'asap']), $this->me));
        self::assertSame('created', $controller->change(new InputBag(['action' => 'create', 'description' => 'File it', 'queue' => 'nursing']), $this->me));

        self::assertSame([7, null], [$created[0]->ownerUserId, $created[1]->ownerUserId]);
        self::assertSame([3, null], [$created[0]->patientId, $created[1]->patientId]);
        self::assertSame(TaskPriority::Asap, $created[0]->priority);
        self::assertSame('2026-12-08 23:59:59', $created[0]->due?->format('Y-m-d H:i:s'), 'due by the end of the day');
        self::assertSame('nursing', $created[1]->queue);
    }

    #[Test]
    public function aNewTaskTheFormCannotMakeIsInvalid(): void
    {
        $this->commands->method('create')->willThrowException(new \DomainException('no such queue'));
        $controller = $this->controller();
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'create', 'description' => 'Call', 'due' => '2026-02-30']), $this->me));
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'create', 'description' => '']), $this->me));
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'create', 'description' => 'Call', 'queue' => 'gone']), $this->me));
    }

    #[Test]
    public function aPatientsTaskNeedsPatientAccessAndOfficeWorkNeedsNotesAccess(): void
    {
        $this->commands->expects(self::never())->method('create');
        self::assertSame('not-allowed', $this->controller(new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change))->change(new InputBag(['action' => 'create', 'description' => 'Call', 'pid' => '3']), $this->me));
        self::assertSame('not-allowed', $this->controller(new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::None))->change(new InputBag(['action' => 'create', 'description' => 'Restock']), $this->me));
        self::assertSame('not-allowed', $this->controller(new TaskAccess(TaskAccessLevel::View, TaskAccessLevel::View))->change(new InputBag(['action' => 'create', 'description' => 'Restock']), $this->me), 'view only');
    }

    #[Test]
    public function eachKindOfChangeReachesItsCommand(): void
    {
        $this->commands->expects(self::once())->method('assign')->with(self::TASK, null, 'nursing', $this->me, self::anything(), 2, 'Out today')->willReturn(TaskWriteOutcome::Done);
        $this->commands->expects(self::once())->method('schedule')->with(self::TASK, TaskPriority::Routine, null, null, $this->me, self::anything(), 2)->willReturn(TaskWriteOutcome::NotAllowed);
        $this->commands->expects(self::once())->method('note')->with(self::TASK, 'Hi', $this->me, self::anything())->willReturn(TaskWriteOutcome::NotFound);
        $this->list->expects(self::once())->method('setQueuesOf')->with(7, ['nursing', 'front_desk']);
        $controller = $this->controller();

        self::assertSame('saved', $controller->change(new InputBag(['action' => 'assign', 'uuid' => self::TASK, 'version' => '2', 'owner' => '', 'queue' => 'nursing', 'reason' => 'Out today']), $this->me));
        self::assertSame('not-allowed', $controller->change(new InputBag(['action' => 'schedule', 'uuid' => self::TASK, 'version' => '2', 'priority' => 'whenever', 'due' => '']), $this->me));
        self::assertSame('not-found', $controller->change(new InputBag(['action' => 'note', 'uuid' => self::TASK, 'text' => 'Hi']), $this->me));
        self::assertSame('saved', $controller->change(new InputBag(['action' => 'queues', 'queues' => ['nursing', 'front_desk']]), $this->me));
        self::assertSame('not-allowed', $controller->change(new InputBag(['action' => 'act', 'act' => 'shred']), $this->me));
        self::assertSame('not-allowed', $controller->change(new InputBag(['action' => 'drop-table']), $this->me));
    }

    /** Put back, return to sender, snooze (to the start of the day chosen, or awake when blank) and edit reach their commands. */
    #[Test]
    public function theWorkflowChangesReachTheirCommands(): void
    {
        $this->commands->expects(self::once())->method('putBack')->with(self::TASK, $this->me, self::anything(), 4)->willReturn(TaskWriteOutcome::Done);
        $this->commands->expects(self::once())->method('returnToRequester')->with(self::TASK, $this->me, self::anything(), 4, 'Wrong patient')->willReturn(TaskWriteOutcome::Conflict);
        $snoozed = [];
        $this->commands->expects(self::exactly(2))->method('snooze')
            ->willReturnCallback(static function (string $uuid, ?\DateTimeImmutable $until) use (&$snoozed): TaskWriteOutcome {
                $snoozed[] = $until?->format('Y-m-d H:i:s');
                return TaskWriteOutcome::Done;
            });
        $this->commands->expects(self::once())->method('describe')->with(self::TASK, 'Call back', $this->me, self::anything(), 4)->willReturn(TaskWriteOutcome::Done);
        $controller = $this->controller();

        self::assertSame('saved', $controller->change(new InputBag(['action' => 'putback', 'uuid' => self::TASK, 'version' => '4']), $this->me));
        self::assertSame('conflict', $controller->change(new InputBag(['action' => 'return', 'uuid' => self::TASK, 'version' => '4', 'reason' => 'Wrong patient']), $this->me));
        self::assertSame('saved', $controller->change(new InputBag(['action' => 'snooze', 'uuid' => self::TASK, 'version' => '4', 'until' => '2026-12-10']), $this->me));
        self::assertSame('saved', $controller->change(new InputBag(['action' => 'snooze', 'uuid' => self::TASK, 'version' => '4', 'until' => '']), $this->me));
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'snooze', 'uuid' => self::TASK, 'version' => '4', 'until' => 'soon']), $this->me));
        // trim() takes NUL bytes off, so a NUL alone mustn't pass for the empty date that wakes a task.
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'snooze', 'uuid' => self::TASK, 'version' => '4', 'until' => "\0"]), $this->me));
        self::assertSame('saved', $controller->change(new InputBag(['action' => 'describe', 'uuid' => self::TASK, 'version' => '4', 'description' => 'Call back']), $this->me));
        self::assertSame(['2026-12-10 00:00:00', null], $snoozed);
    }

    #[Test]
    public function aTasksHistoryIsShownOnlyToWhoMaySeeTheTask(): void
    {
        $this->list->method('task')->willReturn(self::task(3));
        $this->list->method('history')->willReturn([
            new TaskNoteEntry(new \DateTimeImmutable('2026-12-06 09:00:00'), 'created', null, 'requested', null, 'Ada Admin'),
            new TaskNoteEntry(new \DateTimeImmutable('2026-12-06 09:10:00'), 'note', null, null, 'Hi', 'Ada Admin'),
        ]);
        // Opening the history is seeing the task, at the version shown, with the marks read before
        // it, as a panel does; a hidden one is never marked.
        $this->list->method('seenMarks')->with(self::TASK, 7)->willReturn(3);
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 1, 3)->willReturn(true);

        $shown = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=history&uuid=' . self::TASK));
        self::assertSame(self::TASK . ':creatednote', $shown->getContent());

        $hidden = $this->controller(new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change))->history(self::TASK, $this->me);
        self::assertSame(404, $hidden->getStatusCode());
        self::assertSame('', $hidden->getContent());
    }

    /** A bulk change goes to each task checked at the version shown, counts what took it, and skips malformed entries. */
    #[Test]
    public function aBulkChangeIsMadeToEachTaskCheckedAndCounted(): void
    {
        $other = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';
        $this->commands->expects(self::exactly(2))->method('act')
            ->willReturnCallback(static fn(string $uuid, TaskAction $action, TaskActor $actor, TaskAccess $access, int $version): TaskWriteOutcome
                => $action === TaskAction::Complete && $version === 2 ? TaskWriteOutcome::Done : TaskWriteOutcome::Conflict);
        // Seen at the version the list showed: the user's own change isn't new to them, and a change
        // someone makes straight after stays new.
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 2)->willReturn(true);
        $controller = $this->controller();

        self::assertSame(['done' => 1, 'skipped' => 1, 'warned' => 0], $controller->bulk(new InputBag([
            'op' => 'complete',
            'tasks' => [self::TASK . ':2', $other . ':5', 'not-a-task', 'x:1'],
        ]), $this->me));
    }

    /** Marking checked tasks read records the version the list showed, once, so a change made since stays new. */
    #[Test]
    public function aBulkMarkAsReadRecordsTheVersionShown(): void
    {
        // Changed to version 3 since the list showed version 2: version 3 stays new.
        $this->list->method('task')->willReturn(self::task(3, 3));
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 2)->willReturn(true);

        self::assertSame(['done' => 1, 'skipped' => 0, 'warned' => 0], $this->controller()->bulk(new InputBag(['op' => 'seen', 'tasks' => [self::TASK . ':2']]), $this->me));
    }

    /** Marking checked tasks new leaves one changed since the list showed it alone, as every bulk change does. */
    #[Test]
    public function aBulkMarkAsNewLeavesATaskChangedSinceAlone(): void
    {
        $this->list->method('task')->willReturn(self::task(3, 3));
        // The store checks the version in the write itself: only version 3 is still current.
        $this->list->expects(self::exactly(2))->method('markUnseen')
            ->willReturnCallback(static fn(string $uuid, int $userId, ?int $version): bool => $version === 3);
        $controller = $this->controller();

        self::assertSame(['done' => 0, 'skipped' => 1, 'warned' => 0], $controller->bulk(new InputBag(['op' => 'unseen', 'tasks' => [self::TASK . ':2']]), $this->me), 'shown at 2, now 3');
        self::assertSame(['done' => 1, 'skipped' => 0, 'warned' => 0], $controller->bulk(new InputBag(['op' => 'unseen', 'tasks' => [self::TASK . ':3']]), $this->me), 'shown at 3');
    }

    /** Past the limit, checked tasks are left as they are and counted as skipped, not dropped. */
    #[Test]
    public function tasksPastTheBulkLimitAreCountedAsSkipped(): void
    {
        $tasks = [];
        for ($i = 0; $i <= TaskListController::BULK_MAX; $i++) {
            $tasks[] = sprintf('1b4e28ba-2fa1-41d2-883f-%012d:1', $i);
        }
        $this->commands->expects(self::exactly(TaskListController::BULK_MAX))->method('act')->willReturn(TaskWriteOutcome::Done);

        self::assertSame(['done' => TaskListController::BULK_MAX, 'skipped' => 1, 'warned' => 0], $this->controller()->bulk(new InputBag(['op' => 'take', 'tasks' => $tasks]), $this->me));
    }

    /** A date a datetime column can't hold is refused on every form: the Schedule form's due date too. */
    #[Test]
    public function aDateOutsideTheStorableYearsIsInvalid(): void
    {
        $this->commands->expects(self::never())->method('schedule');

        self::assertSame('invalid', $this->controller()->change(new InputBag(['action' => 'schedule', 'uuid' => self::TASK, 'version' => '2', 'priority' => 'routine', 'due' => '0999-12-31']), $this->me));
    }

    /**
     * A flag task's panel reads its flag now: shown to one who may see the flag, and to one who may
     * not (the flag limited to some users since), only that it is limited.
     */
    #[Test]
    public function aFlagTasksPanelShowsTheFlagOnlyToWhoMaySeeIt(): void
    {
        $task = new TaskSummary(
            self::TASK,
            'Follow up on a patient flag',
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            3,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            1,
            source: 'core/flag:31',
        );
        $this->list->method('task')->willReturn($task);
        $this->sources->method('flagForTask')->with('core/flag:31')
            ->willReturn(new TaskFlagDetails('Interpreter needed', 'Yes', 'Book an interpreter', 'patients|sensitive'));
        $allowed = new class implements FlagAccess {
            public function canSee(string $acoSpec): bool
            {
                return true;
            }
        };
        $refused = new class implements FlagAccess {
            public function canSee(string $acoSpec): bool
            {
                return $acoSpec === '';
            }
        };
        $request = Request::create('/interface/main/tasks/tasks.php?view=detail&peek=1&uuid=' . self::TASK);

        self::assertStringEndsWith('|Interpreter needed:Yes|', (string)$this->controller(flagAccess: $allowed)->dispatchAction($request)->getContent());
        self::assertStringEndsWith('||hidden', (string)$this->controller(flagAccess: $refused)->dispatchAction($request)->getContent());
        self::assertStringEndsWith('||hidden', (string)$this->controller()->dispatchAction($request)->getContent(), 'no flag access given: hidden');
    }

    /**
     * Without patients/flags, tasks.php gives no FlagAccess, so even a flag no ACO restricts stays
     * hidden, as on the flags card and badges.
     */
    #[Test]
    public function anUnrestrictedFlagIsHiddenWithoutFlagAccess(): void
    {
        $this->list->method('task')->willReturn(new TaskSummary(
            self::TASK,
            'Follow up on a patient flag',
            null,
            TaskStatus::Requested,
            TaskPriority::Routine,
            null,
            3,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            1,
            source: 'core/flag:31',
        ));
        $this->sources->method('flagForTask')->willReturn(new TaskFlagDetails('Fall risk', 'High', 'Bed alarm', ''));
        $request = Request::create('/interface/main/tasks/tasks.php?view=detail&peek=1&uuid=' . self::TASK);

        self::assertStringEndsWith('||hidden', (string)$this->controller(flagAccess: null)->dispatchAction($request)->getContent());
    }

    /** A panel the list reloads on its own (peek) is shown without marking the task seen. */
    #[Test]
    public function aPanelTheListReloadsOnItsOwnIsNotSeen(): void
    {
        $this->list->method('task')->willReturn(self::task(3));
        $this->list->expects(self::never())->method('markSeen');

        $shown = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=detail&peek=1&uuid=' . self::TASK));
        self::assertSame(200, $shown->getStatusCode());
    }

    /** A note carries no version, so it only clears a mark as new: version 0, which never lowers one seen. */
    #[Test]
    public function aNoteOnlyClearsAMarkAsNew(): void
    {
        $this->commands->method('note')->willReturn(TaskWriteOutcome::Done);
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 0)->willReturn(true);

        self::assertSame('saved', $this->controller()->change(new InputBag(['action' => 'note', 'uuid' => self::TASK, 'text' => 'Called back']), $this->me));
    }

    /** A bulk snooze needs a date; one that isn't a date skips them all. */
    #[Test]
    public function aBulkSnoozeNeedsADate(): void
    {
        $this->commands->expects(self::never())->method('snooze');
        $controller = $this->controller();

        self::assertSame(['done' => 0, 'skipped' => 1, 'warned' => 0], $controller->bulk(new InputBag(['op' => 'snooze', 'until' => '', 'tasks' => [self::TASK . ':2']]), $this->me));
        self::assertSame(['done' => 0, 'skipped' => 1, 'warned' => 0], $controller->bulk(new InputBag(['op' => 'snooze', 'until' => 'friday', 'tasks' => [self::TASK . ':2']]), $this->me));
        // A NUL byte makes PHP's date parsing throw a ValueError; it is refused like any other non-date.
        self::assertSame(['done' => 0, 'skipped' => 1, 'warned' => 0], $controller->bulk(new InputBag(['op' => 'snooze', 'until' => "2027-01\0-30", 'tasks' => [self::TASK . ':2']]), $this->me));
    }

    /** A change the database rolls back (a lock wait) skips that task, and the batch goes on to the rest. */
    #[Test]
    public function aRolledBackBulkChangeSkipsItsTaskAndTheBatchGoesOn(): void
    {
        $other = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';
        $this->commands->expects(self::exactly(2))->method('act')
            ->willReturnCallback(static function (string $uuid): TaskWriteOutcome {
                if ($uuid === self::TASK) {
                    throw new SqlQueryException(sqlStatement: 'UPDATE', message: 'Lock wait timeout exceeded');
                }
                return TaskWriteOutcome::Done;
            });

        self::assertSame(['done' => 1, 'skipped' => 1, 'warned' => 0], $this->controller()->bulk(new InputBag(['op' => 'complete', 'tasks' => [self::TASK . ':2', $other . ':2']]), $this->me));
    }

    /** A bulk change saved while a listener failed counts as changed, and as warned, so the list says so. */
    #[Test]
    public function aBulkChangeSavedWithAFailedListenerIsCountedAsWarned(): void
    {
        $other = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';
        $this->commands->expects(self::exactly(2))->method('act')
            ->willReturnCallback(static fn(string $uuid): TaskWriteOutcome
                => $uuid === self::TASK ? TaskWriteOutcome::DoneListenerFailed : TaskWriteOutcome::Done);

        self::assertSame(['done' => 2, 'skipped' => 0, 'warned' => 1], $this->controller()->bulk(new InputBag(['op' => 'complete', 'tasks' => [self::TASK . ':2', $other . ':2']]), $this->me));
    }

    /** A read mark that fails to save (a lock wait) skips that task, and the batch goes on to the rest. */
    #[Test]
    public function aFailedReadMarkSkipsItsTaskAndTheBatchGoesOn(): void
    {
        $other = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';
        $this->list->method('task')->willReturn(self::task(3, 2));
        $this->list->expects(self::exactly(2))->method('markSeen')
            ->willReturnCallback(static function (string $uuid): bool {
                if ($uuid === self::TASK) {
                    throw new SqlQueryException(sqlStatement: 'INSERT', message: 'Lock wait timeout exceeded');
                }
                return true;
            });

        self::assertSame(['done' => 1, 'skipped' => 1, 'warned' => 0], $this->controller()->bulk(new InputBag(['op' => 'seen', 'tasks' => [self::TASK . ':2', $other . ':2']]), $this->me));
    }

    /**
     * A task's panel posts back to the list it was opened from, and opening it sees the task, with the
     * marks read before it was made; a hidden task has none.
     */
    #[Test]
    public function aTasksPanelIsShownOnlyToWhoMaySeeTheTask(): void
    {
        $this->list->method('task')->willReturn(self::task(3));
        $this->list->method('history')->willReturn([new TaskNoteEntry(new \DateTimeImmutable('2026-12-06 09:00:00'), 'created', null, 'requested', null, 'Ada Admin')]);
        // Marked new twice before the panel was made: seeing it passes that count on, so a mark set
        // while it was being made isn't cleared.
        $this->list->method('seenMarks')->with(self::TASK, 7)->willReturn(2);
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 1, 2)->willReturn(true);

        $shown = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?scope=all&q=mri&view=detail&uuid=' . self::TASK));
        self::assertSame(self::TASK . '|scope=all&q=mri|created|2026-12-07||', $shown->getContent());

        $hidden = $this->controller(new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change))
            ->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=detail&uuid=' . self::TASK));
        self::assertSame(404, $hidden->getStatusCode());
    }

    /** A panel opened as the task was marked new says it is still new, so the page keeps its New badge. */
    #[Test]
    public function aPanelOpenedAsTheTaskWasMarkedNewLeavesItNew(): void
    {
        $this->list->method('task')->willReturn(self::task(3));
        $this->list->method('history')->willReturn([]);
        $this->list->method('seenMarks')->willReturn(0);
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7, 1, 0)->willReturn(false);

        $shown = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=detail&uuid=' . self::TASK));
        self::assertSame('0', $shown->headers->get('X-Task-Seen'));
    }

    /**
     * When whether the task was marked new can't be read, its panel and history are still shown, but
     * not recorded as seen, since recording them without the count could clear a mark set meanwhile.
     */
    #[Test]
    public function aPanelWhoseMarksCantBeReadIsShownButNotSeen(): void
    {
        $this->list->method('task')->willReturn(self::task(3));
        $this->list->method('history')->willReturn([]);
        $this->list->method('seenMarks')->willThrowException(new SqlQueryException('SELECT', 'Lock wait timeout exceeded'));
        $this->list->expects(self::never())->method('markSeen');

        $panel = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=detail&uuid=' . self::TASK));
        self::assertSame(200, $panel->getStatusCode());
        self::assertSame('0', $panel->headers->get('X-Task-Seen'));
        $history = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=history&uuid=' . self::TASK));
        self::assertSame(200, $history->getStatusCode());
        self::assertSame('0', $history->headers->get('X-Task-Seen'));
    }

    /** Out of office: who covers and from when to when, ended by choosing no one; days that aren't dates are refused. */
    #[Test]
    public function aUserSetsWhoCoversThemWhileAway(): void
    {
        $set = [];
        $this->settings->method('setCoverage')->willReturnCallback(static function (TaskCoverage $coverage) use (&$set): void {
            $set[] = [$coverage->userId, $coverage->coveredBy, $coverage->startsOn->format('Y-m-d'), $coverage->endsOn->format('Y-m-d')];
        });
        $this->settings->expects(self::once())->method('clearCoverage')->with(7);
        $controller = $this->controller();

        self::assertSame('saved', $controller->change(new InputBag(['action' => 'coverage', 'covered_by' => '8', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-12']), $this->me));
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'coverage', 'covered_by' => '8', 'starts_on' => '2026-12-10', 'ends_on' => '']), $this->me));
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'coverage', 'covered_by' => '9', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-11']), $this->me), 'no such user');
        self::assertSame('invalid', $controller->change(new InputBag(['action' => 'coverage', 'covered_by' => '8', 'starts_on' => '2026-12-12', 'ends_on' => '2026-12-10']), $this->me));
        self::assertSame('saved', $controller->change(new InputBag(['action' => 'coverage', 'covered_by' => '']), $this->me));
        self::assertSame([[7, 8, '2026-12-10', '2026-12-12']], $set);
    }

    /** Only someone who may manage the queues stores a template, and one unchecked as offered is stored as retired. */
    #[Test]
    public function administratorsStoreTemplates(): void
    {
        $saved = [];
        $this->settings->method('saveTemplate')->willReturnCallback(static function (TaskTemplate $template) use (&$saved): void {
            $saved[] = [$template->id, $template->title, $template->priority->value, $template->queue, $template->dueDays, $template->active];
        });
        $admin = $this->controller(new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::Change, true));

        self::assertSame('saved', $admin->change(new InputBag([
            'action' => 'template_save', 'title' => 'Results call', 'description' => 'Call with results', 'priority' => 'urgent', 'queue' => 'nursing', 'due_days' => '2', 'active' => '1',
        ]), $this->me));
        self::assertSame('saved', $admin->change(new InputBag(['action' => 'template_save', 'id' => '4', 'title' => 'Old', 'description' => 'Old work', 'active' => '0']), $this->me));
        self::assertSame('invalid', $admin->change(new InputBag(['action' => 'template_save', 'title' => 'Bad', 'description' => 'x', 'due_days' => 'soon']), $this->me));
        $staff = $this->controller(new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::Change));
        self::assertSame('not-allowed', $staff->change(new InputBag(['action' => 'template_save', 'title' => 'T', 'description' => 'D']), $this->me));
        self::assertSame([[null, 'Results call', 'urgent', 'nursing', 2, true], [4, 'Old', 'routine', null, null, false]], $saved);
    }

    /** The report shows each queue's figures. */
    #[Test]
    public function theReportShowsEachQueuesFigures(): void
    {
        $this->settings->method('queueFigures')->willReturn([new TaskQueueFigures('nursing', 'Nursing', 4, 2, 1, null, 9, 3.5)]);

        $shown = $this->controller()->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=report'));
        self::assertSame('Nursing:4/9,30', $shown->getContent());
    }

    /** A task can be marked read or new again, but only one the user may see. */
    #[Test]
    public function aTaskIsMarkedReadOrNewAgain(): void
    {
        $this->list->method('task')->willReturn(self::task(3));
        $this->list->expects(self::once())->method('markSeen')->with(self::TASK, 7)->willReturn(true);
        $this->list->expects(self::once())->method('markUnseen')->with(self::TASK, 7)->willReturn(true);

        self::assertSame('saved', $this->controller()->change(new InputBag(['action' => 'seen', 'uuid' => self::TASK]), $this->me));
        self::assertSame('saved', $this->controller()->change(new InputBag(['action' => 'unseen', 'uuid' => self::TASK]), $this->me));
        self::assertSame('not-found', $this->controller(new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change))->change(new InputBag(['action' => 'unseen', 'uuid' => self::TASK]), $this->me));
    }

    /** Administrators see each queue's members and escalation. */
    #[Test]
    public function administratorsSeeHowEachQueueIsSetUp(): void
    {
        $this->queueAdmin->method('queueSetups')->willReturn([new TaskQueueSetup('nursing', 'Nursing', [7], 24, 'providers')]);
        $this->sources->method('sourceSetups')->willReturn([new TaskSourceSetup(TaskSourceKind::Result, true, 'providers')]);

        $page = $this->controller(TaskAccess::everything())->queueSetup('saved');
        self::assertSame(Response::HTTP_OK, $page->getStatusCode());
        self::assertSame('result=on,nursing:7:24:providers|saved|', $page->getContent());
    }

    /** A queue's setup is stored as posted; a wait that isn't whole hours, or a non-administrator, is refused. */
    #[Test]
    public function aQueueSetupIsStoredAsPosted(): void
    {
        $this->queueAdmin->expects(self::once())->method('saveQueueSetup')
            ->with(new TaskQueueSetup('nursing', '', [7, 9], 48, 'providers'));
        $admin = $this->controller(TaskAccess::everything());

        self::assertSame('saved', $admin->change(new InputBag([
            'action' => 'queue_setup',
            'queue' => 'nursing',
            'members' => ['7', '9', 'x'],
            'escalate_after_hours' => '48',
            'escalate_to' => 'providers',
        ]), $this->me));
        self::assertSame('invalid', $admin->change(new InputBag(['action' => 'queue_setup', 'queue' => 'nursing', 'escalate_after_hours' => '1.5']), $this->me));
        self::assertSame('invalid', $admin->change(new InputBag(['action' => 'queue_setup', 'queue' => 'nursing', 'escalate_to' => 'nursing']), $this->me));
        self::assertSame('not-allowed', $this->controller(new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::Change))->change(new InputBag(['action' => 'queue_setup', 'queue' => 'nursing']), $this->me));
    }

    /** An administrator turns a kind of automatic task on with its queue; an unknown kind, or anyone else, is refused. */
    #[Test]
    public function anAutomaticTaskSourceIsTurnedOnAsPosted(): void
    {
        $this->sources->expects(self::once())->method('saveSourceSetup')
            ->with(new TaskSourceSetup(TaskSourceKind::PatientRequest, true, 'records'));
        $admin = $this->controller(TaskAccess::everything());

        self::assertSame('saved', $admin->change(new InputBag(['action' => 'source_setup', 'source' => 'patient-request', 'enabled' => '1', 'queue' => 'records']), $this->me));
        self::assertSame('not-allowed', $admin->change(new InputBag(['action' => 'source_setup', 'source' => 'faxes', 'enabled' => '1']), $this->me));
        self::assertSame('not-allowed', $this->controller(new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::Change))->change(new InputBag(['action' => 'source_setup', 'source' => 'result', 'enabled' => '1']), $this->me));
    }

    /**
     * A change to what the sweep reads is saved under the settings lock, waiting for a sweep that is
     * running; one that can't wait any longer saves nothing and says the sweep is busy.
     */
    #[Test]
    public function aSettingsChangeWaitsForTheSweep(): void
    {
        $this->sources->expects(self::once())->method('saveSourceSetup')
            ->willReturnCallback(function (): void {
                self::assertTrue($this->settingsLock->held, 'saved under the lock');
            });
        $this->queueAdmin->expects(self::once())->method('saveQueueSetup');
        $admin = $this->controller(TaskAccess::everything());
        $source = new InputBag(['action' => 'source_setup', 'source' => 'patient-request', 'enabled' => '1', 'queue' => 'records']);
        $queue = new InputBag(['action' => 'queue_setup', 'queue' => 'nursing', 'escalate_after_hours' => '4']);

        self::assertSame('saved', $admin->change($source, $this->me));
        self::assertSame('saved', $admin->change($queue, $this->me));
        self::assertSame(['acquire:15', 'release', 'acquire:15', 'release'], $this->settingsLock->calls);

        $this->settingsLock->heldElsewhere = true;
        self::assertSame('busy', $admin->change($source, $this->me));
        self::assertSame('busy', $admin->change($queue, $this->me));
    }

    /**
     * Saving patient flags keeps the days ahead to renew and the ticked answers together, ignoring
     * anything that isn't an answer's id; days ahead that aren't a whole number are refused, and
     * another kind of task saves no answers.
     */
    #[Test]
    public function patientFlagsKeepTheirDaysAheadAndTickedAnswers(): void
    {
        $saved = [];
        $this->sources->method('saveSourceSetup')->willReturnCallback(static function (TaskSourceSetup $setup, ?array $answers = null) use (&$saved): void {
            $saved[] = [$setup, $answers];
        });
        $admin = $this->controller(TaskAccess::everything());

        self::assertSame('saved', $admin->change(new InputBag([
            'action' => 'source_setup', 'source' => 'patient-flag', 'enabled' => '1', 'queue' => 'nursing',
            'lead_days' => ' 21 ', 'answers' => ['5', 'x', '0', '9'],
        ]), $this->me));
        self::assertSame('saved', $admin->change(new InputBag([
            'action' => 'source_setup', 'source' => 'portal-message', 'enabled' => '1', 'queue' => 'front_desk', 'lead_days' => '7', 'answers' => ['5'],
        ]), $this->me));
        self::assertSame('invalid', $admin->change(new InputBag(['action' => 'source_setup', 'source' => 'patient-flag', 'lead_days' => '-3']), $this->me));
        self::assertEquals([
            [new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'nursing', 21), [5, 9]],
            [new TaskSourceSetup(TaskSourceKind::PortalMessage, true, 'front_desk'), null],
        ], $saved);
    }

    /**
     * Someone who may set up the queues but not Patient Flags sees none of the practice's flag
     * answers there, and saving the patient-flag setup leaves the answers as they were.
     */
    #[Test]
    public function flagAnswersAreForThoseWhoMaySetUpPatientFlags(): void
    {
        $this->queueAdmin->method('queueSetups')->willReturn([]);
        $this->sources->method('flagAnswerChoices')->willReturn([new TaskFlagAnswerChoice(5, 'Interpreter needed', 'Yes', 'Book an interpreter', true)]);
        $saved = [];
        $this->sources->method('saveSourceSetup')->willReturnCallback(static function (TaskSourceSetup $setup, ?array $answers = null) use (&$saved): void {
            $saved[] = $answers;
        });
        $queuesOnly = $this->controller(TaskAccess::everything(), managesFlags: false);

        self::assertStringEndsWith('|', (string)$queuesOnly->queueSetup('')->getContent());
        self::assertStringEndsWith('|Interpreter needed:Yes,', (string)$this->controller(TaskAccess::everything())->queueSetup('')->getContent());
        self::assertSame('saved', $queuesOnly->change(new InputBag([
            'action' => 'source_setup', 'source' => 'patient-flag', 'enabled' => '1', 'queue' => 'nursing', 'answers' => ['5'],
        ]), $this->me));
        self::assertSame([null], $saved, 'the answers are left as they were');
    }

    /** An administrator with no task access reaches the queues page. (The denial elsewhere logs to the database, so isn't run here.) */
    #[Test]
    public function anAdministratorWithoutTaskAccessSetsUpOnlyTheQueues(): void
    {
        $this->queueAdmin->method('queueSetups')->willReturn([]);
        $admin = $this->controller(new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::None, true));

        self::assertSame(Response::HTTP_OK, $admin->dispatchAction(Request::create('/interface/main/tasks/tasks.php?view=queues'))->getStatusCode());
    }
}
