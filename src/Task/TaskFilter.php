<?php

/**
 * What the task list is asked to show, parsed from its query string.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use Symfony\Component\HttpFoundation\InputBag;

final readonly class TaskFilter
{
    /** The longest queue id task.queue keeps. */
    public const QUEUE_MAX = 63;

    /** The longest search the list takes. */
    public const SEARCH_MAX = 100;

    public function __construct(
        public TaskScope $scope = TaskScope::Inbox,
        public TaskStatusFilter $status = TaskStatusFilter::Open,
        public TaskDueFilter $due = TaskDueFilter::Any,
        public ?string $queue = null,
        public ?int $patientId = null,
        // Only tasks new to the user: changed by someone else since they last saw them.
        public bool $onlyNew = false,
        // Words to find in what a task asks for, or in its patient's name or ID.
        public ?string $search = null,
        public TaskSort $sort = TaskSort::Priority,
        // Only tasks closed by someone else in the last two weeks: the updates on tasks the user asked for.
        public bool $onlyUpdates = false,
    ) {
    }

    /**
     * The filter a query string names. Anything it doesn't recognize is left at the default, so a
     * stale or hand-edited link still lists something sensible.
     *
     * @param InputBag<covariant bool|float|int|string|null> $query
     */
    public static function fromQuery(InputBag $query): self
    {
        // Read whole: InputBag's getters throw on an array (?queue[]=x) or a pid that isn't a number.
        $values = $query->all();
        $text = static fn(string $key): string => is_string($values[$key] ?? null) ? trim($values[$key]) : '';
        $queue = $text('queue');
        $pid = $text('pid');
        $search = $text('q');
        return new self(
            TaskScope::tryFrom($text('scope')) ?? TaskScope::Inbox,
            TaskStatusFilter::tryFrom($text('status')) ?? TaskStatusFilter::Open,
            TaskDueFilter::tryFrom($text('due')) ?? TaskDueFilter::Any,
            // Any id the Task Queues list has, spaces and digits included; the query binds it.
            $queue !== '' && mb_strlen($queue) <= self::QUEUE_MAX ? $queue : null,
            self::positiveId($pid),
            $text('unread') === '1',
            $search !== '' && mb_strlen($search) <= self::SEARCH_MAX ? $search : null,
            TaskSort::tryFrom($text('sort')) ?? TaskSort::Priority,
            $text('updates') === '1',
        );
    }

    /**
     * The filter as query parameters, leaving out what is at its default, so the page can post back
     * to the same list and link to it.
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return array_filter([
            'scope' => $this->scope === TaskScope::Inbox ? '' : $this->scope->value,
            'status' => $this->status === TaskStatusFilter::Open ? '' : $this->status->value,
            'due' => $this->due === TaskDueFilter::Any ? '' : $this->due->value,
            'queue' => $this->queue ?? '',
            'pid' => $this->patientId === null ? '' : (string)$this->patientId,
            'unread' => $this->onlyNew ? '1' : '',
            'q' => $this->search ?? '',
            'sort' => $this->sort === TaskSort::Priority ? '' : $this->sort->value,
            'updates' => $this->onlyUpdates ? '1' : '',
        ], static fn(string $value): bool => $value !== '');
    }

    /**
     * Digits naming a positive id that fits an int (leading zeros allowed: 007 is 7), or null: a
     * value past PHP_INT_MAX isn't clamped to a different patient.
     */
    private static function positiveId(string $value): ?int
    {
        if (!ctype_digit($value)) {
            return null;
        }
        $id = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($id) ? $id : null;
    }
}
