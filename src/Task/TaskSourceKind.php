<?php

/**
 * What OpenEMR opens tasks for on its own, as task_source rows an administrator turns on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

enum TaskSourceKind: string
{
    /** A result waiting for review (procedure_report.review_status received): for the ordering provider. */
    case Result = 'result';

    /** Something a patient sent for staff review, from the portal or an app (patient_review_request pending). */
    case PatientRequest = 'patient-request';

    /**
     * The task.source prefixes its tasks use. A patient's request is keyed by where staff review
     * it: an app's write on the Patient App Submissions page, anything else on the portal dashboard.
     *
     * @return list<string>
     */
    public function prefixes(): array
    {
        return match ($this) {
            self::Result => ['result:'],
            self::PatientRequest => ['app-request:', 'portal-request:'],
        };
    }

    /** Whether a task.source key is one of OpenEMR's own, which modules may not use: a source's, or a repeat's. */
    public static function isCoreKey(string $key): bool
    {
        if (str_starts_with($key, TaskManager::REPEAT_PREFIX)) {
            return true;
        }
        foreach (self::cases() as $kind) {
            foreach ($kind->prefixes() as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }
}
