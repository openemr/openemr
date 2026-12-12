<?php

/**
 * Which tasks the task list shows by where they stand.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskStatusFilter: string
{
    /** Still to be done: TaskStatus::isOpen(). */
    case Open = 'open';
    /** Done, cancelled or otherwise finished. */
    case Closed = 'closed';
    case All = 'all';
}
