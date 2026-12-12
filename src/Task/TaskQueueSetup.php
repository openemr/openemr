<?php

/**
 * A task queue as an administrator sets it up: who works it, and when its overdue tasks escalate.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskQueueSetup
{
    /** The longest wait before escalating: a year. */
    public const MAX_HOURS = 8760;

    /**
     * @param string    $queue              the task_queue option_id
     * @param string    $title              its title
     * @param list<int> $members            users.id of who works it
     * @param ?int      $escalateAfterHours how long a task may be overdue before it is escalated, or null for never
     * @param ?string   $escalateTo         the queue a task still overdue at STAT moves to, or null to leave it
     * @throws \DomainException for a wait out of range, or a queue escalating to itself
     */
    public function __construct(
        public string $queue,
        public string $title,
        public array $members = [],
        public ?int $escalateAfterHours = null,
        public ?string $escalateTo = null,
    ) {
        if ($escalateAfterHours !== null && ($escalateAfterHours < 1 || $escalateAfterHours > self::MAX_HOURS)) {
            throw new \DomainException('A queue escalates after 1 to ' . self::MAX_HOURS . ' hours');
        }
        if ($escalateTo === $queue) {
            throw new \DomainException('A queue does not escalate to itself');
        }
    }
}
