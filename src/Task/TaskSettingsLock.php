<?php

/**
 * Keeps the task settings still while the sweep runs: the sweep holds it for its run, and a change
 * to what the sweep reads (the Task queues page, the Task Queues list) waits for it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskSettingsLock
{
    /** How long a change to the settings waits for a sweep that is running, in seconds. */
    public const SAVE_WAIT = 15;

    /** Takes the lock, waiting up to that many seconds (0: not at all); false when it is held elsewhere. */
    public function acquire(int $waitSeconds): bool;

    /** Lets it go, so a change or the next sweep can take it. Never throws: a lock not held is left as it is. */
    public function release(): void;
}
