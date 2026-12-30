<?php

/**
 * A task someone is creating: what to do, for which patient, who or which queue does it, how
 * soon, and optionally the record it follows up on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\FHIR\FhirTaskWriteRules;

final readonly class NewTask
{
    /**
     * @param string             $description what to do, as the person wrote it
     * @param ?int               $patientId   patient_data.pid, or null for work that isn't one patient's
     * @param ?int               $ownerUserId users.id of who is to do it, or null to leave it in the queue
     * @param ?string            $queue       a task_queue option_id, or null
     * @param ?string            $focusType   a FhirTaskWriteRules::FOCUS_TYPES type the task follows up on
     * @param ?string            $focusUuid   that record's uuid
     * @param ?TaskRecurrence    $recurrence  how often the work repeats, or null for once
     * @param ?int               $recurrenceDay the series' day of the month, for a copy; a new series takes its due date's
     * @throws \DomainException when the task couldn't be stored as given
     */
    public function __construct(
        public string $description,
        public ?int $patientId = null,
        public TaskPriority $priority = TaskPriority::Routine,
        public ?\DateTimeImmutable $due = null,
        public ?int $ownerUserId = null,
        public ?string $queue = null,
        public ?string $focusType = null,
        public ?string $focusUuid = null,
        public ?TaskRecurrence $recurrence = null,
        public ?int $recurrenceDay = null,
    ) {
        if ($due !== null && !self::storable($due)) {
            throw new \DomainException('A task due date is between the years 1000 and 9999');
        }
        if (trim($description) === '') {
            throw new \DomainException('A task needs a description of the work');
        }
        if (mb_strlen($description) > FhirTaskWriteRules::MAX_TEXT) {
            throw new \DomainException('A task description is at most ' . FhirTaskWriteRules::MAX_TEXT . ' characters');
        }
        if ($patientId !== null && $patientId <= 0) {
            throw new \DomainException('A task patient is a positive pid');
        }
        if ($ownerUserId !== null && $ownerUserId <= 0) {
            throw new \DomainException('A task owner is a positive users.id');
        }
        if (($focusType === null) !== ($focusUuid === null)) {
            throw new \DomainException('A task focus needs both its type and its uuid');
        }
        if ($focusType !== null && !in_array($focusType, FhirTaskWriteRules::FOCUS_TYPES, true)) {
            throw new \DomainException('A task can not follow up on a ' . $focusType);
        }
        if ($focusUuid !== null && !UuidRegistry::isValidStringUUID($focusUuid)) {
            throw new \DomainException('A task focus uuid is not a uuid');
        }
    }

    /** Whether a datetime column can hold the moment: the years 1000 to 9999. Outside them it would be lost. */
    public static function storable(\DateTimeImmutable $at): bool
    {
        $year = (int)$at->format('Y');
        return $year >= 1000 && $year <= 9999;
    }
}
