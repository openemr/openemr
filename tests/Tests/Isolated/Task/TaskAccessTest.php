<?php

/**
 * What each ACL level lets a user do with tasks: view lists them, addonly adds tasks and notes,
 * write changes them; patients' tasks and office tasks each go by their own level.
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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskAccessTest extends TestCase
{
    /** Each level, for a patient's task: none, view, add or change. */
    #[Test]
    public function eachLevelAllowsWhatItSays(): void
    {
        $seen = [];
        foreach (TaskAccessLevel::cases() as $level) {
            $access = new TaskAccess($level, TaskAccessLevel::None);
            $seen[$level->name] = [$access->allows(7), $access->mayAdd(7), $access->mayChange(7)];
        }
        self::assertSame([
            'None' => [false, false, false],
            'View' => [true, false, false],
            'Add' => [true, true, false],
            'Change' => [true, true, true],
        ], $seen);
    }

    /** A patient's task goes by patients/med and office work by patients/notes, each at its own level. */
    #[Test]
    public function patientAndOfficeTasksGoByTheirOwnLevels(): void
    {
        $access = new TaskAccess(TaskAccessLevel::View, TaskAccessLevel::Change);
        self::assertTrue($access->patientTasks);
        self::assertTrue($access->officeTasks);
        self::assertFalse($access->mayChange(7), 'a patient\'s task');
        self::assertTrue($access->mayChange(null), 'office work');
        self::assertTrue($access->any());
        self::assertFalse((new TaskAccess(TaskAccessLevel::None, TaskAccessLevel::None))->any());
        self::assertTrue(TaskAccess::everything()->mayChange(7));
    }
}
