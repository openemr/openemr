<?php

/**
 * Dispatched after a task is moved along, given to someone, rescheduled or noted through
 * OpenEMR\Task\TaskCommands. Listeners read the task again for what it is now.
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

final class TaskChangedEvent extends Event
{
    public const EVENT_NAME = 'task.changed';

    /**
     * @param string  $taskUuid    the task's uuid (FHIR Task.id)
     * @param ?int    $patientId   patient_data.pid, or null for a task for no patient
     * @param string  $oldStatus   its FHIR Task.status before the change
     * @param string  $newStatus   its status after; the same when only its owner, due date or notes changed
     * @param ?int    $actorUserId users.id of who changed it, or null when OpenEMR did on its own
     */
    public function __construct(
        public readonly string $taskUuid,
        public readonly ?int $patientId,
        public readonly string $oldStatus,
        public readonly string $newStatus,
        public readonly ?int $actorUserId,
    ) {
    }

    /** Whether the task's status changed, rather than only its owner, due date or notes. */
    public function statusChanged(): bool
    {
        return $this->oldStatus !== $this->newStatus;
    }
}
