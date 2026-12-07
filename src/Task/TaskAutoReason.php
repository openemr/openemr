<?php

/**
 * Why OpenEMR changed a task on its own, kept with the change in its history (task_note.text).
 * The history shows each one in the reader's language, so the stored value is a code, not text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskAutoReason: string
{
    /** Overdue for longer than its queue allows. */
    case Escalated = 'openemr:escalated';
}
