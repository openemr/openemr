<?php

/**
 * Which tasks the signed-in user may see and work: a patient's tasks are part of the patient's
 * record (patients/med, as the FHIR Task API requires), and tasks for no patient are office work
 * (patients/notes, as Messages requires).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Acl\AclMain;

final readonly class TaskAccess
{
    public function __construct(public bool $patientTasks, public bool $officeTasks)
    {
    }

    /** The signed-in user's access, from their ACL. */
    public static function forCurrentUser(): self
    {
        return new self(
            AclMain::aclCheckCore('patients', 'med'),
            AclMain::aclCheckCore('patients', 'notes'),
        );
    }

    /** Whether the user may see any task at all. */
    public function any(): bool
    {
        return $this->patientTasks || $this->officeTasks;
    }

    /** Whether the user may see and work a task for this patient, or for none. */
    public function allows(?int $patientId): bool
    {
        return $patientId === null ? $this->officeTasks : $this->patientTasks;
    }
}
