<?php

/**
 * The task list's filter, read from its query string and written back for its links.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\NewTask;
use OpenEMR\Task\TaskDueFilter;
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskScope;
use OpenEMR\Task\TaskSort;
use OpenEMR\Task\TaskStatusFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

#[Group('isolated')]
final class TaskFilterTest extends TestCase
{
    #[Test]
    public function aBareListIsTheOpenTasksInTheInbox(): void
    {
        $filter = TaskFilter::fromQuery(new InputBag([]));
        self::assertEquals(new TaskFilter(), $filter);
        self::assertSame(TaskScope::Inbox, $filter->scope);
        self::assertSame(TaskStatusFilter::Open, $filter->status);
        self::assertSame([], $filter->toQuery(), 'defaults are left out of links');
    }

    #[Test]
    public function aFilterRoundTripsThroughItsQuery(): void
    {
        $filter = new TaskFilter(TaskScope::All, TaskStatusFilter::Closed, TaskDueFilter::Overdue, 'front_desk', 42, true, 'mri report', TaskSort::Due);
        $query = $filter->toQuery();
        self::assertSame(
            ['scope' => 'all', 'status' => 'closed', 'due' => 'overdue', 'queue' => 'front_desk', 'pid' => '42', 'unread' => '1', 'q' => 'mri report', 'sort' => 'due'],
            $query
        );
        self::assertEquals($filter, TaskFilter::fromQuery(new InputBag($query)));
    }

    #[Test]
    public function whatItDoesNotRecognizeIsLeftAtTheDefault(): void
    {
        $filter = TaskFilter::fromQuery(new InputBag([
            'scope' => 'everyone-else',
            'status' => 'sort-of',
            'due' => 'yesterday',
            'queue' => str_repeat('q', 64),
            'pid' => '-3',
        ]));
        self::assertEquals(new TaskFilter(), $filter);
        self::assertEquals(new TaskFilter(), TaskFilter::fromQuery(new InputBag(['pid' => 'abc'])), 'a pid that is not a number');
        self::assertEquals(new TaskFilter(), TaskFilter::fromQuery(new InputBag(['pid' => '9223372036854775808'])), 'a pid past the largest int');
        self::assertEquals(new TaskFilter(), TaskFilter::fromQuery(new InputBag(['pid' => '000'])), 'zero, however written');
        self::assertSame(7, TaskFilter::fromQuery(new InputBag(['pid' => '007']))->patientId, 'leading zeros');
    }

    /** A stale or hand-edited link with arrays in it lists the defaults rather than failing. */
    #[Test]
    public function arraysInTheQueryAreLeftAtTheDefault(): void
    {
        $query = new InputBag();
        $query->set('queue', ['x']);
        $query->set('pid', ['3']);
        $query->set('scope', ['all']);
        self::assertEquals(new TaskFilter(), TaskFilter::fromQuery($query));
    }

    /** Any id the Task Queues list can hold is a queue to filter by. */
    /** A search too long to be one, or a sort it doesn't know, is left at the default. */
    #[Test]
    public function aSearchAndASortAreReadWithinTheirLimits(): void
    {
        self::assertSame('mri', TaskFilter::fromQuery(new InputBag(['q' => '  mri  ']))->search);
        self::assertNull(TaskFilter::fromQuery(new InputBag(['q' => str_repeat('a', TaskFilter::SEARCH_MAX + 1)]))->search);
        self::assertSame(TaskSort::Patient, TaskFilter::fromQuery(new InputBag(['sort' => 'patient']))->sort);
        self::assertSame(TaskSort::Priority, TaskFilter::fromQuery(new InputBag(['sort' => 'whim']))->sort);
    }

    #[Test]
    public function queueIdsWithSpacesAndDigitsAreKept(): void
    {
        self::assertSame('Front Desk', TaskFilter::fromQuery(new InputBag(['queue' => 'Front Desk']))->queue);
        self::assertSame('123', TaskFilter::fromQuery(new InputBag(['queue' => '123']))->queue);
    }

    /**
     * @return array<string, array{\Closure(): NewTask}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function newTasksRefused(): array
    {
        $uuid = '95e8d830-3068-48cf-930a-2fefb18c2bcf';
        return [
            'no description' => [static fn(): NewTask => new NewTask('   ')],
            'too long' => [static fn(): NewTask => new NewTask(str_repeat('x', 10001))],
            'a patient id that is not one' => [static fn(): NewTask => new NewTask('Call the patient', patientId: 0)],
            'an owner id that is not one' => [static fn(): NewTask => new NewTask('Call the patient', ownerUserId: -1)],
            'a focus without its uuid' => [static fn(): NewTask => new NewTask('Call the patient', focusType: 'Encounter')],
            'a focus of a type tasks do not follow' => [static fn(): NewTask => new NewTask('Call the patient', focusType: 'Patient', focusUuid: $uuid)],
            'a focus uuid that is not a uuid' => [static fn(): NewTask => new NewTask('Call the patient', focusType: 'Encounter', focusUuid: 'enc-1')],
        ];
    }

    /**
     * @param \Closure(): NewTask $build
     */
    #[Test]
    #[DataProvider('newTasksRefused')]
    public function aNewTaskThatCannotBeStoredIsRefused(\Closure $build): void
    {
        $this->expectException(\DomainException::class);
        $build();
    }

    #[Test]
    public function aNewTaskCanFollowUpOnARecord(): void
    {
        $task = new NewTask('Review the result', 7, TaskPriority::Stat, null, null, 'nursing', 'DiagnosticReport', '95e8d830-3068-48cf-930a-2fefb18c2bcf');
        self::assertSame('DiagnosticReport', $task->focusType);
        self::assertSame(TaskPriority::Stat, $task->priority);
    }
}
