<?php

/**
 * Each way of ordering the task list ends on the task id, so the order is stable, and puts the
 * tasks without what it orders by last.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskSort;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskSortTest extends TestCase
{
    /** Every order ends on the id, puts what it sorts by missing last, and breaks ties as it says. */
    #[Test]
    public function eachOrderIsStableAndPutsTheTasksWithoutItLast(): void
    {
        $orders = [];
        foreach (TaskSort::cases() as $sort) {
            $orders[$sort->value] = $sort->orderBy();
            self::assertStringStartsWith('ORDER BY ', $orders[$sort->value]);
            self::assertMatchesRegularExpression('/t\.id( DESC)?$/', $orders[$sort->value], $sort->value . ' ends on the id');
        }
        self::assertStringContainsString("WHEN 'stat' THEN 0", $orders['priority']);
        self::assertStringStartsWith('ORDER BY t.due_date IS NULL', $orders['due'], 'no due date last');
        self::assertStringStartsWith('ORDER BY p.lname IS NULL', $orders['patient'], 'office work last');
        self::assertStringContainsString('t.last_modified DESC', $orders['updated']);
        self::assertStringContainsString('t.authored_on DESC', $orders['created']);
        self::assertStringEndsWith('t.due_date, t.authored_on IS NULL, t.authored_on, t.id', $orders['priority'], 'equal due dates: the oldest first');
    }
}
