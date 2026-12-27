<?php

/**
 * @package OpenEMR
 * @author Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules;

use InvalidArgumentException;

final class PatientReminderScope
{
    /** @throws InvalidArgumentException when the update scope is not a single patient or the clinic */
    public static function validateSinglePatientId(mixed $patientId): void
    {
        if ($patientId === '' || $patientId === null) {
            return;
        }
        if (
            !is_int($patientId) && !is_string($patientId)
            || !ctype_digit((string) $patientId)
            || (int) $patientId <= 0
        ) {
            throw new InvalidArgumentException('Expected one positive patient ID');
        }
    }

    /** @return array<string, int> */
    public static function emptyUpdateLog(): array
    {
        return [
            'total_active_actions' => 0,
            'total_pre_active_reminders' => 0,
            'total_pre_unsent_reminders' => 0,
            'total_post_active_reminders' => 0,
            'total_post_unsent_reminders' => 0,
            'number_new_reminders' => 0,
            'number_updated_reminders' => 0,
            'number_inactivated_reminders' => 0,
            'number_unchanged_reminders' => 0,
        ];
    }

    /**
     * @param int|string|array<array-key, int|string> $patientIds
     * @return list<int|string>
     */
    public static function patientIds(int|string|array $patientIds): array
    {
        return is_array($patientIds) ? array_values($patientIds) : explode(',', (string) $patientIds);
    }
}
