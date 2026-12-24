<?php

/**
 * A list editor save or delete of the Task Queues list waits for a running sweep; others go ahead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskQueueListEdit;
use OpenEMR\Task\TaskSettingsLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskQueueListEditTest extends TestCase
{
    /** @var list<callable(): void> what the page would run as it ends */
    private array $atShutdown = [];

    /**
     * An edit over the fake lock, where only 'task_queue' is the Task Queues list.
     */
    private function edit(FakeTaskSettingsLock $lock): TaskQueueListEdit
    {
        return new TaskQueueListEdit(
            $lock,
            static fn(string $listId): bool => $listId === 'task_queue',
            function (callable $release): void {
                $this->atShutdown[] = $release;
            },
        );
    }

    /** A save or delete of the Task Queues list takes the lock, waiting as a settings change does. */
    #[Test]
    #[DataProvider('taskQueueChanges')]
    public function aChangeToTheTaskQueuesListTakesTheLock(string $action, string $edited, string $deleted): void
    {
        $lock = new FakeTaskSettingsLock();
        $edit = $this->edit($lock);

        self::assertTrue($edit->begin($action, $edited, $deleted));

        self::assertSame(['acquire:' . TaskSettingsLock::SAVE_WAIT], $lock->calls);
        self::assertTrue($lock->held);
        self::assertCount(1, $this->atShutdown, 'let go however the page ends');
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function taskQueueChanges(): array
    {
        return [
            'saving it' => ['save', 'task_queue', ''],
            'deleting it' => ['deletelist', 'other', 'task_queue'],
        ];
    }

    /** Other lists, and other actions on the Task Queues list, never touch the lock. */
    #[Test]
    #[DataProvider('otherChanges')]
    public function otherChangesGoAheadUntouched(string $action, string $edited, string $deleted): void
    {
        $lock = new FakeTaskSettingsLock(heldElsewhere: true);
        $edit = $this->edit($lock);

        self::assertTrue($edit->begin($action, $edited, $deleted));
        $edit->end();

        self::assertSame([], $lock->calls);
        self::assertSame([], $this->atShutdown);
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherChanges(): array
    {
        return [
            'saving another list' => ['save', 'state', ''],
            'deleting another list' => ['deletelist', 'task_queue', 'state'],
            'a save naming the Task Queues list only as the one to delete' => ['save', 'state', 'task_queue'],
            'adding a list' => ['addlist', 'task_queue', ''],
            'no action' => ['', 'task_queue', 'task_queue'],
        ];
    }

    /** With the sweep still running when the wait runs out, the change must not go ahead. */
    #[Test]
    public function aSweepStillRunningRefusesTheChange(): void
    {
        $lock = new FakeTaskSettingsLock(heldElsewhere: true);
        $edit = $this->edit($lock);

        self::assertFalse($edit->begin('save', 'task_queue', ''));
        $edit->end();

        self::assertSame(['acquire:' . TaskSettingsLock::SAVE_WAIT], $lock->calls, 'nothing to let go');
        self::assertSame([], $this->atShutdown);
    }

    /** end() lets go once, and the page's ending finds nothing more to let go. */
    #[Test]
    public function theLockIsLetGoOnce(): void
    {
        $lock = new FakeTaskSettingsLock();
        $edit = $this->edit($lock);
        $edit->begin('save', 'task_queue', '');

        $edit->end();
        foreach ($this->atShutdown as $release) {
            $release();
        }

        self::assertFalse($lock->held);
        self::assertSame(['acquire:' . TaskSettingsLock::SAVE_WAIT, 'release'], $lock->calls);
    }

    /** A page that ends early (a legacy SQL error's exit, say) still lets go as it ends. */
    #[Test]
    public function aPageThatEndsEarlyStillLetsGo(): void
    {
        $lock = new FakeTaskSettingsLock();
        $this->edit($lock)->begin('deletelist', '', 'task_queue');

        foreach ($this->atShutdown as $release) {
            $release();
        }

        self::assertFalse($lock->held);
        self::assertSame(['acquire:' . TaskSettingsLock::SAVE_WAIT, 'release'], $lock->calls);
    }
}
