<?php

/**
 * Which tasks the task list shows by when they are due.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskDueFilter: string
{
    case Any = 'any';
    /** Open and past due. */
    case Overdue = 'overdue';
    /** Due today, or past due and still open. */
    case Today = 'today';
}
