<?php

/**
 * Opens and closes the tasks OpenEMR keeps on its own, one per source (task.source):
 *
 * - for the task_source rows an administrator turned on: a result waiting for review, for its
 *   ordering provider; something a patient sent for staff review, in the source's queue; a portal
 *   message a patient sent, for the staff member it went to; a patient flag answer ticked as
 *   calling for action, and an answer about to lapse, in the source's queue. Each closes once its
 *   result is marked reviewed, its request is decided or withdrawn, its message is read, answered
 *   or deleted, or its flag's answer changes or is set again.
 * - for modules, through TaskRequestedEvent and TaskResolvedEvent: a refill request from a
 *   pharmacy network, say, keyed by the module's own id for it.
 *
 * The background sweep (TaskSweep) runs the sources; TaskRequestSubscriber passes on modules' events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Database\SqlQueryException;
use Psr\Log\LoggerInterface;

final readonly class TaskAutomation
{
    /** The most of each kind one run opens or closes; the rest wait for the next run. */
    public const BATCH = 200;

    /** A module's key: its own name, a colon, then its id for the work. */
    public const MODULE_KEY = '/^[a-z0-9][a-z0-9_.-]{0,30}:[A-Za-z0-9_.:\-]{1,95}\z/';

    public function __construct(
        private TaskManager $manager,
        private TaskSourceQueries $sources,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Opens tasks for what arrived for each source turned on, closes those whose source was dealt
     * with, and makes urgent a result's routine task once an abnormal value arrives for it; says
     * how many of each.
     *
     * @return array{opened: int, closed: int, raised: int}
     */
    public function run(): array
    {
        $opened = 0;
        $closed = 0;
        foreach ($this->sources->sourceSetups() as $setup) {
            // Tasks opened before a source was turned off still close when their work is done. Closing
            // comes first: a flag answered back just before its old task closed is then found as new
            // below, since the answer's task that kept it from opening is gone.
            foreach ($this->sources->resolvedSourceTasks($setup->kind, self::BATCH) as $resolved) {
                try {
                    $ending = $this->endingNow($setup->kind, $resolved);
                    if ($ending !== null) {
                        $closed += $this->manager->closeFor($resolved['uuid'], $ending['status'], $ending['reason']) ? 1 : 0;
                    }
                } catch (SqlQueryException $e) {
                    // Held past the lock wait, say: it stays open, so the next run tries again.
                    $this->logger->warning('Tasks: a task whose work was done could not be closed', ['task' => $resolved['uuid'], 'exception' => $e]);
                }
            }
            // The queue as Lists names it now: a rename that only changes case keeps the source going.
            $queue = $setup->queue === null ? null : $this->sources->activeQueue($setup->queue);
            if ($setup->enabled && $setup->queue !== null && $queue === null) {
                // Its queue was retired: what arrives waits, unread, until an administrator picks another.
                $this->logger->warning('Tasks: an automatic task source waits for a queue', ['source' => $setup->kind->value, 'queue' => $setup->queue]);
            } elseif ($setup->enabled) {
                $active = new TaskSourceSetup($setup->kind, true, $queue, $setup->leadDays);
                $opened += $this->open($active);
                if ($setup->kind === TaskSourceKind::PatientFlag && ($setup->leadDays ?? 0) > 0) {
                    $opened += $this->renew($active);
                }
            }
        }
        $raised = 0;
        foreach ($this->sources->abnormalRoutineResultTasks(self::BATCH) as $uuid) {
            try {
                $raised += $this->manager->raiseFor($uuid, TaskPriority::Urgent, TaskAutoReason::AbnormalResult) ? 1 : 0;
            } catch (SqlQueryException $e) {
                $this->logger->warning('Tasks: a result\'s task could not be made urgent', ['task' => $uuid, 'exception' => $e]);
            }
        }
        return ['opened' => $opened, 'closed' => $closed, 'raised' => $raised];
    }

    /**
     * Acts on a change to a patient's flag as it is saved (PatientFlagChangedEvent), rather than at
     * the next sweep: opens the task its answer calls for, and closes flag tasks the change ends.
     * The change is saved already, so a failure here is logged, not passed on: the sweep finds the
     * change all the same.
     */
    public function flagChanged(int $patientId, int $flagDefinitionId): void
    {
        try {
            $setup = array_find($this->sources->sourceSetups(), static fn(TaskSourceSetup $s): bool => $s->kind === TaskSourceKind::PatientFlag);
            // Turned off, or its queue retired: no task opens, but tasks opened before still close.
            $queue = $setup !== null && $setup->enabled && $setup->queue !== null ? $this->sources->activeQueue($setup->queue) : null;
            // Closed first, as in run(): the answer's task opens once its stale one is gone. Each close
            // is tried on its own, so one the database refuses neither stops the others nor keeps
            // this patient's task from opening; it stays open for the next sweep.
            // Only this patient's: others' wait for the sweep, and don't hold up this save.
            foreach ($this->sources->resolvedFlagTasksFor($patientId) as $resolved) {
                try {
                    $ending = $this->endingNow(TaskSourceKind::PatientFlag, $resolved);
                    if ($ending !== null) {
                        $this->manager->closeFor($resolved['uuid'], $ending['status'], $ending['reason']);
                    }
                } catch (SqlQueryException $e) {
                    $this->logger->warning('Tasks: a task whose work was done could not be closed', ['task' => $resolved['uuid'], 'exception' => $e]);
                }
            }
            $record = $queue === null ? null : $this->sources->flagAnswerRecord($patientId, $flagDefinitionId);
            if ($record !== null) {
                $this->manager->createFor($this->newTask($record, null, new TaskSourceSetup(TaskSourceKind::PatientFlag, true, $queue)), $record->key);
            }
        } catch (\DomainException | SqlQueryException $e) {
            $this->logger->warning('Tasks: a patient flag change could not be acted on now; the next sweep looks again', ['pid' => $patientId, 'exception' => $e]);
        }
    }

    /**
     * Opens the task a module asks for, or finds the one its key already has.
     *
     * @throws \DomainException for a key that isn't a module's, or a task that can't be stored as given
     */
    public function request(string $key, NewTask $task): string
    {
        self::checkModuleKey($key);
        try {
            // createFor() finds the key's task, or the one a request alongside this one just stored.
            return $this->manager->createFor($task, $key);
        } catch (\DomainException $e) {
            // A listener's failure after the task is stored no longer reaches here (TaskManager::tell()
            // reports it as saved with a warning). What can is a refusal while a request alongside
            // this one stored the key's task: that task is open, so the module gets it.
            $uuid = $this->sources->taskForSource($key);
            if ($uuid === null) {
                throw $e;
            }
            $this->logger->warning('Tasks: a module\'s task was refused, but its key already has one', ['key' => $key, 'exception' => $e]);
            return $uuid;
        }
    }

    /**
     * Closes the task a module's key has, when it is still open: done, or cancelled, failed...
     * False when there is none to close.
     *
     * With $repeat false (tasks turned off), a repeating task's next occurrence waits for the sweep.
     *
     * @throws \DomainException for a key that isn't a module's
     */
    public function resolve(string $key, TaskStatus $status, bool $repeat = true): bool
    {
        self::checkModuleKey($key);
        $uuid = $this->sources->taskForSource($key);
        if ($uuid === null) {
            return false;
        }
        try {
            return $this->manager->closeFor($uuid, $status, TaskAutoReason::SourceResolved, $repeat);
        } catch (\DomainException $e) {
            // A listener's failure after the close no longer reaches here (TaskManager::tell() reports
            // it as saved with a warning). A refusal while the task was closed by another request
            // leaves it closed all the same.
            if ($this->manager->isOpen($uuid) !== false) {
                throw $e;
            }
            $this->logger->warning('Tasks: a module\'s close was refused, but the task is closed', ['key' => $key, 'exception' => $e]);
            return true;
        }
    }

    /**
     * Opens a task for each new record of a source, then moves its cursor past them. A record the
     * database refuses is logged and left for the next sweep, and the rest go on.
     */
    private function open(TaskSourceSetup $setup): int
    {
        $opened = 0;
        $lastId = null;
        $waits = false;
        $failed = false;
        foreach ($this->sources->newSourceRecords($setup->kind, self::BATCH) as $record) {
            $before = $lastId;
            $lastId = $record->id;
            if ($this->sources->taskForSource($record->key) !== null) {
                continue;
            }
            try {
                try {
                    $this->manager->createFor($this->newTask($record, $record->ownerUserId, $setup), $record->key);
                } catch (\DomainException $e) {
                    if ($record->ownerUserId === null) {
                        throw $e;
                    }
                    // Its provider left since it was read: it waits in the queue instead.
                    $this->manager->createFor($this->newTask($record, null, $setup), $record->key);
                }
                $opened++;
            } catch (\DomainException $e) {
                if ($setup->queue !== null && $this->sources->activeQueue($setup->queue) === null) {
                    // Its queue was retired since the run began: this and what follows wait, unread,
                    // until an administrator picks another queue, as they do when the run finds it retired.
                    $this->logger->warning('Tasks: an automatic task source waits for a queue', ['source' => $setup->kind->value, 'queue' => $setup->queue]);
                    $lastId = $before;
                    $waits = true;
                    break;
                }
                // Its patient is gone since: it is skipped, not retried forever.
                $this->logger->warning('Tasks: no task could be opened for a source', ['source' => $record->key, 'exception' => $e]);
            } catch (SqlQueryException $e) {
                // The insert rolled back, so nothing of it is stored. The others go on, and this one
                // is read again by the next sweep, since the cursor keeps the rows to read again.
                $this->logger->warning('Tasks: the database refused a task for a source; the next sweep tries again', ['source' => $record->key, 'exception' => $e]);
                $failed = true;
            }
        }
        // Every sweep moves the cursor, even past nothing, so the rows read again are only those
        // since the sweep before. One that waits for a queue, or that the database refused a task
        // for, keeps the rows it had to read again, so they are read again next time.
        if (!$waits && !$failed) {
            $this->sources->advanceSource($setup->kind, $lastId ?? 0);
        } elseif ($lastId !== null) {
            $this->sources->advanceSource($setup->kind, $lastId, false);
        }
        return $opened;
    }

    /**
     * Opens a task to renew each patient flag answer about to lapse, in the source's queue. One the
     * database refuses is logged and left for the next sweep.
     */
    private function renew(TaskSourceSetup $setup): int
    {
        $opened = 0;
        foreach ($this->sources->flagRenewals($setup->leadDays ?? 0, self::BATCH) as $record) {
            try {
                $this->manager->createFor($this->newTask($record, null, $setup), $record->key);
                $opened++;
            } catch (\DomainException | SqlQueryException $e) {
                $this->logger->warning('Tasks: no task could be opened to renew a patient flag', ['source' => $record->key, 'exception' => $e]);
            }
        }
        return $opened;
    }

    /**
     * The task for a record: for someone in particular, theirs; otherwise it waits in the source's queue.
     *
     * @throws \DomainException for a task that can't be stored as given
     */
    private function newTask(TaskSourceRecord $record, ?int $ownerUserId, TaskSourceSetup $setup): NewTask
    {
        return new NewTask(
            $record->description,
            $record->patientId,
            $record->priority,
            null,
            $ownerUserId,
            $ownerUserId === null ? $setup->queue : null,
            $record->focusType,
            $record->focusUuid,
        );
    }

    /**
     * How a task found dealt with ends, just before it is closed; null to leave it open. A patient's
     * flag can change again after the tasks to close were read: answered back, its task stays open;
     * cleared, a renewal ends as changed, not renewed. A portal message read and then deleted ends
     * as deleted. Results and requests only move on, so they aren't read again.
     *
     * @param array{uuid: string, status: TaskStatus, reason: TaskAutoReason} $resolved
     * @return ?array{status: TaskStatus, reason: TaskAutoReason}
     */
    private function endingNow(TaskSourceKind $kind, array $resolved): ?array
    {
        return $kind === TaskSourceKind::PatientFlag || $kind === TaskSourceKind::PortalMessage
            ? $this->sources->currentEnding($kind, $resolved['uuid'])
            : ['status' => $resolved['status'], 'reason' => $resolved['reason']];
    }

    /** @throws \DomainException for a key that isn't a module's */
    private static function checkModuleKey(string $key): void
    {
        if (preg_match(self::MODULE_KEY, $key) !== 1 || TaskSourceKind::isCoreKey($key)) {
            throw new \DomainException('A module names its task by its own name, a colon and its id for the work');
        }
    }
}
