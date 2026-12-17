<?php

/**
 * One line of a task's history: a note someone wrote, or a change made to the task.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskNoteEntry
{
    /**
     * @param string  $kind     note, or the change it records: created, status, owner, queue, priority or due
     * @param ?string $oldValue a change: the value before, shown as the list shows it (a name, not a uuid)
     * @param ?string $newValue a change: the value after, shown the same way
     * @param ?string $text     the note, or why the change was made
     * @param ?string $author   who wrote it or made the change; null for the API or OpenEMR itself
     * @param bool    $byStaff  whether a user here wrote it (task_note.author_id is set), named or not
     */
    public function __construct(
        public \DateTimeImmutable $at,
        public string $kind,
        public ?string $oldValue,
        public ?string $newValue,
        public ?string $text,
        public ?string $author,
        public bool $byStaff = false,
    ) {
    }
}
