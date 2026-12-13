<?php

/**
 * Which tasks the signed-in user may see and work: a patient's tasks are part of the patient's
 * record (patients/med, as the FHIR Task API requires), and tasks for no patient are office work
 * (patients/notes, as Messages requires). A view grant lists them; addonly also adds tasks and
 * notes; write is needed to change one, as for PUT /fhir/Task.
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
    /** Whether the user sees patients' tasks. */
    public bool $patientTasks;

    /** Whether the user sees tasks for no patient. */
    public bool $officeTasks;

    /**
     * @param bool $manageQueues may set up the task queues: who works them and when they escalate (admin/users)
     * @param bool $findsPatients whether the user may search patients (patients/demo), as the
     *   patient finder the new task form opens requires
     */
    public function __construct(
        public TaskAccessLevel $patient,
        public TaskAccessLevel $office,
        public bool $manageQueues = false,
        public bool $findsPatients = true,
    ) {
        $this->patientTasks = $patient->sees();
        $this->officeTasks = $office->sees();
    }

    /** Full access to both kinds, and to the queues' setup, as an administrator has. */
    public static function everything(): self
    {
        return new self(TaskAccessLevel::Change, TaskAccessLevel::Change, true);
    }

    /** The signed-in user's access, from their ACL. */
    public static function forCurrentUser(): self
    {
        return new self(self::level('med'), self::level('notes'), AclMain::aclCheckCore('admin', 'users'), AclMain::aclCheckCore('patients', 'demo'));
    }

    /** Whether the user may see any task at all. */
    public function any(): bool
    {
        return $this->patientTasks || $this->officeTasks;
    }

    /** Whether the user may see a task for this patient, or for none. */
    public function allows(?int $patientId): bool
    {
        return $this->levelFor($patientId)->sees();
    }

    /** Whether the user may add a task, or a note to one, for this patient or for none. */
    public function mayAdd(?int $patientId): bool
    {
        return $this->levelFor($patientId)->adds();
    }

    /** Whether the user may take, move along, hand off or reschedule a task for this patient or for none. */
    public function mayChange(?int $patientId): bool
    {
        return $this->levelFor($patientId)->changes();
    }

    /** The level that governs a task for this patient, or for none. */
    private function levelFor(?int $patientId): TaskAccessLevel
    {
        return $patientId === null ? $this->office : $this->patient;
    }

    /**
     * The user's level for patients/{value}: none unless the plain check passes, so a denial in any
     * group wins as it always has; then write, then addonly, then view.
     */
    private static function level(string $value): TaskAccessLevel
    {
        return match (true) {
            !AclMain::aclCheckCore('patients', $value) => TaskAccessLevel::None,
            AclMain::aclCheckCore('patients', $value, '', 'write') => TaskAccessLevel::Change,
            AclMain::aclCheckCore('patients', $value, '', 'addonly') => TaskAccessLevel::Add,
            default => TaskAccessLevel::View,
        };
    }
}
