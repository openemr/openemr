<?php

/**
 * One result or patient request that gets a task: what the task says, whose it is, and the key
 * that keeps it to one task.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskSourceRecord
{
    /**
     * @param int     $id          the source row's id, for the source's cursor
     * @param string  $key         the task.source key, such as result:12
     * @param ?int    $patientId   patient_data.pid
     * @param ?int    $ownerUserId users.id of who it is for, such as the ordering provider, or null for the queue
     * @param string  $description what it is: the procedure, or the request's summary
     * @param ?string $focusType   the FHIR type of the record it follows up on
     * @param ?string $focusUuid   that record's uuid
     */
    public function __construct(
        public int $id,
        public string $key,
        public ?int $patientId,
        public ?int $ownerUserId,
        public string $description,
        public TaskPriority $priority = TaskPriority::Routine,
        public ?string $focusType = null,
        public ?string $focusUuid = null,
    ) {
    }
}
