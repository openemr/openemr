<?php

/**
 * How the task list is ordered: most pressing first, or by a column the person picks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskSort: string
{
    /** Most pressing first: priority, then the earliest due, then the oldest. */
    case Priority = 'priority';
    /** The earliest due first; tasks with no due date last. */
    case Due = 'due';
    /** The most recently changed first. */
    case Updated = 'updated';
    /** The newest first. */
    case Created = 'created';
    /** By patient's name; office work last. */
    case Patient = 'patient';

    /** The ORDER BY clause, over task t and patient_data p, ending on t.id so the order is stable. */
    public function orderBy(): string
    {
        return 'ORDER BY ' . match ($this) {
            self::Priority => "CASE t.priority WHEN 'stat' THEN 0 WHEN 'asap' THEN 1 WHEN 'urgent' THEN 2 ELSE 3 END,"
                . ' t.due_date IS NULL, t.due_date, t.authored_on IS NULL, t.authored_on, t.id',
            self::Due => 't.due_date IS NULL, t.due_date, t.id',
            self::Updated => 't.last_modified DESC, t.id DESC',
            self::Created => 't.authored_on DESC, t.id DESC',
            self::Patient => 'p.lname IS NULL, p.lname, p.fname, t.id',
        };
    }
}
