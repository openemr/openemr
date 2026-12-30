<?php

/**
 * The step an overdue task takes when its queue escalates it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskEscalation;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskEscalationTest extends TestCase
{
    private const NOW = '2026-12-06 09:30:00';

    private static function escalation(TaskPriority $priority, ?string $escalateTo = 'providers'): TaskEscalation
    {
        return new TaskEscalation('9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19', 4, 7, TaskStatus::InProgress, $priority, 'nursing', $escalateTo);
    }

    /** Below STAT, each step raises the priority one and notes when. */
    #[Test]
    public function eachStepRaisesThePriorityOne(): void
    {
        $now = new \DateTimeImmutable(self::NOW);

        self::assertSame(['priority' => 'urgent', 'escalated_at' => self::NOW], self::escalation(TaskPriority::Routine)->fields($now));
        self::assertSame(['priority' => 'asap', 'escalated_at' => self::NOW], self::escalation(TaskPriority::Urgent)->fields($now));
        self::assertSame(['priority' => 'stat', 'escalated_at' => self::NOW], self::escalation(TaskPriority::Asap)->fields($now));
    }

    /** At STAT, the task moves off whoever had it into the queue its queue escalates to; with none, there's no step left. */
    #[Test]
    public function atStatTheTaskMovesToTheNextQueue(): void
    {
        $now = new \DateTimeImmutable(self::NOW);

        self::assertSame(
            ['queue' => 'providers', 'owner_type' => null, 'owner_uuid' => null, 'status' => 'requested', 'escalated_at' => self::NOW],
            self::escalation(TaskPriority::Stat)->fields($now)
        );
        self::assertNull(self::escalation(TaskPriority::Stat, null)->fields($now));
        self::assertNull(self::escalation(TaskPriority::Stat, 'nursing')->fields($now), 'not to its own queue');
        self::assertSame(TaskPriority::Stat, TaskPriority::Stat->raised());
    }
}
