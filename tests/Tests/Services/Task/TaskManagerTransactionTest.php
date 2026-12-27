<?php

/**
 * A module's task request or resolution inside its own transaction is refused before anything is written.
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
use OpenEMR\Task\NewTask;
use OpenEMR\Task\TaskAutoReason;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskManager;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class TaskManagerTransactionTest extends TestCase
{
    /**
     * Opening or closing a task for a module inside a transaction throws before the store is
     * touched, so the task can't be saved without its listeners being told.
     */
    #[Test]
    public function aModuleWriteInsideATransactionIsRefusedBeforeWriting(): void
    {
        $tasks = $this->createMock(TaskStore::class);
        $tasks->expects(self::never())->method('insert');
        $tasks->expects(self::never())->method('update');
        $list = $this->createMock(TaskList::class);
        $list->expects(self::never())->method('taskForSource');
        $list->expects(self::never())->method('task');
        $manager = new TaskManager($tasks, $list, new EventDispatcher(), $this->createStub(ClockInterface::class), new NullLogger());

        $writes = [
            'open' => static fn(): string => $manager->createFor(new NewTask('Refill request', 7), 'test:refill:1'),
            'close' => static fn(): bool => $manager->closeFor('2c0bd9f1-4f53-4c55-9a3c-6a7f1e8d2b10', TaskStatus::Completed, TaskAutoReason::ResultReviewed),
        ];
        foreach ($writes as $name => $write) {
            try {
                QueryUtils::inTransaction($write);
                self::fail('Refused inside a transaction: ' . $name);
            } catch (\LogicException) {
                self::assertFalse(QueryUtils::isInTransaction(), 'rolled back: ' . $name);
            }
        }
    }
}
