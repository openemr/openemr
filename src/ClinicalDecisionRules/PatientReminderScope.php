<?php

/**
 * Parses the patient scope of a patient reminder update.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules;

use InvalidArgumentException;

final class PatientReminderScope
{
    /** @throws InvalidArgumentException when the update scope is not a single patient or the clinic */
    public static function parseLegacyPatientId(mixed $patientId): ?int
    {
        if (!is_int($patientId) && !is_string($patientId) && $patientId !== null) {
            throw new InvalidArgumentException('Expected one positive patient ID');
        }
        return self::parseSinglePatientId($patientId);
    }

    /** @throws InvalidArgumentException when the update scope is not a single patient or the clinic */
    public static function parseSinglePatientId(int|string|null $patientId): ?int
    {
        if ($patientId === '' || $patientId === null) {
            return null;
        }
        if (is_string($patientId)) {
            if (!ctype_digit($patientId)) {
                throw new InvalidArgumentException('Expected one positive patient ID');
            }
            $patientId = ltrim($patientId, '0');
        }
        $parsed = filter_var($patientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsed === false) {
            throw new InvalidArgumentException('Expected one positive patient ID');
        }
        return $parsed;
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
