<?php

/**
 * The task list against the database: whose tasks each view shows, the queues a user works, the
 * history every update keeps, and the badge's counts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Task;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\TaskService;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskAccessLevel;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskAutoReason;
use OpenEMR\Task\TaskCoverage;
use OpenEMR\Task\TaskDueFilter;
use OpenEMR\Task\TaskEscalation;
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskQueueFigures;
use OpenEMR\Task\TaskQueueSetup;
use OpenEMR\Task\TaskRecurrence;
use OpenEMR\Task\TaskRepository;
use OpenEMR\Task\TaskScope;
use OpenEMR\Task\TaskSort;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskStatusFilter;
use OpenEMR\Task\TaskTemplate;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskRepositoryTest extends TestCase
{
    /** A queue only these tests use, so tasks other tests leave behind don't count. */
    private const QUEUE = 'test_task_repo';

    private FixtureManager $fixtures;

    private TaskRepository $repository;

    private TaskService $service;

    private int $pid;

    private TaskActor $admin;

    /** A second user: the one tasks are handed to. */
    private int $otherUserId;

    /** @var list<string> */
    private array $tasks = [];

    /** @var list<string> the queues the admin worked before the test, put back after */
    private array $adminQueues = [];

    private \DateTimeImmutable $now;

    /** A referral (a transactions row) a test made, removed after. */
    private ?string $referralUuid = null;

    /** The patient fixtures, a test queue, a second user, and the admin as a task actor with their queues as stored. */
    protected function setUp(): void
    {
        $this->fixtures = new FixtureManager();
        $this->fixtures->installPatientFixtures();
        $fixture = $this->fixtures->getPatientFixtures()[0];
        self::assertIsArray($fixture);
        $pid = QueryUtils::fetchSingleValue('SELECT pid FROM patient_data WHERE pubpid = ?', 'pid', [$fixture['pubpid']]);
        self::assertIsNumeric($pid);
        $this->pid = (int)$pid;

        QueryUtils::sqlStatementThrowException(
            "INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('task_queue', ?, 'Test queue', 99, 1)",
            [self::QUEUE]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO users (username, fname, lname, active, authorized) VALUES ('task-repo-test', 'Nora', 'Nurse', 1, 1)"
        );
        $other = QueryUtils::fetchSingleValue("SELECT id FROM users WHERE username = 'task-repo-test'", 'id');
        self::assertIsNumeric($other);
        $this->otherUserId = (int)$other;

        $this->repository = new TaskRepository();
        $this->service = new TaskService();
        $admin = $this->repository->actor(1);
        self::assertNotNull($admin, 'the admin user is a task actor, given a uuid if needed');
        // Their queues first: teardown restores them only once $admin is set, so a failed read here
        // can't leave the admin with none.
        // Read as stored, retired queues too, since teardown writes them back as they were.
        $this->adminQueues = [];
        foreach (QueryUtils::fetchRecords('SELECT queue FROM task_queue_member WHERE user_id = ?', [$admin->userId]) as $record) {
            self::assertIsString($record['queue'] ?? null);
            $this->adminQueues[] = $record['queue'];
        }
        $this->admin = $admin;
        $this->now = new \DateTimeImmutable();
    }

    /** Removes the tasks, their notes, the test queue and user, and the patient fixtures; puts back the admin's queues. */
    protected function tearDown(): void
    {
        foreach ($this->tasks as $uuid) {
            $bytes = UuidRegistry::uuidToBytes($uuid);
            QueryUtils::sqlStatementThrowException('DELETE n FROM task_note AS n JOIN task AS t ON t.id = n.task_id WHERE t.uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE s FROM task_seen AS s JOIN task AS t ON t.id = s.task_id WHERE t.uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE FROM task WHERE uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'task' AND uuid = ?", [$bytes]);
        }
        if ($this->referralUuid !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM transactions WHERE uuid = ?', [UuidRegistry::uuidToBytes($this->referralUuid)]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_member WHERE queue = ?', [self::QUEUE]);
        // setQueuesOf() replaces all of a user's queues; the admin gets back what they had, once
        // setUp() got far enough to save them. The rest of the cleanup runs either way.
        if (isset($this->admin)) {
            QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_member WHERE user_id = ?', [$this->admin->userId]);
            foreach ($this->adminQueues as $queue) {
                QueryUtils::sqlStatementThrowException('INSERT INTO task_queue_member (queue, user_id) VALUES (?, ?)', [$queue, $this->admin->userId]);
            }
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_setting WHERE queue = ?', [self::QUEUE]);
        QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", [self::QUEUE]);
        // actor() gave the test user a uuid; its registry row goes with it.
        QueryUtils::sqlStatementThrowException(
            "DELETE r FROM uuid_registry AS r JOIN users AS u ON u.uuid = r.uuid WHERE r.table_name = 'users' AND u.username = 'task-repo-test'"
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM users WHERE username = 'task-repo-test'");
        $this->fixtures->removePatientFixtures();
    }

    /**
     * A task in the test queue.
     *
     * @param array<string, ?string> $fields
     */
    private function task(array $fields = [], ?int $pid = null): string
    {
        $uuid = $this->service->insert($fields + [
            'status' => 'requested',
            'intent' => 'order',
            'priority' => 'routine',
            'description' => 'Test task',
            'queue' => self::QUEUE,
        ], $pid ?? $this->pid, $this->admin->userId);
        $this->tasks[] = $uuid;
        return $uuid;
    }

    /** The stored series day of a task (task.recurrence_day), or null for none. */
    private function seriesDay(string $uuid): ?int
    {
        $day = QueryUtils::fetchSingleValue('SELECT recurrence_day FROM task WHERE uuid = ?', 'recurrence_day', [UuidRegistry::uuidToBytes($uuid)]);
        return is_numeric($day) ? (int)$day : null;
    }

    /**
     * The uuids of the test queue's tasks a filter shows the admin.
     *
     * @return list<string>
     */
    private function shown(TaskFilter $filter, ?TaskAccess $access = null): array
    {
        // No page limit to speak of: a test database with many tasks of its own must not push the
        // fixtures off the page before they are picked out.
        $page = $this->repository->tasks($filter, $this->admin, $access ?? TaskAccess::everything(), $this->now, 1_000_000);
        return array_values(array_filter(
            array_map(static fn($row): string => $row->uuid, $page->rows),
            fn(string $uuid): bool => in_array($uuid, $this->tasks, true)
        ));
    }

    /** A snoozed task is out of the inbox and Mine until its time, and listed under Snoozed; its requester is a user here. */
    #[Test]
    public function aSnoozedTaskWaitsUnderSnoozedUntilItsTime(): void
    {
        $mine = ['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid, 'requester_type' => 'Practitioner', 'requester_uuid' => $this->admin->uuid];
        $awake = $this->task($mine);
        $snoozed = $this->task($mine + ['snoozed_until' => $this->now->modify('+2 days')->format('Y-m-d H:i:s')]);
        $woken = $this->task($mine + ['snoozed_until' => $this->now->modify('-1 hour')->format('Y-m-d H:i:s')]);

        self::assertEqualsCanonicalizing([$awake, $woken], $this->shown(new TaskFilter()));
        self::assertEqualsCanonicalizing([$awake, $woken], $this->shown(new TaskFilter(TaskScope::Mine)));
        self::assertSame([$snoozed], $this->shown(new TaskFilter(TaskScope::Snoozed)));
        self::assertEqualsCanonicalizing([$awake, $snoozed, $woken], $this->shown(new TaskFilter(TaskScope::All, queue: self::QUEUE)));
        $task = $this->repository->task($snoozed);
        self::assertNotNull($task);
        self::assertTrue($task->isSnoozed($this->now));
        self::assertSame($this->admin->userId, $task->requesterUserId);
    }

    /** New to the user: what someone else made or changed since they saw it, or what they marked; not their own changes. */
    #[Test]
    public function aTaskIsNewUntilSeenAndAgainWhenSomeoneElseChangesIt(): void
    {
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        $mine = ['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid];
        $fromNora = $this->service->insert($mine + ['status' => 'requested', 'intent' => 'order', 'description' => 'From Nora', 'queue' => self::QUEUE], $this->pid, $this->otherUserId);
        $this->tasks[] = $fromNora;
        $ownTask = $this->task($mine);
        $unread = fn(): array => $this->repository->tasks(new TaskFilter(TaskScope::All, queue: self::QUEUE), $this->admin, TaskAccess::everything(), $this->now, 100)->unread;

        self::assertSame([$fromNora], $unread(), 'what someone else made is new; your own is not');
        self::assertSame([$fromNora], $this->shown(new TaskFilter(TaskScope::All, queue: self::QUEUE, onlyNew: true)));
        $this->repository->markSeen($fromNora, $this->admin->userId);
        self::assertSame([], $unread());
        self::assertTrue($this->service->update($fromNora, ['priority' => 'urgent'], $this->otherUserId));
        self::assertSame([$fromNora], $unread(), 'changed by someone else since');
        $this->repository->markSeen($fromNora, $this->admin->userId);
        $this->repository->markUnseen($ownTask, $this->admin->userId);
        self::assertSame([$ownTask], $unread(), 'marked as new');
        self::assertGreaterThanOrEqual(1, $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['new']);
    }

    /**
     * Marked new at the version the list showed, checked in the write: a task changed since, whose
     * change the user has already seen, keeps that read mark and isn't counted as marked.
     */
    #[Test]
    public function markingNewAtAVersionLeavesATaskChangedSinceAlone(): void
    {
        $uuid = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $unread = fn(): array => $this->repository->tasks(new TaskFilter(TaskScope::All, queue: self::QUEUE), $this->admin, TaskAccess::everything(), $this->now, 100)->unread;
        // Version 2 by someone else, and the user has read it.
        self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], $this->otherUserId));
        $this->repository->markSeen($uuid, $this->admin->userId);
        self::assertSame([], $unread());

        self::assertFalse($this->repository->markUnseen($uuid, $this->admin->userId, 1), 'shown at version 1');
        self::assertSame([], $unread(), 'the read mark on version 2 is kept');
        self::assertTrue($this->repository->markUnseen($uuid, $this->admin->userId, 2), 'shown at version 2');
        self::assertSame([$uuid], $unread());
        self::assertTrue($this->repository->markUnseen($uuid, $this->admin->userId, 2), 'already new at version 2');
    }

    /** Seen at the version shown, never lowered by a late write; a change OpenEMR made is new even to the task's creator. */
    #[Test]
    public function theVersionSeenIsTheOneShownAndOpenEMRsChangesAreNew(): void
    {
        $uuid = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $unread = fn(): array => $this->repository->tasks(new TaskFilter(TaskScope::All, queue: self::QUEUE), $this->admin, TaskAccess::everything(), $this->now, 100)->unread;
        self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], $this->otherUserId));
        self::assertSame([$uuid], $unread());
        $this->repository->markSeen($uuid, $this->admin->userId, 1);
        self::assertSame([$uuid], $unread(), 'seen at version 1, before Nora changed it');
        $this->repository->markSeen($uuid, $this->admin->userId, 2);
        $this->repository->markSeen($uuid, $this->admin->userId, 1);
        self::assertSame([], $unread(), 'a late write does not lower what was seen');

        self::assertTrue($this->service->update($uuid, ['priority' => 'stat'], null, null, null, null, 'openemr:escalated'));
        self::assertSame([$uuid], $unread(), "OpenEMR's change is new to the creator too");
    }

    /** A rewritten description keeps the whole earlier wording in its history, past old_value's 255 characters. */
    #[Test]
    public function theWholeEarlierDescriptionIsKept(): void
    {
        $long = str_repeat('a', 300) . ' the end';
        $uuid = $this->task(['description' => $long]);
        self::assertTrue($this->service->update($uuid, ['description' => 'Shorter'], $this->admin->userId));

        $history = $this->repository->history($uuid);
        $entry = array_values(array_filter($history, static fn($e): bool => $e->kind === 'description'))[0] ?? null;
        self::assertNotNull($entry);
        self::assertSame($long, $entry->text);
    }

    /** A task the user asked for that someone else closed is an update to them until they see it. */
    #[Test]
    public function aTaskYouAskedForThatSomeoneClosedIsAnUpdate(): void
    {
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        $before = $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates'];
        $asked = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $other->uuid, 'requester_type' => 'Practitioner', 'requester_uuid' => $this->admin->uuid]);
        self::assertSame($before, $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates'], 'still open');
        self::assertTrue($this->service->update($asked, ['status' => 'completed'], $this->otherUserId));
        self::assertSame($before + 1, $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates']);
        self::assertContains($asked, $this->shown(TaskRepository::updatesFilter()), 'the link lists what the count counts');
        $this->repository->markSeen($asked, $this->admin->userId);
        self::assertSame($before, $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates']);
    }

    /**
     * An update that moves a monthly series' due date to another day without giving a series day
     * (as the API does) takes the new date's day, as a move on the task list does: moved from
     * January 30 to April 30, the series is on the 30th, so the next copy is due May 30, not May 31.
     * One that keeps the day, or changes only something else, keeps it; one that gives a day sets
     * it; a series that doesn't repeat by months stores none.
     */
    #[Test]
    public function movingASeriesDueDateTakesTheNewDay(): void
    {
        $uuid = $this->task(['due_date' => '2027-01-30 23:59:59', 'recurrence' => 'monthly', 'recurrence_day' => '30']);
        self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], $this->otherUserId));
        self::assertSame(30, $this->seriesDay($uuid), 'nothing about the date changed');
        self::assertTrue($this->service->update($uuid, ['due_date' => '2027-01-30 17:00:00'], $this->otherUserId));
        self::assertSame(30, $this->seriesDay($uuid), 'the same day at another time');

        self::assertTrue($this->service->update($uuid, ['due_date' => '2027-04-15 23:59:59'], $this->otherUserId));
        self::assertSame(15, $this->seriesDay($uuid), 'moved to another day: its day');
        self::assertTrue($this->service->update($uuid, ['due_date' => '2027-04-30 23:59:59'], $this->otherUserId));
        self::assertSame(30, $this->seriesDay($uuid), 'moved to a month\'s last day: that day, not month-end');
        self::assertSame(
            '2027-05-30',
            TaskRecurrence::Monthly->nextDue(new \DateTimeImmutable('2027-04-30 23:59:59'), new \DateTimeImmutable('2027-04-30 09:00:00'), $this->seriesDay($uuid))->format('Y-m-d')
        );

        self::assertTrue($this->service->update($uuid, ['due_date' => '2027-03-15 23:59:59', 'recurrence_day' => '15'], $this->otherUserId));
        self::assertSame(15, $this->seriesDay($uuid), 'a day given is kept');

        self::assertTrue($this->service->update($uuid, ['due_date' => '2027-03-20 23:59:59', 'recurrence' => 'weekly'], $this->otherUserId));
        self::assertNull($this->seriesDay($uuid), 'made weekly in the same change: no day');
        self::assertTrue($this->service->update($uuid, ['due_date' => '2027-03-21 23:59:59'], $this->otherUserId));
        self::assertNull($this->seriesDay($uuid), 'a weekly series stores none');
    }

    /** A task's closing is its latest status change, with who made it; a task never changed has none. */
    #[Test]
    public function aTasksClosingIsItsLatestStatusChange(): void
    {
        $uuid = $this->task(['due_date' => '2027-01-30 23:59:59']);
        self::assertNull($this->repository->closing($uuid));
        self::assertNull($this->repository->closing('not-a-uuid'));

        self::assertTrue($this->service->update($uuid, ['status' => 'in-progress'], $this->admin->userId));
        self::assertTrue($this->service->update($uuid, ['status' => 'completed'], $this->otherUserId));
        self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], $this->admin->userId));

        $closing = $this->repository->closing($uuid);
        self::assertSame($this->otherUserId, $closing?->byUserId, 'who closed it, not who changed it last');
    }

    /**
     * Updates and New go by what each note or change made (task_note.revision): a note added after
     * the requester saw the closing makes the task New but doesn't bring the closing back into
     * Updates; the requester's own note doesn't take an unseen closing out of Updates; and a note
     * added after someone else's change doesn't hide that change's New mark.
     */
    #[Test]
    public function aNoteAfterAClosingOrChangeDoesNotMoveItInOrOutOfUpdatesOrNew(): void
    {
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        $updates = fn(): int => $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates'];
        $isNew = fn(string $uuid): bool => in_array($uuid, $this->repository->tasks(new TaskFilter(TaskScope::Requested, TaskStatusFilter::All), $this->admin, TaskAccess::everything(), $this->now, 1000000)->unread, true);
        $before = $updates();
        $asked = ['owner_type' => 'Practitioner', 'owner_uuid' => $other->uuid, 'requester_type' => 'Practitioner', 'requester_uuid' => $this->admin->uuid];

        // Seen closed, then someone else adds a note: New, but not an update again.
        $seenClosed = $this->task($asked);
        self::assertTrue($this->service->update($seenClosed, ['status' => 'completed'], $this->otherUserId));
        $this->repository->markSeen($seenClosed, $this->admin->userId);
        $this->service->addNote($seenClosed, 'Faxed the copy too', $this->otherUserId);
        self::assertTrue($isNew($seenClosed), 'the note is new');
        self::assertSame($before, $updates(), 'the closing was seen');
        self::assertNotContains($seenClosed, $this->shown(TaskRepository::updatesFilter()));

        // Closed by someone else, then the requester adds a note before looking: still an update, still New.
        $unseenClosed = $this->task($asked);
        self::assertTrue($this->service->update($unseenClosed, ['status' => 'completed'], $this->otherUserId));
        $this->service->addNote($unseenClosed, 'Any word on this?', $this->admin->userId);
        self::assertSame($before + 1, $updates(), 'their own note does not hide the closing');
        self::assertContains($unseenClosed, $this->shown(TaskRepository::updatesFilter()));
        self::assertTrue($isNew($unseenClosed));

        // Changed by someone else, then the requester adds a note: the change stays New until seen.
        $changed = $this->task($asked);
        $this->repository->markSeen($changed, $this->admin->userId);
        self::assertTrue($this->service->update($changed, ['priority' => 'urgent'], $this->otherUserId));
        $this->service->addNote($changed, 'Thanks', $this->admin->userId);
        self::assertTrue($isNew($changed), 'their note does not hide the change');
        $this->repository->markSeen($changed, $this->admin->userId);
        self::assertFalse($isNew($changed));
        self::assertSame($before + 1, $updates());
    }

    /**
     * A view that read the marks before a Mark as new landed doesn't clear it when it records the
     * task seen; one that read them after does.
     */
    #[Test]
    public function aViewBegunBeforeAMarkAsNewDoesNotClearIt(): void
    {
        $uuid = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $unread = fn(): array => $this->repository->tasks(new TaskFilter(TaskScope::All, queue: self::QUEUE), $this->admin, TaskAccess::everything(), $this->now, 100)->unread;
        self::assertSame(0, $this->repository->seenMarks($uuid, $this->admin->userId));

        $marksAtViewStart = $this->repository->seenMarks($uuid, $this->admin->userId);
        $this->repository->markUnseen($uuid, $this->admin->userId);
        self::assertFalse($this->repository->markSeen($uuid, $this->admin->userId, 1, $marksAtViewStart), 'reported as still new');
        self::assertSame([$uuid], $unread(), 'the view began before the mark');

        self::assertTrue($this->repository->markSeen($uuid, $this->admin->userId, 1, $this->repository->seenMarks($uuid, $this->admin->userId)));
        self::assertSame([], $unread(), 'a view begun after it clears it');
        self::assertSame(1, $this->repository->seenMarks($uuid, $this->admin->userId));
    }

    /**
     * Marking a task new keeps what the user had seen of it, so clearing the mark without a
     * version (a note sent with none) doesn't make its earlier history new again.
     */
    #[Test]
    public function clearingAMarkAsNewKeepsWhatWasSeen(): void
    {
        $uuid = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], $this->otherUserId));
        $this->service->addNote($uuid, 'Called the lab', $this->otherUserId);
        $unread = fn(): array => $this->repository->tasks(new TaskFilter(TaskScope::All, queue: self::QUEUE), $this->admin, TaskAccess::everything(), $this->now, 100)->unread;
        $this->repository->markSeen($uuid, $this->admin->userId);
        self::assertSame([], $unread());

        $this->repository->markUnseen($uuid, $this->admin->userId);
        self::assertSame([$uuid], $unread());
        self::assertTrue($this->repository->markSeen($uuid, $this->admin->userId, 0));
        self::assertSame([], $unread(), 'the change and note seen before the mark stay seen');
    }

    /**
     * An update is timed by the task's closing, not its last change: a task closed three weeks ago
     * and changed since is neither counted nor listed as one.
     */
    #[Test]
    public function aTaskClosedLongAgoIsNoUpdateThoughChangedSince(): void
    {
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        $before = $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates'];
        $asked = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $other->uuid, 'requester_type' => 'Practitioner', 'requester_uuid' => $this->admin->uuid]);
        self::assertTrue($this->service->update($asked, ['status' => 'completed'], $this->otherUserId));
        QueryUtils::sqlStatementThrowException(
            "UPDATE task_note SET created = ? WHERE kind = 'status' AND task_id = (SELECT id FROM task WHERE uuid = ?)",
            [$this->now->modify('-21 days')->format('Y-m-d H:i:s'), UuidRegistry::uuidToBytes($asked)]
        );

        self::assertSame($before, $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now)['updates']);
        self::assertNotContains($asked, $this->shown(TaskRepository::updatesFilter()));
    }

    /** Search finds words in what a task asks for or in its patient's name, taking % and _ literally; sorts order the list. */
    #[Test]
    public function aSearchFindsTasksAndASortOrdersThem(): void
    {
        // Each sort gives its own order: priority call, supplies, mri; due mri, supplies, call;
        // created (newest first) supplies, mri, call.
        $at = fn(string $modify): string => $this->now->modify($modify)->format('Y-m-d H:i:s');
        $mri = $this->task(['description' => 'Fax the MRI report to 100% of payers', 'due_date' => $at('+1 day'), 'authored_on' => $at('-2 days')]);
        $call = $this->task(['description' => 'Call about refill', 'priority' => 'stat', 'due_date' => $at('+5 days'), 'authored_on' => $at('-3 days')]);
        $supplies = $this->task(['description' => 'Order supplies', 'priority' => 'urgent', 'due_date' => $at('+3 days'), 'authored_on' => $at('-1 day')]);
        $patient = QueryUtils::fetchSingleValue('SELECT lname FROM patient_data WHERE pid = ?', 'lname', [$this->pid]);
        self::assertIsString($patient);
        $all = static fn(?string $q, TaskSort $sort = TaskSort::Priority): TaskFilter => new TaskFilter(TaskScope::All, queue: self::QUEUE, search: $q, sort: $sort);

        self::assertSame([$mri], $this->shown($all('mri report')));
        self::assertSame([$mri], $this->shown($all("mri\u{00A0}report")), 'a pasted non-breaking space separates words too');
        self::assertSame([$mri], $this->shown($all('100%')));
        self::assertSame([], $this->shown($all('1_0')), 'an underscore is not a wildcard');
        self::assertEqualsCanonicalizing([$mri, $call, $supplies], $this->shown($all($patient)), "the patient's name");
        self::assertSame([$call, $supplies, $mri], $this->shown($all(null)), 'stat first');
        self::assertSame([$mri, $supplies, $call], $this->shown($all(null, TaskSort::Due)), 'soonest due first');
        self::assertSame([$supplies, $mri, $call], $this->shown($all(null, TaskSort::Created)), 'newest first');
        // A percent sign is matched as itself: "100 doses" has 100 but no %, so it isn't found.
        $this->task(['description' => 'Give 100 doses']);
        self::assertSame([$mri], $this->shown($all('100%')), 'a percent sign is not a wildcard');
    }

    /** A queue's count is its open tasks no one has taken that are awake, with the overdue ones counted apart. */
    #[Test]
    public function eachQueueCountsItsWaitingAndOverdueTasks(): void
    {
        $before = $this->repository->queueCounts(TaskAccess::everything(), $this->now)[self::QUEUE] ?? ['waiting' => 0, 'overdue' => 0];
        $this->task(['due_date' => $this->now->modify('-1 day')->format('Y-m-d H:i:s')]);
        $this->task();
        $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $this->task(['snoozed_until' => $this->now->modify('+1 day')->format('Y-m-d H:i:s')]);
        $this->task(['status' => 'completed']);

        self::assertSame(
            ['waiting' => $before['waiting'] + 2, 'overdue' => $before['overdue'] + 1],
            $this->repository->queueCounts(TaskAccess::everything(), $this->now)[self::QUEUE]
        );
        $officeOnly = new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change);
        self::assertArrayNotHasKey(self::QUEUE, $this->repository->queueCounts($officeOnly, $this->now), "a patient's tasks need patient access");
    }

    /** While Nora is away and the admin covers, her tasks and her queues' waiting tasks are in the admin's inbox. */
    #[Test]
    public function aCoveringUsersInboxHoldsTheAwayUsersWork(): void
    {
        $nora = $this->repository->actor($this->otherUserId);
        self::assertNotNull($nora);
        $norasOwn = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $nora->uuid]);
        $other = self::QUEUE . '_away';
        // The cleanup removes only what this test made, so an insert that fails partway, or a row
        // that was there before, is neither left behind nor taken away.
        $madeQueue = false;
        $madeMember = false;
        try {
            QueryUtils::sqlStatementThrowException("INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('task_queue', ?, 'Away queue', 99, 1)", [$other]);
            $madeQueue = true;
            QueryUtils::sqlStatementThrowException('INSERT INTO task_queue_member (queue, user_id) VALUES (?, ?)', [$other, $this->otherUserId]);
            $madeMember = true;
            $norasQueue = $this->task(['queue' => $other]);
            // shown() reads every page, so tasks the admin already had can't push these off one.
            $inbox = fn(): array => array_values(array_intersect($this->shown(new TaskFilter()), [$norasOwn, $norasQueue]));
            self::assertSame([], $inbox(), 'not covering');

            $today = new \DateTimeImmutable($this->now->format('Y-m-d'));
            $this->repository->setCoverage(new TaskCoverage($this->otherUserId, $this->admin->userId, $today, $today->modify('+2 days')));
            self::assertEqualsCanonicalizing([$norasOwn, $norasQueue], $inbox());
            $covering = $this->repository->coveringFor($this->admin->userId, $this->now);
            self::assertCount(1, $covering);
            self::assertSame('Nora Nurse', $covering[0]->userName);
            self::assertSame($this->admin->userId, $this->repository->coverageOf($this->otherUserId)?->coveredBy);

            $this->repository->setCoverage(new TaskCoverage($this->otherUserId, $this->admin->userId, $today->modify('+1 day'), $today->modify('+2 days')));
            self::assertSame([], $inbox(), 'not yet');
            $this->repository->clearCoverage($this->otherUserId);
            self::assertNull($this->repository->coverageOf($this->otherUserId));
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM task_coverage WHERE user_id = ?', [$this->otherUserId]);
            if ($madeMember) {
                QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_member WHERE queue = ? AND user_id = ?', [$other, $this->otherUserId]);
            }
            if ($madeQueue) {
                QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", [$other]);
            }
        }
    }

    /** A template is stored with its queue as Lists has it, offered until retired, and refused for a queue that isn't one. */
    #[Test]
    public function templatesAreStoredOfferedAndRetired(): void
    {
        $title = 'Test template ' . bin2hex(random_bytes(3));
        try {
            $this->repository->saveTemplate(new TaskTemplate(null, $title, 'Call with results', TaskPriority::Urgent, mb_strtoupper(self::QUEUE), 2, TaskRecurrence::Weekly));
            $mine = array_values(array_filter($this->repository->templates(), static fn(TaskTemplate $t): bool => $t->title === $title));
            self::assertCount(1, $mine);
            self::assertSame([self::QUEUE, 2, 'urgent', 'weekly'], [$mine[0]->queue, $mine[0]->dueDays, $mine[0]->priority->value, $mine[0]->recurrence?->value]);

            $this->repository->saveTemplate(new TaskTemplate($mine[0]->id, $title, 'Call with results', active: false));
            self::assertSame([], array_values(array_filter($this->repository->templates(), static fn(TaskTemplate $t): bool => $t->title === $title)));
            self::assertCount(1, array_filter($this->repository->templates(true), static fn(TaskTemplate $t): bool => $t->title === $title));

            // An id that names no template is refused rather than reported saved.
            $missing = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) + 1000 AS id FROM task_template', 'id');
            self::assertIsNumeric($missing);
            $missing = intval($missing);
            try {
                $this->repository->saveTemplate(new TaskTemplate($missing, $title . ' 3', 'Call'));
                self::fail('an id that names no template is refused');
            } catch (\DomainException) {
                self::assertSame([], array_filter($this->repository->templates(true), static fn(TaskTemplate $t): bool => $t->title === $title . ' 3'));
            }

            $this->expectException(\DomainException::class);
            $this->repository->saveTemplate(new TaskTemplate(null, $title . ' 2', 'Call', queue: 'no_such_queue'));
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM task_template WHERE title LIKE ?', [$title . '%']);
        }
    }

    /**
     * A queue in a task's history, stored under a spelling the database counts as the queue's (other
     * case, or accents where the collation ignores them), shows the queue's title; a deleted one, its id.
     */
    #[Test]
    public function historyShowsAQueueByTheDatabasesComparison(): void
    {
        $uuid = $this->task();
        $id = QueryUtils::fetchSingleValue('SELECT id FROM task WHERE uuid = ?', 'id', [UuidRegistry::uuidToBytes($uuid)]);
        self::assertIsNumeric($id);
        $spelled = str_replace('E', 'É', mb_strtoupper(self::QUEUE));
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO task_note (task_id, kind, old_value, new_value) VALUES (?, 'queue', ?, ?)",
            [$id, 'deleted_queue_x', $spelled]
        );
        // With a trailing space too, which a PAD SPACE collation's = ignores (as the list's join does).
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO task_note (task_id, kind, old_value, new_value) VALUES (?, 'queue', NULL, ?)",
            [$id, self::QUEUE . ' ']
        );
        $padded = QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", 'n', [self::QUEUE . ' ']);
        $same = QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", 'n', [$spelled]);
        $entry = array_values(array_filter($this->repository->history($uuid), static fn($e): bool => $e->kind === 'queue'))[0] ?? null;
        self::assertNotNull($entry);
        self::assertSame('deleted_queue_x', $entry->oldValue, 'a deleted queue shows its id');
        self::assertSame(in_array($same, [1, '1'], true) ? 'Test queue' : $spelled, $entry->newValue);
        $entries = array_values(array_filter($this->repository->history($uuid), static fn($e): bool => $e->kind === 'queue'));
        self::assertSame(in_array($padded, [1, '1'], true) ? 'Test queue' : self::QUEUE . ' ', $entries[1]->newValue ?? null, 'as the database compares it');
    }

    /** The report counts a queue's open, waiting and overdue work, and its work done lately. */
    #[Test]
    public function theReportCountsEachQueuesWork(): void
    {
        $figure = fn(): ?TaskQueueFigures => array_values(array_filter(
            $this->repository->queueFigures(TaskAccess::everything(), $this->now),
            static fn(TaskQueueFigures $f): bool => $f->queue === self::QUEUE
        ))[0] ?? null;
        $before = $figure();
        $this->task(['due_date' => $this->now->modify('-1 day')->format('Y-m-d H:i:s')]);
        $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $done = $this->task();
        self::assertTrue($this->service->update($done, ['status' => 'completed'], $this->admin->userId));
        // Recorded as already completed (an API client can): done, by its created entry.
        $this->task(['status' => 'completed']);
        // Completed now, with an authoredOn a day ahead: done, but no negative time in the average.
        $this->task(['status' => 'completed', 'authored_on' => $this->now->modify('+1 day')->format('Y-m-d H:i:s')]);

        $after = $figure();
        self::assertNotNull($after);
        self::assertSame(($before->open ?? 0) + 2, $after->open);
        self::assertSame(($before->waiting ?? 0) + 1, $after->waiting);
        self::assertSame(($before->overdue ?? 0) + 1, $after->overdue);
        self::assertSame(($before->done ?? 0) + 3, $after->done);
        self::assertNotNull($after->hoursToDone);
        self::assertGreaterThanOrEqual(0, $after->hoursToDone);
        self::assertSame('Test queue', $after->title);
    }

    /** A task owned by an address book entry (an outside specialist) is not one the practice works. */
    #[Test]
    public function anAddressBookPractitionerIsNotAPracticeOwner(): void
    {
        QueryUtils::sqlStatementThrowException("INSERT INTO users (username, fname, lname, active, abook_type) VALUES ('', 'Outside', 'Specialist', 1, 'spe')");
        $entry = QueryUtils::fetchSingleValue("SELECT id FROM users WHERE username = '' AND lname = 'Specialist' ORDER BY id DESC", 'id');
        self::assertIsNumeric($entry);
        try {
            UuidRegistry::createMissingUuidForRow('users', 'id', (int)$entry);
            $bytes = QueryUtils::fetchSingleValue('SELECT uuid FROM users WHERE id = ?', 'uuid', [(int)$entry]);
            self::assertIsString($bytes);
            $uuid = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => UuidRegistry::uuidToString($bytes)]);
            $task = $this->repository->task($uuid);
            self::assertNotNull($task);
            self::assertNull($task->ownerUserId);
            self::assertFalse($task->isStaffTask());
        } finally {
            QueryUtils::sqlStatementThrowException(
                "DELETE r FROM uuid_registry AS r JOIN users AS u ON u.uuid = r.uuid WHERE r.table_name = 'users' AND u.id = ?",
                [(int)$entry]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [(int)$entry]);
        }
    }

    #[Test]
    public function theInboxHoldsYourTasksAndTheUntakenOnesInYourQueues(): void
    {
        $mine = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $waiting = $this->task();
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        $theirs = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $other->uuid]);

        self::assertSame([$mine], $this->shown(new TaskFilter()), 'not working the queue yet');
        $this->repository->setQueuesOf($this->admin->userId, [self::QUEUE, 'no_such_queue']);
        self::assertSame([self::QUEUE], array_values(array_intersect($this->repository->queuesOf($this->admin->userId), [self::QUEUE, 'no_such_queue'])));
        self::assertEqualsCanonicalizing([$mine, $waiting], $this->shown(new TaskFilter()));
        self::assertSame([$mine], $this->shown(new TaskFilter(TaskScope::Mine)));
        self::assertEqualsCanonicalizing([$mine, $waiting, $theirs], $this->shown(new TaskFilter(TaskScope::Requested)), 'the admin asked for all three');
        self::assertEqualsCanonicalizing([$mine, $waiting, $theirs], $this->shown(new TaskFilter(TaskScope::All, queue: self::QUEUE)));
        // Made by the admin for Nora's asking (a repeat's copy keeps the series' requester): Nora's, not the admin's.
        $forNora = $this->task(['requester_type' => 'Practitioner', 'requester_uuid' => $other->uuid]);
        self::assertNotContains($forNora, $this->shown(new TaskFilter(TaskScope::Requested)));
        $this->repository->setQueuesOf($this->admin->userId, []);
    }

    /**
     * A queue retired while a user works it is shown to them as retired, kept when they save My
     * Queues, and its waiting tasks stay in their inbox.
     */
    #[Test]
    public function aRetiredQueueIsShownAndKeptInMyQueues(): void
    {
        $this->repository->setQueuesOf($this->admin->userId, [self::QUEUE]);
        $waiting = $this->task();
        QueryUtils::sqlStatementThrowException("UPDATE list_options SET activity = 0 WHERE list_id = 'task_queue' AND option_id = ?", [self::QUEUE]);

        self::assertNotContains(self::QUEUE, $this->repository->queuesOf($this->admin->userId));
        self::assertArrayHasKey(self::QUEUE, $this->repository->retiredQueuesOf($this->admin->userId));
        $this->repository->setQueuesOf($this->admin->userId, []);
        self::assertArrayHasKey(self::QUEUE, $this->repository->retiredQueuesOf($this->admin->userId), 'kept on save');
        self::assertContains($waiting, $this->shown(new TaskFilter()), 'its waiting task stays in the inbox');
    }

    /** A membership saved as Lab still counts once Lists has the queue as lab, so saving the form keeps it. */
    #[Test]
    public function aMembershipIsShownByTheQueuesIdAsListsHasItNow(): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO task_queue_member (queue, user_id) VALUES (?, ?)',
            [mb_strtoupper(self::QUEUE), $this->admin->userId]
        );
        self::assertContains(self::QUEUE, $this->repository->queuesOf($this->admin->userId));
        self::assertNotContains(mb_strtoupper(self::QUEUE), $this->repository->queuesOf($this->admin->userId));

        // A form opened before the rename posts the old id; the save keeps the queue by its new one.
        $this->repository->setQueuesOf($this->admin->userId, [mb_strtoupper(self::QUEUE), 'no_such_queue']);
        self::assertSame([self::QUEUE], $this->repository->queuesOf($this->admin->userId));
        $this->repository->setQueuesOf($this->admin->userId, []);

        // A task stored with the old id is read with the new one, so the reassignment form selects it.
        $uuid = $this->task(['queue' => mb_strtoupper(self::QUEUE)]);
        self::assertSame(self::QUEUE, $this->repository->task($uuid)?->queue);
    }

    /** A ServiceRequest focus is a referral only when it is a transactions row; a lab order's isn't. */
    #[Test]
    public function onlyAReferralsTaskIsMarkedAReferral(): void
    {
        $this->referralUuid = UuidRegistry::uuidToString(random_bytes(16));
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO transactions (date, title, pid, uuid) VALUES (NOW(), 'LBTref', ?, ?)",
            [$this->pid, UuidRegistry::uuidToBytes($this->referralUuid)]
        );
        $referral = $this->task(['focus_type' => 'ServiceRequest', 'focus_uuid' => $this->referralUuid]);
        $order = $this->task(['focus_type' => 'ServiceRequest', 'focus_uuid' => UuidRegistry::uuidToString(random_bytes(16))]);

        self::assertTrue($this->repository->task($referral)?->focusIsReferral);
        self::assertFalse($this->repository->task($order)?->focusIsReferral);
    }

    #[Test]
    public function theListIsMostPressingFirstAndOverdueOnlyCountsOpenTasks(): void
    {
        $past = $this->now->modify('-2 days')->format('Y-m-d H:i:s');
        $routineLate = $this->task(['due_date' => $past]);
        $stat = $this->task(['priority' => 'stat']);
        $doneLate = $this->task(['due_date' => $past, 'status' => 'completed']);
        $soon = $this->task(['due_date' => $this->now->modify('+1 day')->format('Y-m-d H:i:s')]);

        self::assertSame([$stat, $routineLate, $soon], $this->shown(new TaskFilter(TaskScope::All, queue: self::QUEUE)));
        self::assertSame([$routineLate], $this->shown(new TaskFilter(TaskScope::All, TaskStatusFilter::All, TaskDueFilter::Overdue, self::QUEUE)));
        self::assertSame([$doneLate], $this->shown(new TaskFilter(TaskScope::All, TaskStatusFilter::Closed, queue: self::QUEUE)));

        $summary = $this->repository->task($routineLate);
        self::assertNotNull($summary);
        self::assertTrue($summary->isOverdue($this->now));
        self::assertSame('Test queue', $summary->queueTitle);
        self::assertSame($this->pid, $summary->patientId);
    }

    #[Test]
    public function officeTasksAndPatientTasksNeedTheirOwnAccess(): void
    {
        $patientTask = $this->task();
        $officeTask = $this->service->insert(['status' => 'requested', 'intent' => 'order', 'description' => 'Restock', 'queue' => self::QUEUE], null, $this->admin->userId);
        $this->tasks[] = $officeTask;
        $all = new TaskFilter(TaskScope::All, queue: self::QUEUE);

        self::assertEqualsCanonicalizing([$patientTask, $officeTask], $this->shown($all));
        self::assertSame([$officeTask], $this->shown($all, new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::Change)));
        self::assertSame([$patientTask], $this->shown($all, new TaskAccess(TaskAccessLevel::Change, TaskAccessLevel::None)));
    }

    #[Test]
    public function everyUpdateKeepsItsChangesInTheHistory(): void
    {
        $uuid = $this->task();
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        self::assertTrue($this->service->update($uuid, [
            'status' => 'accepted',
            'owner_type' => 'Practitioner',
            'owner_uuid' => $other->uuid,
            'queue' => null,
        ], $this->admin->userId, 1, null, null, 'Handing it to Nora'));
        self::assertSame('accepted', $this->service->addNote($uuid, 'Left a voicemail', $this->admin->userId));
        self::assertFalse($this->service->update($uuid, ['status' => 'completed'], $this->admin->userId, 2), 'the page saw version 2; the note made it 3');

        $history = $this->repository->history($uuid);
        self::assertSame(['created', 'status', 'queue', 'owner', 'note'], array_map(static fn($e): string => $e->kind, $history));
        self::assertSame(['requested', 'accepted'], [$history[1]->oldValue, $history[1]->newValue]);
        self::assertSame(['Test queue', null], [$history[2]->oldValue, $history[2]->newValue], 'the queue by its title');
        self::assertSame([null, 'Nora Nurse'], [$history[3]->oldValue, $history[3]->newValue], 'the owner by name');
        self::assertSame('Handing it to Nora', $history[3]->text);
        self::assertSame('Left a voicemail', $history[4]->text);

        $record = $this->service->getOne($uuid);
        self::assertIsArray($record);
        self::assertIsArray($record['notes']);
        // Task.note carries notes only, so search reads those and leaves the change history behind.
        self::assertSame(['note'], array_column($record['notes'], 'kind'), 'search reads only the notes with the task');
        self::assertSame(TaskStatus::Accepted, $this->repository->task($uuid)?->status);
    }

    #[Test]
    public function theBadgeCountsTheInboxAndItsOverdueTasks(): void
    {
        $before = $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now);
        $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid, 'due_date' => $this->now->modify('-1 hour')->format('Y-m-d H:i:s')]);
        $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid, 'status' => 'completed']);

        $after = $this->repository->inboxCounts($this->admin, TaskAccess::everything(), $this->now);
        self::assertSame(
            ['open' => $before['open'] + 2, 'overdue' => $before['overdue'] + 1, 'new' => $before['new'], 'updates' => $before['updates']],
            $after,
            'your own new tasks are not new to you'
        );
    }

    /** By today is what is due today, open or done, and what is past due and still open. */
    #[Test]
    public function byTodayIsDueTodayWhateverItsStatusAndOverdueIfOpen(): void
    {
        $at = fn(string $modify): string => $this->now->modify($modify)->format('Y-m-d H:i:s');
        $today = $this->now->setTime(12, 0)->format('Y-m-d H:i:s');
        $doneToday = $this->task(['due_date' => $today, 'status' => 'completed']);
        $openToday = $this->task(['due_date' => $today]);
        $lateOpen = $this->task(['due_date' => $at('-2 days')]);
        $this->task(['due_date' => $at('-2 days'), 'status' => 'completed']);
        $this->task(['due_date' => $at('+2 days')]);

        self::assertEqualsCanonicalizing([$doneToday], $this->shown(new TaskFilter(TaskScope::All, TaskStatusFilter::Closed, TaskDueFilter::Today, self::QUEUE)));
        self::assertEqualsCanonicalizing([$openToday, $lateOpen], $this->shown(new TaskFilter(TaskScope::All, TaskStatusFilter::Open, TaskDueFilter::Today, self::QUEUE)));
    }

    /** An administrator's setup replaces the queue's members, keeping only active users, and its escalation. */
    #[Test]
    public function aQueueSetupReplacesItsMembersAndEscalation(): void
    {
        $this->repository->setQueuesOf($this->otherUserId, [self::QUEUE]);
        $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [$this->admin->userId, 999999], 24, 'nursing'));

        $setup = array_values(array_filter($this->repository->queueSetups(), static fn(TaskQueueSetup $s): bool => $s->queue === self::QUEUE))[0] ?? null;
        self::assertNotNull($setup);
        self::assertSame('Test queue', $setup->title);
        self::assertSame([$this->admin->userId], $setup->members, 'Nora is taken off; no such user 999999');
        self::assertSame([24, 'nursing'], [$setup->escalateAfterHours, $setup->escalateTo]);
        self::assertSame([], $this->repository->queuesOf($this->otherUserId));

        $this->expectException(\DomainException::class);
        $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], null, 'no_such_queue'));
    }

    /** Only open tasks in a queue that escalates, overdue past its wait since due or last escalated, with a step left. */
    #[Test]
    public function escalationFindsTasksOverduePastTheirQueuesWait(): void
    {
        $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], 24));
        $at = fn(string $modify): string => $this->now->modify($modify)->format('Y-m-d H:i:s');
        $late = $this->task(['due_date' => $at('-30 hours')]);
        $this->task(['due_date' => $at('-2 hours')]);
        $this->task(['due_date' => $at('-30 hours'), 'status' => 'on-hold']);
        $this->task(['due_date' => $at('-30 hours'), 'status' => 'completed']);
        $this->task(['due_date' => $at('-30 hours'), 'escalated_at' => $at('-1 hour')]);
        $this->task(['due_date' => $at('-30 hours'), 'priority' => 'stat']);
        // Made through the API without a priority: routine, so it can go up.
        $noPriority = $this->task(['due_date' => $at('-30 hours'), 'priority' => null]);
        // Owned outside the practice: not the practice's to escalate.
        $this->task(['due_date' => $at('-30 hours'), 'owner_type' => 'Organization', 'owner_uuid' => $this->admin->uuid]);

        $found = array_values(array_filter(
            $this->repository->dueForEscalation($this->now, 500),
            fn(TaskEscalation $e): bool => in_array($e->uuid, $this->tasks, true)
        ));
        self::assertSame([$late, $noPriority], array_map(static fn(TaskEscalation $e): string => $e->uuid, $found), 'on hold, done, escalated an hour ago, STAT with nowhere to go, and one owned by another organization, are left');
        self::assertSame([self::QUEUE, null, $this->pid], [$found[0]->queue, $found[0]->escalateTo, $found[0]->patientId]);

        $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], 24, 'nursing'));
        self::assertCount(3, array_filter(
            $this->repository->dueForEscalation($this->now, 500),
            fn(TaskEscalation $e): bool => in_array($e->uuid, $this->tasks, true)
        ), 'a STAT task can move on once the queue escalates somewhere');
    }

    /** A done or cancelled task still marked as repeating is one whose next copy wasn't made; a draft or a refusal isn't. */
    #[Test]
    public function closedRepeatingTasksAreFound(): void
    {
        $closed = $this->task(['status' => 'completed', 'recurrence' => 'weekly']);
        $cancelled = $this->task(['status' => 'cancelled', 'recurrence' => 'weekly']);
        $this->task(['recurrence' => 'weekly']);
        $this->task(['status' => 'completed']);
        $this->task(['status' => 'draft', 'recurrence' => 'weekly']);
        $this->task(['status' => 'rejected', 'recurrence' => 'weekly']);

        self::assertSame([$closed, $cancelled], array_values(array_intersect($this->repository->closedRepeating(500), $this->tasks)));
    }

    /** Escalation's changes are undone for the series; a change a person made since stands. */
    #[Test]
    public function theValuesBeforeEscalationAreReadFromTheHistory(): void
    {
        $uuid = $this->task(['owner_type' => 'Practitioner', 'owner_uuid' => $this->admin->uuid]);
        $escalated = TaskAutoReason::Escalated->value;
        self::assertSame([], $this->repository->beforeEscalation($uuid), 'never escalated');

        self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], null, null, null, null, $escalated));
        self::assertTrue($this->service->update($uuid, ['priority' => 'stat'], null, null, null, null, $escalated));
        self::assertTrue($this->service->update($uuid, ['queue' => 'test_task_repo_esc', 'owner_type' => null, 'owner_uuid' => null, 'status' => 'requested'], null, null, null, null, $escalated));
        self::assertSame(
            ['priority' => 'routine', 'queue' => self::QUEUE, 'ownerUserId' => $this->admin->userId],
            $this->repository->beforeEscalation($uuid)
        );

        // Someone lowers it again: the series takes what they set.
        self::assertTrue($this->service->update($uuid, ['priority' => 'asap'], $this->admin->userId));
        self::assertSame(['queue' => self::QUEUE, 'ownerUserId' => $this->admin->userId], $this->repository->beforeEscalation($uuid));

        // A person who hands it on with the sweep's words as their reason still sets the queue and owner.
        $other = $this->repository->actor($this->otherUserId);
        self::assertNotNull($other);
        self::assertTrue($this->service->update($uuid, ['queue' => self::QUEUE, 'owner_type' => 'Practitioner', 'owner_uuid' => $other->uuid], $this->admin->userId, null, null, null, $escalated));
        self::assertSame([], $this->repository->beforeEscalation($uuid));
    }

    /** Two queues that escalate to each other would move a task back and forth: the second is refused. */
    #[Test]
    public function aQueueCantEscalateToOneThatEscalatesBack(): void
    {
        $other = self::QUEUE . '_2';
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('task_queue', ?, 'Test queue 2', 99, 1)",
            [$other]
        );
        try {
            $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], 4, $other));
            $this->repository->saveQueueSetup(new TaskQueueSetup($other, '', [], null, self::QUEUE));
            try {
                $this->repository->saveQueueSetup(new TaskQueueSetup($other, '', [], 4, self::QUEUE));
                self::fail('a queue that escalates back is refused');
            } catch (\DomainException $e) {
                // The cycle, not a lock timeout or a missing queue, is what refused it.
                self::assertSame('A queue does not escalate to a queue that escalates back to it', $e->getMessage());
            }
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_setting WHERE queue = ?', [$other]);
            QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_member WHERE queue = ?', [$other]);
            QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", [$other]);
        }
    }

    /**
     * A loop through a retired queue is refused too: the sweep skips the retired queue, but turning
     * it back on in Lists would bring the loop back with it.
     */
    #[Test]
    public function aLoopThroughARetiredQueueIsRefused(): void
    {
        $third = self::QUEUE . '_3';
        $fourth = self::QUEUE . '_4';
        // The cleanup removes only the queues this test made, and their settings, so an insert that
        // fails partway, or a queue that was there before, is neither left behind nor taken away.
        $made = [];
        try {
            foreach ([$third, $fourth] as $queue) {
                QueryUtils::sqlStatementThrowException(
                    "INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('task_queue', ?, 'Test queue', 99, 1)",
                    [$queue]
                );
                $made[] = $queue;
            }
            $this->repository->saveQueueSetup(new TaskQueueSetup($fourth, '', [], 4, self::QUEUE));
            $this->repository->saveQueueSetup(new TaskQueueSetup($third, '', [], 4, $fourth));
            QueryUtils::sqlStatementThrowException("UPDATE list_options SET activity = 0 WHERE list_id = 'task_queue' AND option_id = ?", [$fourth]);
            try {
                $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], 4, $third));
                self::fail('a loop through a retired queue is refused');
            } catch (\DomainException $e) {
                self::assertSame('A queue does not escalate to a queue that escalates back to it', $e->getMessage());
            }
            // Deleted from Lists, not only turned off: its saved setting still closes the loop, even
            // saved under another spelling the database counts as the same id (renamed Q_4 to q_4, or
            // with an accent where the collation ignores accents, then deleted).
            $spelled = str_replace('E', 'É', mb_strtoupper($fourth));
            $same = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM task_queue_setting WHERE queue = ?', 'n', [$spelled]);
            if (!in_array($same, [1, '1'], true)) {
                // A collation that minds accents: the upper-case spelling still tests the rest.
                $spelled = mb_strtoupper($fourth);
            }
            QueryUtils::sqlStatementThrowException('UPDATE task_queue_setting SET queue = ? WHERE queue = ?', [$spelled, $fourth]);
            QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", [$fourth]);
            try {
                $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], 4, $third));
                self::fail('a loop through a deleted queue is refused');
            } catch (\DomainException $e) {
                self::assertSame('A queue does not escalate to a queue that escalates back to it', $e->getMessage());
            }
        } finally {
            foreach ($made as $queue) {
                QueryUtils::sqlStatementThrowException('DELETE FROM task_queue_setting WHERE queue = ?', [$queue]);
                QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", [$queue]);
            }
        }
    }

    /** A queue retired since it was chosen to escalate to is no queue to move to: a STAT task stays. */
    #[Test]
    public function aRetiredEscalationQueueIsNoneToMoveTo(): void
    {
        $other = self::QUEUE . '_3';
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('task_queue', ?, 'Test queue 3', 99, 1)",
            [$other]
        );
        try {
            $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [], 24, $other));
            $stat = $this->task(['due_date' => $this->now->modify('-30 hours')->format('Y-m-d H:i:s'), 'priority' => 'stat']);
            $due = fn(): array => array_values(array_filter(
                $this->repository->dueForEscalation($this->now, 500),
                static fn(TaskEscalation $e): bool => $e->uuid === $stat
            ));
            self::assertCount(1, $due());
            QueryUtils::sqlStatementThrowException("UPDATE list_options SET activity = 0 WHERE list_id = 'task_queue' AND option_id = ?", [$other]);
            self::assertSame([], $due(), 'with nowhere to go, it is left where it is');
        } finally {
            QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue' AND option_id = ?", [$other]);
        }
    }

    /** A queue renamed only in case keeps its members and wait on the queues page, as it does in the sweep. */
    #[Test]
    public function aCaseOnlyRenameKeepsTheQueuesSetup(): void
    {
        $this->repository->saveQueueSetup(new TaskQueueSetup(self::QUEUE, '', [$this->admin->userId], 24, 'nursing'));
        QueryUtils::sqlStatementThrowException("UPDATE list_options SET option_id = ? WHERE list_id = 'task_queue' AND option_id = ?", [strtoupper(self::QUEUE), self::QUEUE]);

        $setup = array_values(array_filter($this->repository->queueSetups(), static fn(TaskQueueSetup $s): bool => $s->queue === strtoupper(self::QUEUE)))[0] ?? null;
        self::assertNotNull($setup);
        self::assertSame([[$this->admin->userId], 24, 'nursing'], [$setup->members, $setup->escalateAfterHours, $setup->escalateTo]);
    }
}
