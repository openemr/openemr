<?php

/**
 * What the background sweep (TaskSweep) looks for: overdue tasks to escalate, and repeating tasks
 * closed somewhere other than the task list. TaskRepository answers it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskSweepQueries
{
    /**
     * Open staff tasks, not on hold, overdue for longer than their queue allows since they were
     * due or last escalated, that have a step left to take. Most overdue first.
     *
     * @return list<TaskEscalation>
     */
    public function dueForEscalation(\DateTimeImmutable $now, int $limit): array;

    /**
     * The uuids of closed tasks still marked as repeating: their next copy hasn't been made.
     *
     * @return list<string>
     */
    public function closedRepeating(int $limit): array;
}
