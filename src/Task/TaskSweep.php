<?php

/**
 * The task list's background service (background_services row Task_Sweep): escalates overdue
 * tasks as their queues say, and makes the next copy of repeating tasks closed somewhere other
 * than the task list, such as through the FHIR API.
 *
 * Each change is written at the version the sweep read, so a person's change made meanwhile wins
 * and the task is looked at again on the next run.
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
use OpenEMR\Events\Task\TaskChangedEvent;
use OpenEMR\Services\TaskService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class TaskSweep
{
    /** The most tasks one run changes of each kind; the rest wait for the next run. */
    public const BATCH = 200;

    public function __construct(
        private TaskStore $tasks,
        private TaskSweepQueries $queries,
        private TaskManager $manager,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** The background service's entry point: builds the sweep and runs it once. */
    public static function runBackgroundService(): void
    {
        $list = new TaskRepository();
        $store = new TaskService();
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $clock = ServiceContainer::getClock();
        $logger = ServiceContainer::getLogger();
        $report = (new self($store, $list, new TaskManager($store, $list, $dispatcher, $clock), $dispatcher, $clock, $logger))->run();
        if (array_sum($report) > 0) {
            $logger->info('Task sweep: run finished', $report);
        }
    }

    /**
     * Runs once, and says how many tasks it escalated and repeated.
     *
     * @return array{escalated: int, repeated: int}
     */
    public function run(): array
    {
        return [
            'escalated' => $this->escalate(),
            'repeated' => $this->repeat(),
        ];
    }

    /** Escalates the overdue tasks whose queues say to, one step each. */
    private function escalate(): int
    {
        $now = $this->clock->now();
        $count = 0;
        foreach ($this->queries->dueForEscalation($now, self::BATCH) as $task) {
            $fields = $task->fields($now);
            if ($fields === null) {
                continue;
            }
            if (!$this->tasks->update($task->uuid, $fields, null, $task->version, null, null, TaskAutoReason::Escalated->value)) {
                // Changed since it was read: the next run looks again.
                continue;
            }
            $count++;
            $this->dispatcher->dispatch(
                new TaskChangedEvent($task->uuid, $task->patientId, $task->status->value, $fields['status'] ?? $task->status->value, null),
                TaskChangedEvent::EVENT_NAME
            );
        }
        return $count;
    }

    /** Makes the next copy of repeating tasks closed somewhere other than the task list. */
    private function repeat(): int
    {
        $count = 0;
        foreach ($this->queries->closedRepeating(self::BATCH) as $uuid) {
            try {
                $count += $this->manager->repeatClosed($uuid) ? 1 : 0;
            } catch (\DomainException $e) {
                // Its patient is gone, so there is no one to repeat it for.
                $this->logger->warning('Task sweep: a repeating task could not be repeated', ['task' => $uuid, 'exception' => $e]);
            }
        }
        return $count;
    }
}
