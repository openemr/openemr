<?php

/**
 * How soon a task needs doing: the FHIR R4 request-priority codes, as task.priority stores them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskPriority: string
{
    case Routine = 'routine';
    case Urgent = 'urgent';
    case Asap = 'asap';
    case Stat = 'stat';

    /**
     * The order the task list shows them in, most pressing first. A task with no priority is routine.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Stat => 0,
            self::Asap => 1,
            self::Urgent => 2,
            self::Routine => 3,
        };
    }

    /** One step more pressing, as escalation raises it; STAT is as pressing as it gets. */
    public function raised(): self
    {
        return match ($this) {
            self::Routine => self::Urgent,
            self::Urgent => self::Asap,
            self::Asap, self::Stat => self::Stat,
        };
    }
}
