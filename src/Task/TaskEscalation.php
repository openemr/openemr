<?php

/**
 * An overdue task its queue says to escalate, and the step it takes: its priority goes up one,
 * and once it is STAT, it moves to the queue its queue escalates to, waiting to be taken again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskEscalation
{
    private const DB_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param string  $uuid       the task's uuid
     * @param int     $version    its version when read, so a change made since wins
     * @param ?int    $patientId  patient_data.pid, or null
     * @param TaskStatus   $status   its status: open, and not on hold
     * @param TaskPriority $priority its priority
     * @param string  $queue      the queue whose setting escalates it
     * @param ?string $escalateTo the queue that setting moves a STAT task to, or null
     */
    public function __construct(
        public string $uuid,
        public int $version,
        public ?int $patientId,
        public TaskStatus $status,
        public TaskPriority $priority,
        public string $queue,
        public ?string $escalateTo,
    ) {
    }

    /**
     * The task's fields after this step, with when it was escalated, or null when there is no
     * step left: STAT already, and nowhere to move it.
     *
     * @return ?array<string, ?string>
     */
    public function fields(\DateTimeImmutable $now): ?array
    {
        $at = $now->format(self::DB_FORMAT);
        if ($this->priority !== TaskPriority::Stat) {
            return ['priority' => $this->priority->raised()->value, 'escalated_at' => $at];
        }
        if ($this->escalateTo === null || $this->escalateTo === $this->queue) {
            return null;
        }
        // Off whoever had it, into the next queue, to be taken again.
        return [
            'queue' => $this->escalateTo,
            'owner_type' => null,
            'owner_uuid' => null,
            'status' => TaskStatus::Requested->value,
            'escalated_at' => $at,
        ];
    }
}
