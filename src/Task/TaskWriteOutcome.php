<?php

/**
 * What came of a change asked of a task from the task list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskWriteOutcome
{
    case Done;
    /**
     * Saved, but something told about it afterwards (an event listener, such as a module's) failed.
     * The change stands; the person is told, so they don't make it again.
     */
    case DoneListenerFailed;
    /** There is no such task, or the user may not see it. */
    case NotFound;
    /** The change isn't one this task can take: its status, its owner, or a missing reason. */
    case NotAllowed;
    /** Someone changed the task since the page showed it; the page shows it again as it is now. */
    case Conflict;

    /** Whether the change was saved, whatever came after it. */
    public function isSaved(): bool
    {
        return match ($this) {
            self::Done, self::DoneListenerFailed => true,
            self::NotFound, self::NotAllowed, self::Conflict => false,
        };
    }
}
