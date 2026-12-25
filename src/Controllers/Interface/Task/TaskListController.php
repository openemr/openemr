<?php

/**
 * The task list (#15721): the signed-in user's tasks and their queues' tasks, everyone's on
 * request, with the form to create one and the actions that move one along.
 *
 * A patient's tasks need patients/med, as the FHIR Task API does; tasks for no patient need
 * patients/notes, as Messages does. A change is posted, stored, and redirected back to the list
 * it came from with a notice, so reloading the page does not post it again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\Task;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Services\PatientFlags\FlagAccess;
use OpenEMR\Task\NewTask;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskAction;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskCommands;
use OpenEMR\Task\TaskCoverage;
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskQueueAdmin;
use OpenEMR\Task\TaskQueueSetup;
use OpenEMR\Task\TaskRecurrence;
use OpenEMR\Task\TaskSettings;
use OpenEMR\Task\TaskSettingsBusyException;
use OpenEMR\Task\TaskSettingsLock;
use OpenEMR\Task\TaskSourceKind;
use OpenEMR\Task\TaskSourceQueries;
use OpenEMR\Task\TaskSourceSetup;
use OpenEMR\Task\TaskTemplate;
use OpenEMR\Task\TaskWriteOutcome;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;

final readonly class TaskListController
{
    public const TEMPLATE = 'tasks/task_list.html.twig';
    public const HISTORY_TEMPLATE = 'tasks/task_history.html.twig';
    public const OFF_TEMPLATE = 'tasks/task_off.html.twig';
    public const DETAIL_TEMPLATE = 'tasks/task_detail.html.twig';
    public const QUEUES_TEMPLATE = 'tasks/task_queues.html.twig';
    public const REPORT_TEMPLATE = 'tasks/task_report.html.twig';

    /** The most tasks a view lists; the page says so when more match. */
    public const LIMIT = 500;

    /** What a redirect tells the page about the change just posted. */
    public const NOTICES = ['created', 'created-warned', 'saved', 'saved-warned', 'conflict', 'not-allowed', 'not-found', 'invalid', 'bulk', 'busy'];

    /** The changes the Task queues page posts, which go back to that page. */
    private const QUEUE_PAGE_ACTIONS = ['queue_setup', 'source_setup', 'template_save'];

    /** The most tasks one bulk change takes. */
    public const BULK_MAX = 200;

    public function __construct(
        private TaskList $list,
        private TaskCommands $commands,
        private TaskQueueAdmin $queueAdmin,
        private TaskSourceQueries $sources,
        private TaskSettings $settings,
        private Environment $twig,
        private SessionInterface $session,
        private ClockInterface $clock,
        private TaskAccess $access,
        private LoggerInterface $logger,
        // Held by the task sweep while it runs; a change to what it reads waits for it.
        private TaskSettingsLock $settingsLock,
        // Administration > Config > Features > Disable Tasks (TaskFeature): off, every view says so.
        private bool $enabled = true,
        // Who may see a patient flag (its ACO), for a flag task's panel; none when not given.
        private ?FlagAccess $flagAccess = null,
        // May set up Patient Flags (admin/practice): only then are the practice's flag answers shown and saved here.
        private bool $managesFlags = false,
    ) {
    }

    /**
     * Shows the view asked for, or stores the change posted and goes back to the list.
     */
    public function dispatchAction(Request $request): Response
    {
        if (!$this->enabled) {
            return new Response($this->twig->render(self::OFF_TEMPLATE), Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        // An administrator without task access may still set up the queues, and nothing else here.
        $queuesOnly = !$this->access->any() && $this->access->manageQueues;
        $forQueues = $request->isMethod(Request::METHOD_POST)
            ? in_array($request->request->getString('action'), self::QUEUE_PAGE_ACTIONS, true)
            : $request->query->getString('view') === 'queues';
        if (!$this->access->any() && (!$queuesOnly || !$forQueues)) {
            return AccessDeniedHelper::createDeniedResponse('ACL check failed for patients/med and patients/notes: Tasks', xl('Tasks'));
        }
        $actor = $this->actor();
        if ($actor === null) {
            return AccessDeniedHelper::createDeniedResponse('Tasks: the signed-in user is not an active user', xl('Tasks'));
        }

        if ($request->isMethod(Request::METHOD_POST)) {
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $this->session)) {
                CsrfUtils::csrfNotVerified();
            }
            $back = TaskFilter::fromQuery($request->query)->toQuery();
            if ($request->request->getString('action') === 'bulk') {
                ['done' => $done, 'skipped' => $skipped, 'warned' => $warned] = $this->bulk($request->request, $actor);
                return new RedirectResponse(
                    'tasks.php?' . http_build_query($back + ['notice' => 'bulk', 'done' => $done, 'skipped' => $skipped, 'warned' => $warned]),
                    Response::HTTP_SEE_OTHER
                );
            }
            $notice = $this->change($request->request, $actor);
            // Back to the page the form was on.
            $query = in_array($request->request->getString('action'), self::QUEUE_PAGE_ACTIONS, true)
                ? ['view' => 'queues', 'notice' => $notice]
                : $back + ['notice' => $notice];
            return new RedirectResponse('tasks.php?' . http_build_query($query), Response::HTTP_SEE_OTHER);
        }

        if ($request->query->getString('view') === 'history') {
            return $this->history($request->query->getString('uuid'), $actor);
        }
        if ($request->query->getString('view') === 'detail') {
            return $this->detail($request, $actor);
        }
        if ($request->query->getString('view') === 'report') {
            return $this->report();
        }
        if ($request->query->getString('view') === 'queues') {
            return $this->queueSetup($request->query->getString('notice'));
        }
        return $this->show($request, $actor);
    }

    /**
     * Stores the change the form names, and says how it went as one of NOTICES. Access and the
     * CSRF token are already checked.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     */
    public function change(InputBag $post, TaskActor $actor): string
    {
        $uuid = $post->getString('uuid');
        $version = $post->getInt('version');
        $reason = $post->getString('reason');
        try {
            $outcome = match ($post->getString('action')) {
                'create' => $this->create($post, $actor),
                'act' => ($action = TaskAction::tryFrom($post->getString('act'))) === null
                    ? TaskWriteOutcome::NotAllowed
                    : $this->commands->act($uuid, $action, $actor, $this->access, $version, $reason),
                'assign' => $this->commands->assign(
                    $uuid,
                    self::positiveInt($post->getString('owner')),
                    self::optional($post->getString('queue')),
                    $actor,
                    $this->access,
                    $version,
                    $reason
                ),
                'schedule' => $this->commands->schedule(
                    $uuid,
                    TaskPriority::tryFrom($post->getString('priority')) ?? TaskPriority::Routine,
                    $this->dueDate($post->getString('due')),
                    TaskRecurrence::tryFrom($post->getString('recurrence')),
                    $actor,
                    $this->access,
                    $version
                ),
                'note' => $this->commands->note($uuid, $post->getString('text'), $actor, $this->access),
                'putback' => $this->commands->putBack($uuid, $actor, $this->access, $version),
                'return' => $this->commands->returnToRequester($uuid, $actor, $this->access, $version, $reason),
                // Snoozed until the start of the day chosen; an empty date wakes it.
                'snooze' => $this->commands->snooze($uuid, $this->day($post->getString('until'), 0, 0, 0), $actor, $this->access, $version, $reason),
                'describe' => $this->commands->describe($uuid, $post->getString('description'), $actor, $this->access, $version),
                'queues' => $this->setQueues($post, $actor),
                'seen', 'unseen' => $this->markSeen($uuid, $actor, $post->getString('action') === 'seen'),
                'queue_setup' => $this->saveQueueSetup($post),
                'source_setup' => $this->saveSourceSetup($post),
                'template_save' => $this->saveTemplate($post),
                'coverage' => $this->setCoverage($post, $actor),
                default => TaskWriteOutcome::NotAllowed,
            };
        } catch (\DomainException) {
            return 'invalid';
        } catch (TaskSettingsBusyException) {
            return 'busy';
        }
        if ($post->getString('action') === 'create' && $outcome->isSaved()) {
            return $outcome === TaskWriteOutcome::Done ? 'created' : 'created-warned';
        }
        // A change the user made to a task is one they have seen, even one they had marked as new: the
        // version they were shown. Their own change is never new to them, while a change someone else
        // makes straight after stays new. A change sent without a version (a note) only clears a
        // mark as new.
        if ($outcome->isSaved() && $uuid !== '' && !in_array($post->getString('action'), ['seen', 'unseen'], true)) {
            $this->acknowledge($uuid, $actor->userId, self::positiveInt($post->getString('version')) ?? 0);
        }
        return match ($outcome) {
            TaskWriteOutcome::Done => 'saved',
            TaskWriteOutcome::DoneListenerFailed => 'saved-warned',
            TaskWriteOutcome::Conflict => 'conflict',
            TaskWriteOutcome::NotAllowed => 'not-allowed',
            TaskWriteOutcome::NotFound => 'not-found',
        };
    }

    /**
     * Makes one change to each task checked on the list, each at the version the list showed, and
     * counts how many took it and how many didn't (changed meanwhile, or not one that change fits).
     * Of those that took it, warned counts the ones saved while something told about the change (an
     * add-on module, say) failed, so the list can say so. Access and the CSRF token are already checked.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     * @return array{done: int, skipped: int, warned: int}
     */
    public function bulk(InputBag $post, TaskActor $actor): array
    {
        $items = [];
        foreach ($post->all('tasks') as $item) {
            // Each is uuid:version, as the list showed it.
            if (is_string($item) && preg_match('/^([0-9a-f-]{36}):(\d{1,9})$/i', $item, $match) === 1) {
                $items[$match[1]] = (int)$match[2];
            }
        }
        // Past the limit, a checked task is left as it is and counted as skipped.
        $over = max(0, count($items) - self::BULK_MAX);
        $items = array_slice($items, 0, self::BULK_MAX, true);
        $reason = $post->getString('reason');
        try {
            $until = $this->day($post->getString('until'), 0, 0, 0);
        } catch (\DomainException) {
            return ['done' => 0, 'skipped' => count($items) + $over, 'warned' => 0];
        }
        $done = 0;
        $warned = 0;
        foreach ($items as $uuid => $version) {
            $uuid = (string)$uuid;
            try {
                $outcome = $this->bulkOne($post, $uuid, $version, $until, $reason, $actor);
            } catch (SqlQueryException $e) {
                // A write the database rolled back (a lock wait, say) leaves that task as it was; it is
                // counted as skipped and the batch goes on, so the totals still come back.
                $this->logger->warning('Tasks: a bulk change to a task was not saved', ['task' => $uuid, 'exception' => $e]);
                $outcome = TaskWriteOutcome::Conflict;
            }
            if ($outcome->isSaved()) {
                $done++;
                if ($outcome === TaskWriteOutcome::DoneListenerFailed) {
                    $warned++;
                }
                // A change the user made is one they've seen (the version the list showed); marking
                // read or new already wrote it.
                if (!in_array($post->getString('op'), ['seen', 'unseen'], true)) {
                    $this->acknowledge($uuid, $actor->userId, $version);
                }
            }
        }
        return ['done' => $done, 'skipped' => count($items) - $done + $over, 'warned' => $warned];
    }

    /**
     * One task's part of a bulk change, at the version the list showed.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     */
    private function bulkOne(InputBag $post, string $uuid, int $version, ?\DateTimeImmutable $until, string $reason, TaskActor $actor): TaskWriteOutcome
    {
        return match ($post->getString('op')) {
            'take' => $this->commands->act($uuid, TaskAction::Accept, $actor, $this->access, $version, null),
            'complete' => $this->commands->act($uuid, TaskAction::Complete, $actor, $this->access, $version, null),
            'putback' => $this->commands->putBack($uuid, $actor, $this->access, $version),
            'snooze' => $until === null ? TaskWriteOutcome::NotAllowed : $this->commands->snooze($uuid, $until, $actor, $this->access, $version, $reason),
            'assign' => $this->commands->assign(
                $uuid,
                self::positiveInt($post->getString('owner')),
                self::optional($post->getString('queue')),
                $actor,
                $this->access,
                $version,
                $reason
            ),
            'seen' => $this->markSeen($uuid, $actor, true, $version),
            'unseen' => $this->markSeen($uuid, $actor, false, $version),
            default => TaskWriteOutcome::NotAllowed,
        };
    }

    /**
     * The list the query string asks for. Access is already checked.
     */
    public function show(Request $request, TaskActor $actor): Response
    {
        $filter = TaskFilter::fromQuery($request->query);
        $now = $this->clock->now();
        $page = $this->list->tasks($filter, $actor, $this->access, $now, self::LIMIT);
        $notice = $request->query->getString('notice');
        // Only someone who sees patients' tasks learns whose the pid is.
        $patientName = $filter->patientId === null || !$this->access->patientTasks ? null : $this->list->patientName($filter->patientId);

        return new Response(
            $this->twig->render(self::TEMPLATE, [
                'filter' => $filter,
                'selfQuery' => http_build_query($filter->toQuery()),
                'rows' => $page->rows,
                'unread' => $page->unread,
                'queueCounts' => $this->list->queueCounts($this->access, $now),
                'coverage' => $this->settings->coverageOf($actor->userId),
                'covering' => $this->settings->coveringFor($actor->userId, $now),
                'templates' => $this->settings->templates(),
                'bulkDone' => self::positiveInt(self::queryText($request, 'done')) ?? 0,
                'bulkSkipped' => self::positiveInt(self::queryText($request, 'skipped')) ?? 0,
                'bulkWarned' => self::positiveInt(self::queryText($request, 'warned')) ?? 0,
                'total' => $page->total,
                'limit' => self::LIMIT,
                'counts' => $this->list->inboxCounts($actor, $this->access, $now),
                'queues' => $this->list->queues(),
                'myQueues' => $this->list->queuesOf($actor->userId),
                // Kept on save, and their waiting tasks stay in the inbox, so they are shown too.
                'retiredQueues' => $this->list->retiredQueuesOf($actor->userId),
                'owners' => $this->list->owners(),
                'actorUserId' => $actor->userId,
                'patientName' => $patientName,
                // The dashboard card's "New task" link opens the form ready to fill in.
                'openNew' => $request->query->getString('new') === '1',
                // A new task is for the patient the list is filtered to; without patient access, for none.
                'canPatientTasks' => $this->access->patient->adds(),
                'canOfficeTasks' => $this->access->office->adds(),
                'access' => $this->access,
                'canManageQueues' => $this->access->manageQueues,
                'now' => $now,
                'today' => $now->format('Y-m-d'),
                'tomorrow' => $now->modify('+1 day')->format('Y-m-d'),
                'notice' => in_array($notice, self::NOTICES, true) ? $notice : '',
                'csrfToken' => CsrfUtils::collectCsrfToken($this->session),
            ]),
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /**
     * A task's notes and changes, as the fragment the list opens under the task. Opening it is
     * seeing the task, so it is no longer new to the user.
     */
    public function history(string $uuid, TaskActor $actor): Response
    {
        // Read before the task, as detail() does, so a Mark as new landing meanwhile isn't cleared.
        $marks = $this->marksBefore($uuid, $actor->userId);
        $task = $this->list->task($uuid);
        if ($task === null || !$this->access->allows($task->patientId)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $html = $this->twig->render(self::HISTORY_TEMPLATE, ['task' => $task, 'entries' => $this->list->history($uuid)]);
        // Seen once it is ready to show, not before: a history that failed to load wasn't seen.
        return self::fragment($html, $marks !== null && $this->acknowledge($uuid, $actor->userId, $task->version, $marks));
    }

    /**
     * The panel the list opens under a task: its history and the forms that change it, posting back
     * to the list the request names. Opening it is seeing the task; a reload the list makes on its
     * own isn't.
     */
    public function detail(Request $request, TaskActor $actor): Response
    {
        $uuid = self::queryText($request, 'uuid');
        // Read before the task: a Mark as new that lands while this panel is made is a later mark,
        // which recording this view as seen mustn't clear.
        $marks = $this->marksBefore($uuid, $actor->userId);
        $task = $this->list->task($uuid);
        if ($task === null || !$this->access->allows($task->patientId)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $now = $this->clock->now();
        // A flag task's flag is read now, not copied into the task: a flag limited to some users
        // since is shown only to them.
        $flag = $task->source === null ? null : $this->sources->flagForTask($task->source);
        $flagHidden = $flag !== null && ($this->flagAccess === null || !$this->flagAccess->canSee($flag->acoSpec));
        $html = $this->twig->render(self::DETAIL_TEMPLATE, [
            'row' => $task,
            'flag' => $flagHidden ? null : $flag,
            'flagHidden' => $flagHidden,
            'entries' => $this->list->history($uuid),
            'selfQuery' => http_build_query(TaskFilter::fromQuery($request->query)->toQuery()),
            'owners' => $this->list->owners(),
            'queues' => $this->list->queues(),
            'access' => $this->access,
            'today' => $now->format('Y-m-d'),
            'tomorrow' => $now->modify('+1 day')->format('Y-m-d'),
            'csrfToken' => CsrfUtils::collectCsrfToken($this->session),
        ]);
        // Seen once it is ready to show, not before. A panel the list reloads on its own (peek=1)
        // isn't seen at all: the person hasn't looked; opening it marks it.
        $seen = self::queryText($request, 'peek') === '1'
            || ($marks !== null && $this->acknowledge($uuid, $actor->userId, $task->version, $marks));
        return self::fragment($html, $seen);
    }

    /**
     * A panel the list loads under a task. X-Task-Fragment tells it apart from the login page an
     * ended session sends instead; X-Task-Seen: 0 says opening it couldn't be recorded, or that the
     * task was marked new while it was being made, so the list keeps the task New.
     */
    private static function fragment(string $html, bool $seen): Response
    {
        $headers = ['Content-Type' => 'text/html; charset=utf-8', 'X-Task-Fragment' => '1'];
        if (!$seen) {
            $headers['X-Task-Seen'] = '0';
        }
        return new Response($html, Response::HTTP_OK, $headers);
    }

    /**
     * How each queue's work stands: open, waiting, overdue and how old, and what was done lately and
     * how fast, counting only the tasks this user may see.
     */
    public function report(): Response
    {
        return new Response(
            $this->twig->render(self::REPORT_TEMPLATE, [
                'figures' => $this->settings->queueFigures($this->access, $this->clock->now()),
                'days' => TaskSettings::REPORT_DAYS,
                'now' => $this->clock->now(),
            ]),
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /**
     * The queues as administrators set them up: who works each one and when its overdue tasks
     * escalate. Only for those who may manage queues.
     */
    public function queueSetup(string $notice): Response
    {
        if (!$this->access->manageQueues) {
            return AccessDeniedHelper::createDeniedResponse('ACL check failed for admin/users: Task queues', xl('Task queues'));
        }
        return new Response(
            $this->twig->render(self::QUEUES_TEMPLATE, [
                'setups' => $this->queueAdmin->queueSetups(),
                'sources' => $this->sources->sourceSetups(),
                'flagAnswers' => $this->managesFlags ? $this->sources->flagAnswerChoices() : [],
                'managesFlags' => $this->managesFlags,
                'maxLeadDays' => TaskSourceSetup::MAX_LEAD_DAYS,
                'templates' => $this->settings->templates(true),
                'priorities' => TaskPriority::cases(),
                'queues' => $this->list->queues(),
                'owners' => $this->list->owners(),
                'maxHours' => TaskQueueSetup::MAX_HOURS,
                // An administrator without task access came from the Admin menu: there's no list to go back to.
                'canSeeTasks' => $this->access->any(),
                'notice' => in_array($notice, self::NOTICES, true) ? $notice : '',
                'csrfToken' => CsrfUtils::collectCsrfToken($this->session),
            ]),
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /**
     * @param InputBag<covariant bool|float|int|string|null> $post
     * @throws \DomainException when the form doesn't make a task
     */
    private function create(InputBag $post, TaskActor $actor): TaskWriteOutcome
    {
        $patientId = self::positiveInt($post->getString('pid'));
        if (!$this->access->mayAdd($patientId)) {
            return TaskWriteOutcome::NotAllowed;
        }
        $owner = self::positiveInt($post->getString('owner'));
        $queue = self::optional($post->getString('queue'));
        return $this->commands->create(new NewTask(
            $post->getString('description'),
            $patientId,
            TaskPriority::tryFrom($post->getString('priority')) ?? TaskPriority::Routine,
            $this->dueDate($post->getString('due')),
            // Given to no one and no queue, a task is the creator's own.
            $owner ?? ($queue === null ? $actor->userId : null),
            $queue,
            recurrence: TaskRecurrence::tryFrom($post->getString('recurrence')),
        ), $actor)->outcome;
    }

    /**
     * How many times the user had marked the task new, read before a panel reads the task, or null
     * when it couldn't be read: the panel is still shown, but not recorded as seen, since recording
     * it without the count could clear a mark set meanwhile.
     */
    private function marksBefore(string $uuid, int $userId): ?int
    {
        try {
            return $this->list->seenMarks($uuid, $userId);
        } catch (SqlQueryException $e) {
            $this->logger->warning('Tasks: could not read whether a task was marked new', ['task' => $uuid, 'exception' => $e]);
            return null;
        }
    }

    /**
     * Notes that the user has seen a task, after a change they made or a panel they opened. A
     * failure here is logged, not passed on: the change is saved and the panel shown, so neither
     * is reported as failed, and a bulk change goes on to its other tasks. Returns whether it was recorded.
     */
    private function acknowledge(string $uuid, int $userId, int $version, ?int $marks = null): bool
    {
        try {
            // Still marked new when the person marked it so while this was being made.
            return $this->list->markSeen($uuid, $userId, $version, $marks);
        } catch (SqlQueryException $e) {
            $this->logger->warning('Tasks: a task could not be marked as seen', ['task' => $uuid, 'exception' => $e]);
            return false;
        }
    }

    /**
     * Marks a task the user may see as read at the version they saw, or as new again. A write that
     * fails (a lock wait, say) is a conflict to try again, so a batch goes on to the next task.
     */
    private function markSeen(string $uuid, TaskActor $actor, bool $seen, ?int $version = null): TaskWriteOutcome
    {
        $task = $this->list->task($uuid);
        if ($task === null || !$this->access->allows($task->patientId)) {
            return TaskWriteOutcome::NotFound;
        }
        try {
            if ($seen) {
                $this->list->markSeen($uuid, $actor->userId, $version);
            } elseif (!$this->list->markUnseen($uuid, $actor->userId, $version)) {
                // Marked new from a list showing an older version: someone changed it since, and the
                // user may have seen that change already, so it is left alone as every bulk change is.
                return TaskWriteOutcome::Conflict;
            }
        } catch (SqlQueryException $e) {
            $this->logger->warning('Tasks: a task could not be marked as read or new', ['task' => $uuid, 'exception' => $e]);
            return TaskWriteOutcome::Conflict;
        }
        return TaskWriteOutcome::Done;
    }

    /**
     * @param InputBag<covariant bool|float|int|string|null> $post
     */
    private function setQueues(InputBag $post, TaskActor $actor): TaskWriteOutcome
    {
        $queues = array_values(array_filter($post->all('queues'), is_string(...)));
        $this->list->setQueuesOf($actor->userId, $queues);
        return TaskWriteOutcome::Done;
    }

    /**
     * Stores a queue's members and escalation from the Task queues page.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     * @throws \DomainException for a queue, wait or escalation queue that can't be stored
     */
    private function saveQueueSetup(InputBag $post): TaskWriteOutcome
    {
        if (!$this->access->manageQueues) {
            return TaskWriteOutcome::NotAllowed;
        }
        $hours = trim($post->getString('escalate_after_hours'));
        if ($hours !== '' && !ctype_digit($hours)) {
            throw new \DomainException('A wait is a whole number of hours');
        }
        $members = [];
        foreach ($post->all('members') as $member) {
            if (is_string($member) && ($id = self::positiveInt($member)) !== null) {
                $members[] = $id;
            }
        }
        $setup = new TaskQueueSetup(
            $post->getString('queue'),
            '',
            $members,
            $hours === '' ? null : (int)$hours,
            self::optional($post->getString('escalate_to')),
        );
        $this->whileSweepWaits(fn() => $this->queueAdmin->saveQueueSetup($setup));
        return TaskWriteOutcome::Done;
    }

    /**
     * Sets who covers the user while they are away and from when to when, or ends it when no one is
     * chosen.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     * @throws \DomainException for days that aren't dates, or a coverage that can't be
     */
    private function setCoverage(InputBag $post, TaskActor $actor): TaskWriteOutcome
    {
        $coveredBy = self::positiveInt($post->getString('covered_by'));
        if ($coveredBy === null) {
            $this->settings->clearCoverage($actor->userId);
            return TaskWriteOutcome::Done;
        }
        $starts = $this->day($post->getString('starts_on'), 0, 0, 0);
        $ends = $this->day($post->getString('ends_on'), 0, 0, 0);
        if ($starts === null || $ends === null || $this->list->actor($coveredBy) === null) {
            throw new \DomainException('A coverage needs who covers, from when and until when');
        }
        $this->settings->setCoverage(new TaskCoverage($actor->userId, $coveredBy, $starts, $ends));
        return TaskWriteOutcome::Done;
    }

    /**
     * Adds or updates a ready-made task from the Task queues page.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     * @throws \DomainException for a template that can't be stored
     */
    private function saveTemplate(InputBag $post): TaskWriteOutcome
    {
        if (!$this->access->manageQueues) {
            return TaskWriteOutcome::NotAllowed;
        }
        $days = trim($post->getString('due_days'));
        if ($days !== '' && !ctype_digit($days)) {
            throw new \DomainException('Due in is a whole number of days');
        }
        $this->settings->saveTemplate(new TaskTemplate(
            self::positiveInt($post->getString('id')),
            trim($post->getString('title')),
            trim($post->getString('description')),
            TaskPriority::tryFrom($post->getString('priority')) ?? TaskPriority::Routine,
            self::optional($post->getString('queue')),
            $days === '' ? null : (int)$days,
            TaskRecurrence::tryFrom($post->getString('recurrence')),
            $post->getString('active', '1') === '1',
        ));
        return TaskWriteOutcome::Done;
    }

    /**
     * Turns a kind of automatic task on or off, and sets its queue, from the Task queues page; for
     * patient flags, also which answers open a task (for those who may set up Patient Flags) and how
     * many days ahead a lapsing one is renewed.
     *
     * @param InputBag<covariant bool|float|int|string|null> $post
     * @throws \DomainException for a queue that isn't an active one, or days ahead that aren't a whole number in range
     */
    private function saveSourceSetup(InputBag $post): TaskWriteOutcome
    {
        $kind = TaskSourceKind::tryFrom($post->getString('source'));
        if (!$this->access->manageQueues || $kind === null) {
            return TaskWriteOutcome::NotAllowed;
        }
        $leadDays = null;
        if ($kind === TaskSourceKind::PatientFlag) {
            $days = trim($post->getString('lead_days'));
            if ($days !== '' && !ctype_digit($days)) {
                throw new \DomainException('Days ahead to renew is a whole number of days');
            }
            $leadDays = $days === '' ? null : (int)$days;
        }
        // Without Patient Flags setup the answers weren't shown, so they're left as they are.
        $answers = null;
        if ($kind === TaskSourceKind::PatientFlag && $this->managesFlags) {
            $answers = [];
            foreach ($post->all('answers') as $answer) {
                if (is_string($answer) && ($id = self::positiveInt($answer)) !== null) {
                    $answers[] = $id;
                }
            }
        }
        $setup = new TaskSourceSetup($kind, $post->getBoolean('enabled'), self::optional($post->getString('queue')), $leadDays);
        // One save, under the settings lock: the setup and its answers together.
        $this->whileSweepWaits(fn() => $this->sources->saveSourceSetup($setup, $answers));
        return TaskWriteOutcome::Done;
    }

    /**
     * Saves a change to what the sweep reads while holding the settings lock, so a running sweep
     * finishes with the settings it began with and the next one starts with the change.
     *
     * @param callable(): void $save
     * @throws TaskSettingsBusyException when a sweep is still running after the wait; nothing is saved
     */
    private function whileSweepWaits(callable $save): void
    {
        if (!$this->settingsLock->acquire(TaskSettingsLock::SAVE_WAIT)) {
            throw new TaskSettingsBusyException('The task sweep is still running');
        }
        try {
            $save();
        } finally {
            $this->settingsLock->release();
        }
    }

    /**
     * A due date from the form's date field: due by the end of that day, in the server's time zone.
     *
     * @throws \DomainException for a date that isn't one
     */
    private function dueDate(string $value): ?\DateTimeImmutable
    {
        return $this->day($value, 23, 59, 59);
    }

    /**
     * A day from a form's date field at the time given, in the server's time zone; null when blank.
     *
     * @throws \DomainException for a date that isn't one, or one a datetime column can't hold
     */
    private function day(string $value, int $hour, int $minute, int $second): ?\DateTimeImmutable
    {
        // PHP's date parsing throws a ValueError on a NUL byte rather than failing. Checked before
        // blank, since trim() takes NUL bytes off: "\0" would otherwise read as no date at all.
        if (str_contains($value, "\0")) {
            throw new \DomainException('A date is a date, as YYYY-MM-DD');
        }
        if (trim($value) === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), $this->clock->now()->getTimezone());
        if ($date === false || $date->format('Y-m-d') !== trim($value)) {
            throw new \DomainException('A date is a date, as YYYY-MM-DD');
        }
        // Any date the forms take (due, snooze) is stored as a datetime, which holds 1000 to 9999.
        if (!NewTask::storable($date)) {
            throw new \DomainException('A date is between the years 1000 and 9999');
        }
        return $date->setTime($hour, $minute, $second);
    }

    /** The signed-in user, from the session. */
    private function actor(): ?TaskActor
    {
        $userId = $this->session->get('authUserID');
        $userId = is_int($userId) || (is_string($userId) && ctype_digit($userId)) ? (int)$userId : 0;
        return $userId > 0 ? $this->list->actor($userId) : null;
    }

    /** A query parameter as text, or '' when it is missing or not text (InputBag's getters throw on an array). */
    private static function queryText(Request $request, string $key): string
    {
        $value = $request->query->all()[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /** A form value as a positive id, or null when it is not one. */
    private static function positiveInt(string $value): ?int
    {
        return ctype_digit($value) && (int)$value > 0 ? (int)$value : null;
    }

    /** A form value trimmed, or null when it is blank. */
    private static function optional(string $value): ?string
    {
        return trim($value) === '' ? null : trim($value);
    }
}
