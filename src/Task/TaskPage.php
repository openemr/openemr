<?php

/**
 * The tasks one view of the task list shows, and how many matched in all.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskPage
{
    /**
     * @param list<TaskSummary> $rows  the tasks shown, most pressing first
     * @param int               $total how many matched; more than count($rows) when the view was cut off
     * @param list<string>      $unread the uuids of the rows that are new to the user: changed by someone else since they last saw them
     */
    public function __construct(public array $rows, public int $total, public array $unread = [])
    {
    }
}
