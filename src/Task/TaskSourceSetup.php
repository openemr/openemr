<?php

/**
 * Whether OpenEMR opens tasks for one kind of source, and the queue they wait in when no one in
 * particular gets them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskSourceSetup
{
    /**
     * @param ?string $queue a task_queue option_id, or null for none
     */
    public function __construct(
        public TaskSourceKind $kind,
        public bool $enabled,
        public ?string $queue,
    ) {
    }
}
