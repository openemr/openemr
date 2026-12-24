<?php

/**
 * The task list's background service (background_services row Task_Sweep): escalates overdue
 * tasks as their queues say, makes the next copy of repeating tasks closed somewhere other than
 * the task list (such as through the FHIR API), and opens and closes the tasks OpenEMR keeps for
 * results and patients' requests (TaskAutomation).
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
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\FailOpenEventDispatch;
use OpenEMR\Events\Task\TaskChangedEvent;
use OpenEMR\Services\Background\BackgroundServiceDeferredException;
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
        private TaskAutomation $automation,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private TaskSettingsLock $settingsLock,
    ) {
    }

    /** The background service's entry point: builds the sweep and runs it once. */
    public static function runBackgroundService(): void
    {
        // Turned off in Administration > Config > Features > Disable Tasks: nothing to sweep.
        if (!TaskFeature::isOn(OEGlobalsBag::getInstance())) {
            return;
        }
        $list = new TaskRepository();
        $store = new TaskService();
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $clock = ServiceContainer::getClock();
        $logger = ServiceContainer::getLogger();
        $manager = new TaskManager($store, $list, $dispatcher, $clock, $logger);
        $automation = new TaskAutomation($manager, new TaskSourceRepository($list), $logger);
        $report = (new self($store, $list, $manager, $automation, $dispatcher, $clock, $logger, new NamedTaskSettingsLock()))->run();
        if (array_sum($report) > 0) {
            $logger->info('Task sweep: run finished', $report);
        }
    }

    /**
     * Runs once, and says how many tasks it escalated, repeated, opened and closed.
     *
     * The run holds the settings lock throughout and reads the settings only once it has it, so
     * an administrator's change (a source turned on or off, a queue's escalation, a queue retired
     * in Lists) lands wholly before a run or wholly after it, never partway through. While a change
     * is being saved the run is deferred, so the background runner reports it as deferred rather
     * than executed; the next one, five minutes on, does the work.
     *
     * @return array{escalated: int, repeated: int, opened: int, closed: int, raised: int}
     * @throws BackgroundServiceDeferredException while the task settings are being changed
     */
    public function run(): array
    {
        if (!$this->settingsLock->acquire(0)) {
            throw new BackgroundServiceDeferredException('The task settings are being changed');
        }
        try {
            return [
                'escalated' => $this->escalate(),
                'repeated' => $this->repeat(),
            ] + $this->automation->run();
        } finally {
            $this->settingsLock->release();
        }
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
            try {
                if (!$this->tasks->update($task->uuid, $fields, null, $task->version, null, null, TaskAutoReason::Escalated->value)) {
                    // Changed since it was read: the next run looks again.
                    continue;
                }
            } catch (SqlQueryException $e) {
                // Held by someone's edit past the lock wait, say: it stays due, so the next run tries
                // again, and the rest of this run goes on.
                $this->logger->warning('Task sweep: an overdue task could not be escalated', ['task' => $task->uuid, 'exception' => $e]);
                continue;
            }
            $count++;
            // The escalation is saved; a listener that fails is logged, and the sweep goes on.
            FailOpenEventDispatch::dispatch(
                $this->dispatcher,
                $this->logger,
                new TaskChangedEvent($task->uuid, $task->patientId, $task->status->value, $fields['status'] ?? $task->status->value, null),
                TaskChangedEvent::EVENT_NAME,
                ['component' => 'tasks', 'task' => $task->uuid],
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
            } catch (\DomainException | SqlQueryException $e) {
                // Its patient is gone, so there is no one to repeat it for.
                $this->logger->warning('Task sweep: a repeating task could not be repeated', ['task' => $uuid, 'exception' => $e]);
            }
        }
        return $count;
    }
}
