<?php

/**
 * Dispatched by a module when the work it asked for with TaskRequestedEvent is dealt with in the
 * module: the refill was sent, say. Core closes the key's task if it is still open, with the
 * status given, and sets closed.
 *
 *     $event = new TaskResolvedEvent('weno:refill:8812', TaskStatus::Completed);
 *     $dispatcher->dispatch($event, TaskResolvedEvent::EVENT_NAME);
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Task;

use OpenEMR\Services\FHIR\FhirTaskWriteRules;
use OpenEMR\Task\TaskStatus;
use Symfony\Contracts\EventDispatcher\Event;

final class TaskResolvedEvent extends Event
{
    public const EVENT_NAME = 'task.resolved';

    /** Whether core closed a task for the key. */
    public bool $closed = false;

    /**
     * @param string     $key    the key the module asked for the task with
     * @param TaskStatus $status how the work ended: completed, cancelled or failed (or rejected,
     *                           or entered in error); a draft is not an end
     * @throws \DomainException for a status that isn't a final one
     */
    public function __construct(
        public readonly string $key,
        public readonly TaskStatus $status = TaskStatus::Completed,
    ) {
        if (!in_array($status->value, FhirTaskWriteRules::FINAL_STATUSES, true)) {
            throw new \DomainException('A resolved task is closed: completed, cancelled or failed');
        }
    }
}
