<?php

/**
 * How far a user's ACL lets them go with one kind of task, as the ACL's return values say: view,
 * addonly (add but not change) or write.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskAccessLevel
{
    case None;
    case View;
    case Add;
    case Change;

    /** Whether the tasks can be listed and read. */
    public function sees(): bool
    {
        return $this !== self::None;
    }

    /** Whether a task, or a note on one, can be added. */
    public function adds(): bool
    {
        return $this === self::Add || $this === self::Change;
    }

    /** Whether a task can be taken, moved along, handed off or rescheduled. */
    public function changes(): bool
    {
        return $this === self::Change;
    }
}
