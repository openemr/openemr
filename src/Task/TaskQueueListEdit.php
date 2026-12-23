<?php

/**
 * A save or delete of the Task Queues list in Admin > Lists, made to wait for a task sweep that is
 * running: the sweep reads that list, and a queue retired partway through a sweep could still have a
 * task escalated into it. Other lists, and other list editor actions, go ahead untouched.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final class TaskQueueListEdit
{
    private bool $held = false;

    /**
     * @param TaskSettingsLock $lock the lock the sweep holds while it runs
     * @param \Closure(string): bool $isTaskQueueList whether a list id is the Task Queues list, as the database matches it
     * @param \Closure(callable(): void): void $atShutdown runs its callable however the page ends
     */
    public function __construct(
        private readonly TaskSettingsLock $lock,
        private readonly \Closure $isTaskQueueList,
        private readonly \Closure $atShutdown,
    ) {
    }

    /** The list editor's: the named lock, the database's own match, and PHP's shutdown functions. */
    public static function forListEditor(): self
    {
        return new self(
            new NamedTaskSettingsLock(),
            NamedTaskSettingsLock::isTaskQueueList(...),
            static function (callable $release): void {
                register_shutdown_function($release);
            },
        );
    }

    /**
     * Before a list editor action: for a save or delete of the Task Queues list, waits for a sweep
     * that is running and holds the lock until end(), or until the page ends however it ends
     * (including a legacy SQL error's exit), so a persistent connection doesn't keep it. Call it
     * before the checksum check, so two saves that waited on the same sweep are still compared in turn.
     *
     * @param string $action the form's formaction
     * @param string $editedListId the list being edited, which a save writes
     * @param string $deletedListId the list a delete names
     * @return bool false when the sweep still holds the settings and the action must not go ahead
     */
    public function begin(string $action, string $editedListId, string $deletedListId): bool
    {
        $listId = match ($action) {
            'save' => $editedListId,
            'deletelist' => $deletedListId,
            default => null,
        };
        if ($listId === null || !($this->isTaskQueueList)($listId)) {
            return true;
        }
        if (!$this->lock->acquire(TaskSettingsLock::SAVE_WAIT)) {
            return false;
        }
        $this->held = true;
        ($this->atShutdown)($this->end(...));
        return true;
    }

    /** Lets the lock go once the action is done, so the next sweep needn't wait for the page to finish. */
    public function end(): void
    {
        if ($this->held) {
            $this->held = false;
            $this->lock->release();
        }
    }
}
