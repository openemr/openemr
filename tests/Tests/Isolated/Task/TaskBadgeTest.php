<?php

/**
 * The tab bar's Tasks count: the inbox's open tasks plus the tasks the user asked for that someone
 * has closed since they last looked; nothing for a user without task access.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskAccessLevel;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskBadge;
use OpenEMR\Task\TaskList;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

#[Group('isolated')]
final class TaskBadgeTest extends TestCase
{
    /** A clock stopped at a fixed time. */
    private static function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-06 09:30:00');
            }
        };
    }

    #[Test]
    public function theCountIsTheInboxAndTheUpdatesOnTasksTheUserAskedFor(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->method('actor')->willReturn(new TaskActor(7, '95e8d830-3068-48cf-930a-2fefb18c2bcf'));
        // new differs from updates, so only open + updates gives 5.
        $list->method('inboxCounts')->willReturn(['open' => 3, 'overdue' => 1, 'new' => 7, 'updates' => 2]);

        self::assertSame(['taskCount' => '5', 'taskOverdue' => true], (new TaskBadge($list, self::clock()))->forUser(7, TaskAccess::everything()));
    }

    #[Test]
    public function aUserWithoutTaskAccessHasNoCount(): void
    {
        $list = $this->createMock(TaskList::class);
        $list->expects(self::never())->method('inboxCounts');

        $none = new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::None);
        self::assertSame(['taskCount' => '', 'taskOverdue' => false], (new TaskBadge($list, self::clock()))->forUser(7, $none));
    }
}
