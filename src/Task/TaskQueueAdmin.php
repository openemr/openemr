<?php

/**
 * How administrators set up the task queues: who works each one, and when its overdue tasks
 * escalate. TaskRepository stores it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskQueueAdmin
{
    /**
     * Every active queue, in list order, as it is set up.
     *
     * @return list<TaskQueueSetup>
     */
    public function queueSetups(): array;

    /**
     * Replaces a queue's members and escalation, in one transaction. Members who aren't active
     * users are left out.
     *
     * @throws \DomainException when the queue, or the queue it escalates to, isn't an active queue
     */
    public function saveQueueSetup(TaskQueueSetup $setup): void;
}
