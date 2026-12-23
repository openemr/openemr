<?php

/**
 * TaskService::atomically() commits a task and the writes made with it together, or rolls all of
 * them back, its uuid registration included, when the work throws.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\TaskService;
use OpenEMR\Task\TaskOvertakenException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskServiceAtomicallyTest extends TestCase
{
    private const MARK = 'test-fixture task atomically probe';

    private TaskService $service;

    /** @var list<string> uuids of the tasks a test made, removed afterwards */
    private array $made = [];

    /** @var list<int> ids of the tasks a test made, so history left behind is found without the task row */
    private array $madeIds = [];

    protected function setUp(): void
    {
        $this->service = new TaskService();
    }

    /** Removes what a test left: its tasks, their history and uuid registrations. */
    protected function tearDown(): void
    {
        foreach ($this->madeIds as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM task_note WHERE task_id = ?', [$id]);
        }
        foreach ($this->made as $uuid) {
            $bytes = UuidRegistry::uuidToBytes($uuid);
            QueryUtils::sqlStatementThrowException('DELETE n FROM task_note AS n JOIN task AS t ON t.id = n.task_id WHERE t.uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE FROM task WHERE uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE FROM uuid_registry WHERE uuid = ?', [$bytes]);
        }
    }

    /** A task inserted in work that then throws is gone, with its history and its uuid registration. */
    #[Test]
    public function workThatThrowsLeavesNothingBehind(): void
    {
        $uuid = null;
        $caught = null;
        try {
            $this->service->atomically(function () use (&$uuid): never {
                $uuid = $this->service->insert(['status' => 'requested', 'intent' => 'order', 'description' => self::MARK], null, null);
                $this->made[] = $uuid;
                // Taken inside the work: after the rollback the task row is gone, and its id with it.
                $this->madeIds[] = $this->taskId($uuid);
                throw new TaskOvertakenException('The clear missed');
            });
        } catch (TaskOvertakenException $e) {
            $caught = $e->getMessage();
        }

        self::assertSame('The clear missed', $caught, 'the exception reaches the caller');
        self::assertIsString($uuid);
        self::assertCount(1, $this->madeIds);
        self::assertSame([0, 0, 0], $this->counts($uuid, $this->madeIds[0]), 'task, history and uuid registration are rolled back');
    }

    /** Work that finishes commits the task and what was written with it. */
    #[Test]
    public function workThatFinishesIsCommittedTogether(): void
    {
        $uuid = $this->service->atomically(function (): string {
            $uuid = $this->service->insert(['status' => 'requested', 'intent' => 'order', 'description' => self::MARK], null, null);
            $this->made[] = $uuid;
            self::assertTrue($this->service->update($uuid, ['priority' => 'urgent'], null, 1));
            return $uuid;
        });

        $this->madeIds[] = $this->taskId($uuid);
        $counts = $this->counts($uuid, $this->madeIds[0]);
        self::assertSame(1, $counts[0]);
        self::assertGreaterThan(0, $counts[1], 'its history went in with it');
        self::assertSame(1, $counts[2]);
        self::assertSame('2', $this->version($uuid), 'the update went in with it');
    }

    /**
     * The task's rows and uuid registrations for its uuid, and history rows for its id. History is
     * counted by the id, not through the task, so history that outlived a rolled-back task still shows.
     *
     * @return array{int, int, int}
     */
    private function counts(string $uuid, int $taskId): array
    {
        $bytes = UuidRegistry::uuidToBytes($uuid);
        $count = static function (string $sql, int|string $bind): int {
            $n = QueryUtils::fetchSingleValue($sql, 'n', [$bind]);
            return is_numeric($n) ? (int)$n : -1;
        };
        return [
            $count('SELECT COUNT(*) AS n FROM task WHERE uuid = ?', $bytes),
            $count('SELECT COUNT(*) AS n FROM task_note WHERE task_id = ?', $taskId),
            $count('SELECT COUNT(*) AS n FROM uuid_registry WHERE uuid = ?', $bytes),
        ];
    }

    /** The id of the task with this uuid, as stored now. */
    private function taskId(string $uuid): int
    {
        $id = QueryUtils::fetchSingleValue('SELECT id FROM task WHERE uuid = ?', 'id', [UuidRegistry::uuidToBytes($uuid)]);
        self::assertIsNumeric($id, 'the task is stored');
        return (int)$id;
    }

    /** The task's version as stored. */
    private function version(string $uuid): string
    {
        $version = QueryUtils::fetchSingleValue('SELECT version FROM task WHERE uuid = ?', 'version', [UuidRegistry::uuidToBytes($uuid)]);
        return is_scalar($version) ? (string)$version : '';
    }
}
