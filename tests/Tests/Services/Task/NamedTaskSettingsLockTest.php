<?php

/**
 * NamedTaskSettingsLock takes and lets go of a database named lock for this site's database.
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
use OpenEMR\Task\NamedTaskSettingsLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NamedTaskSettingsLockTest extends TestCase
{
    /** Held by this connection once taken, free again once let go; the name is the site's database's. */
    #[Test]
    public function theLockIsHeldUntilLetGo(): void
    {
        $lock = new NamedTaskSettingsLock();

        self::assertTrue($lock->acquire(0));
        try {
            self::assertSame($this->connection(), $this->holder(), 'held by this connection');
        } finally {
            $lock->release();
        }
        self::assertNull($this->holder(), 'free once let go');
    }

    /** Letting go a lock this connection doesn't hold does nothing, as the page's end does after an explicit release. */
    #[Test]
    public function lettingGoALockNotHeldDoesNothing(): void
    {
        $lock = new NamedTaskSettingsLock();
        self::assertTrue($lock->acquire(0));
        $lock->release();
        $lock->release();
        self::assertNull($this->holder());
        self::assertTrue($lock->acquire(0), 'still free to take');
        $lock->release();
    }

    /**
     * A list id is the Task Queues list as the database matches it, so another case or trailing
     * spaces, which a delete would still match, take the lock too.
     */
    #[Test]
    #[DataProvider('listIds')]
    public function theTaskQueuesListIsKnownByAnySpellingTheDatabaseMatches(string $listId, bool $expected): void
    {
        self::assertSame($expected, NamedTaskSettingsLock::isTaskQueueList($listId));
    }

    /** The list is known by its id even with every option cleared, so the first queue added takes the lock. */
    #[Test]
    public function theTaskQueuesListIsKnownWithNoOptions(): void
    {
        $known = null;
        $rollBack = new \RuntimeException('Roll the emptied list back');
        try {
            // Thrown out of the transaction so the options are put back.
            QueryUtils::inTransaction(static function () use (&$known, $rollBack): never {
                QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'task_queue'");
                $known = NamedTaskSettingsLock::isTaskQueueList('Task_Queue ');
                throw $rollBack;
            });
        } catch (\RuntimeException $e) {
            if ($e !== $rollBack) {
                throw $e;
            }
        }
        self::assertTrue($known);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function listIds(): array
    {
        return [
            'as stored' => ['task_queue', true],
            'another case' => ['TASK_Queue', true],
            'a trailing space' => ['task_queue ', true],
            'another list' => ['task_queues', false],
            'the list of lists' => ['lists', false],
            'a leading space' => [' task_queue', false],
            // list_options.list_id holds 100 characters; outside strict mode a longer id is cut to them.
            'stored cut to task_queue' => ['task_queue' . str_repeat(' ', 90) . 'x', true],
            'longer, and another list when cut' => [str_repeat('x', 101), false],
        ];
    }

    /** The connection holding the lock, or null when it is free. */
    private function holder(): ?string
    {
        // Named as NamedTaskSettingsLock names it: a hash of the database's name.
        $holder = QueryUtils::fetchSingleValue("SELECT IS_USED_LOCK(CONCAT('openemr-task-settings:', SHA1(DATABASE()))) AS holder", 'holder');
        return is_scalar($holder) ? (string)$holder : null;
    }

    /** This connection's id. */
    private function connection(): string
    {
        $id = QueryUtils::fetchSingleValue('SELECT CONNECTION_ID() AS id', 'id');
        return is_scalar($id) ? (string)$id : '';
    }
}
