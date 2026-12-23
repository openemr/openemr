<?php

/**
 * How one queue's work stands, for the Task report: what is open, waiting, overdue and how old,
 * and what was done lately and how fast.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskQueueFigures
{
    /**
     * @param ?string $queue          the task_queue option_id; null for tasks in no queue
     * @param string  $title          the queue's title
     * @param int     $open           open tasks
     * @param int     $waiting        open tasks no one has taken
     * @param int     $overdue        open tasks past due
     * @param ?\DateTimeImmutable $oldestOpen when the oldest open task was made
     * @param int     $done           tasks done in the last REPORT_DAYS days
     * @param ?float  $hoursToDone    how long those took on average, from made to done, in hours
     */
    public function __construct(
        public ?string $queue,
        public string $title,
        public int $open,
        public int $waiting,
        public int $overdue,
        public ?\DateTimeImmutable $oldestOpen,
        public int $done,
        public ?float $hoursToDone,
    ) {
    }
}
