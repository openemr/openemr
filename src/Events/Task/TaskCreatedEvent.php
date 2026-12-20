<?php

/**
 * Dispatched after a task is created from the task list or by core or a module through
 * OpenEMR\Task\TaskCommands, so listeners can act on new work: notify its owner, file it, count it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Task;

use Symfony\Contracts\EventDispatcher\Event;

final class TaskCreatedEvent extends Event
{
    public const EVENT_NAME = 'task.created';

    /**
     * @param string  $taskUuid    the new task's uuid (FHIR Task.id)
     * @param ?int    $patientId   patient_data.pid, or null for a task for no patient
     * @param ?int    $ownerUserId users.id of whom it was given to, or null when it waits in a queue
     * @param ?string $queue       the task_queue option_id it waits in
     * @param ?int    $actorUserId users.id of who created it, or null when OpenEMR did on its own
     */
    public function __construct(
        public readonly string $taskUuid,
        public readonly ?int $patientId,
        public readonly ?int $ownerUserId,
        public readonly ?string $queue,
        public readonly ?int $actorUserId,
    ) {
    }
}
