<?php

/**
 * Opens and closes the tasks modules ask for (TaskRequestedEvent, TaskResolvedEvent), and those
 * a change to a patient's flag calls for (PatientFlagChangedEvent), through TaskAutomation.
 * Registered in OpenEMR\Core\CoreEventSubscribers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientFlags\PatientFlagChangedEvent;
use OpenEMR\Events\Task\TaskRequestedEvent;
use OpenEMR\Events\Task\TaskResolvedEvent;
use OpenEMR\Services\TaskService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class TaskRequestSubscriber implements EventSubscriberInterface
{
    /**
     * @param ?\Closure(): TaskAutomation $automation builds what opens and closes the tasks, on first use
     * @param ?\Closure(): bool $enabled whether tasks are turned on (TaskFeature); always, when not given
     */
    public function __construct(private ?\Closure $automation = null, private ?\Closure $enabled = null)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            TaskRequestedEvent::EVENT_NAME => 'onRequested',
            TaskResolvedEvent::EVENT_NAME => 'onResolved',
            PatientFlagChangedEvent::EVENT_NAME => 'onFlagChanged',
        ];
    }

    /** Opens the task, or finds the one the key has; a refusal is told back on the event. */
    public function onRequested(TaskRequestedEvent $event): void
    {
        // Each dispatch gets its own answer: none left over from an earlier one with the same event.
        $event->taskUuid = null;
        $event->refusal = null;
        // Turned off, no task is opened; the module hears why. Closing one still works, so a module
        // can tidy up what it opened before.
        if ($this->enabled !== null && !($this->enabled)()) {
            $event->refusal = 'Tasks are turned off';
            return;
        }
        try {
            $event->taskUuid = $this->automation()->request($event->key, $event->task);
        } catch (\DomainException $e) {
            $event->refusal = $e->getMessage();
        }
    }

    /**
     * Closes the key's task when it is still open. With tasks turned off it still closes, but a
     * repeating task's next occurrence waits for the sweep, once they are on again.
     */
    public function onResolved(TaskResolvedEvent $event): void
    {
        try {
            $event->closed = $this->automation()->resolve($event->key, $event->status, $this->enabled === null || ($this->enabled)());
        } catch (\DomainException) {
            $event->closed = false;
        }
    }

    /**
     * Opens the task a patient's new flag answer calls for, and closes the flag tasks the change
     * ends, as the change is saved. Turned off, nothing is opened or closed here; the sweep closes
     * them once tasks are on again.
     */
    public function onFlagChanged(PatientFlagChangedEvent $event): void
    {
        if ($this->enabled !== null && !($this->enabled)()) {
            return;
        }
        $this->automation()->flagChanged($event->pid->value, $event->definitionId->value);
    }

    /** What opens and closes the tasks: the one given, or core's own. */
    private function automation(): TaskAutomation
    {
        if ($this->automation !== null) {
            return ($this->automation)();
        }
        $list = new TaskRepository();
        $store = new TaskService();
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        return new TaskAutomation(
            new TaskManager($store, $list, $dispatcher, ServiceContainer::getClock(), ServiceContainer::getLogger()),
            new TaskSourceRepository($list),
            ServiceContainer::getLogger(),
        );
    }
}
