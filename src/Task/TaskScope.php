<?php

/**
 * Whose tasks the task list shows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskScope: string
{
    /** The person's own tasks, and the tasks no one has taken yet in the queues they work. */
    case Inbox = 'inbox';
    /** Only the tasks the person owns. */
    case Mine = 'mine';
    /** The tasks the person asked for, to follow work handed to someone else. */
    case Requested = 'requested';
    /** Everyone's tasks. */
    case All = 'all';
    /** The inbox's tasks that are snoozed: out of the inbox until the time chosen. */
    case Snoozed = 'snoozed';
}
