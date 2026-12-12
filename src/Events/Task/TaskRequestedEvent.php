<?php

/**
 * Dispatched by a module that needs staff to do something: a refill request from a pharmacy
 * network, a result its interface received, a write it holds for review. Core opens one task for
 * the key and sets taskUuid; dispatching again with the same key finds that task rather than
 * opening another. When the work is dealt with in the module, it dispatches TaskResolvedEvent.
 *
 *     $event = new TaskRequestedEvent('weno:refill:8812', new NewTask('Refill request: lisinopril 10 mg', $pid, queue: 'nursing'));
 *     $dispatcher->dispatch($event, TaskRequestedEvent::EVENT_NAME);
 *     $taskUuid = $event->taskUuid;
 *
 * The key is the module's own name, a colon and its id for the work (TaskAutomation::MODULE_KEY).
 * Core's own keys (result:, app-request:, portal-request:) aren't a module's to use. A key or task
 * that can't be stored leaves taskUuid null and sets refusal.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Task;

use OpenEMR\Task\NewTask;
use Symfony\Contracts\EventDispatcher\Event;

final class TaskRequestedEvent extends Event
{
    public const EVENT_NAME = 'task.requested';

    /** The task opened or found for the key, once core has handled the event. */
    public ?string $taskUuid = null;

    /** Why no task was opened, when none was: a bad key, or a patient, owner or queue that doesn't exist. */
    public ?string $refusal = null;

    /**
     * @param string  $key  the module's own key for the work, such as weno:refill:8812
     * @param NewTask $task what the task is to say, and for whom
     */
    public function __construct(
        public readonly string $key,
        public readonly NewTask $task,
    ) {
    }
}
