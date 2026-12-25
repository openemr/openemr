<?php

/**
 * The Tasks button's part of the tab bar poll: the count, an empty one when tasks are off, and
 * none when it can't be read.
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
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskBadge;
use OpenEMR\Task\TaskBadgePoll;
use OpenEMR\Task\TaskList;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

#[Group('isolated')]
final class TaskBadgePollTest extends TestCase
{
    private TaskList&MockObject $list;

    /** User 7 can sign in as a task actor. */
    protected function setUp(): void
    {
        $this->list = $this->createMock(TaskList::class);
        $this->list->method('actor')->willReturn(new TaskActor(7, '95e8d830-3068-48cf-930a-2fefb18c2bcf'));
    }

    /** With tasks on, the poll gets the inbox count and whether any is overdue. */
    #[Test]
    public function withTasksOnThePollGetsTheCount(): void
    {
        // Four in the inbox, and one task the user asked for that someone closed.
        $this->list->method('inboxCounts')->willReturn(['open' => 4, 'overdue' => 1, 'new' => 0, 'updates' => 1]);

        self::assertSame(['taskCount' => '5', 'taskOverdue' => true], $this->poll(true)->counts(7, TaskAccess::everything()));
    }

    /** With tasks turned off, an empty count, read from nothing, so a button showing one clears. */
    #[Test]
    public function withTasksOffThePollGetsAnEmptyCount(): void
    {
        $this->list->expects(self::never())->method('inboxCounts');

        self::assertSame(['taskCount' => '', 'taskOverdue' => false], $this->poll(false)->counts(7, TaskAccess::everything()));
    }

    /** A count that can't be read is left out, so the button keeps what it showed. */
    #[Test]
    public function aCountThatCannotBeReadIsLeftOut(): void
    {
        $this->list->method('inboxCounts')->willThrowException(new SqlQueryException('SELECT', "Table 'task' doesn't exist"));

        self::assertSame([], $this->poll(true)->counts(7, TaskAccess::everything()));
    }

    /** The poll for the setting given, at a fixed time. */
    private function poll(bool $enabled): TaskBadgePoll
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-12 09:00:00');
            }
        };
        return new TaskBadgePoll(new TaskBadge($this->list, $clock), $enabled, new NullLogger());
    }
}
