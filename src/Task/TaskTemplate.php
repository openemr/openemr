<?php

/**
 * A ready-made task staff start from: what it asks for, how pressing it is, where it waits, when
 * it is due and whether it repeats. Administrators set them up on the Task queues page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Services\FHIR\FhirTaskWriteRules;

final readonly class TaskTemplate
{
    /** The longest title task_template.title keeps. */
    public const TITLE_MAX = 63;

    /** The furthest ahead a template's tasks may be due. */
    public const MAX_DUE_DAYS = 3650;

    /**
     * @param ?int    $id      task_template.id; null for one not stored yet
     * @param ?string $queue   the task_queue option_id its tasks wait in
     * @param ?int    $dueDays a task made from it is due this many days later; null for no due date
     * @throws \DomainException for a blank or overlong title or description, or a due day out of range
     */
    public function __construct(
        public ?int $id,
        public string $title,
        public string $description,
        public TaskPriority $priority = TaskPriority::Routine,
        public ?string $queue = null,
        public ?int $dueDays = null,
        public ?TaskRecurrence $recurrence = null,
        public bool $active = true,
    ) {
        if (trim($title) === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new \DomainException('A template needs a title of up to ' . self::TITLE_MAX . ' characters');
        }
        if (trim($description) === '' || mb_strlen($description) > FhirTaskWriteRules::MAX_TEXT) {
            throw new \DomainException('A template says what needs to be done');
        }
        if ($dueDays !== null && ($dueDays < 0 || $dueDays > self::MAX_DUE_DAYS)) {
            throw new \DomainException('A template is due 0 to ' . self::MAX_DUE_DAYS . ' days later');
        }
    }
}
