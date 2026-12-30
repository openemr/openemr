<?php

/**
 * A task the task list created: its uuid, and how telling listeners about it went.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskCreated
{
    /**
     * @param string $uuid the new task's
     * @param TaskWriteOutcome $outcome Done, or DoneListenerFailed when a listener failed after it was saved
     */
    public function __construct(public string $uuid, public TaskWriteOutcome $outcome)
    {
    }
}
