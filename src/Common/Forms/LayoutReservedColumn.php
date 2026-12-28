<?php

/**
 * Whether a layout field id is a column the product still names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

/**
 * MySQL matches the column either way, so the reserved list does too.
 */
final class LayoutReservedColumn
{
    /**
     * @param list<string> $names
     */
    public static function listed(string $fieldId, array $names): bool
    {
        return self::canonical($fieldId, $names) !== null;
    }

    /**
     * The spelling stored for this column. A posted FNAME is still fname.
     *
     * @param list<string> $names
     */
    public static function canonical(string $fieldId, array $names): ?string
    {
        foreach ($names as $name) {
            if (strcasecmp($fieldId, $name) === 0) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Resolve a submitted layout field id against the table's reserved columns.
     *
     * Reserved columns always resolve to their canonical spelling from $names
     * so client-supplied originalid casing cannot corrupt layout_options.field_id.
     * Renaming a reserved column to a different name is blocked.
     *
     * @param list<string> $names
     * @return array{field_id: string, original_id: string, blocked: bool}
     */
    public static function resolveSubmittedFieldId(string $submittedId, string $originalId, array $names): array
    {
        $canonicalOriginal = self::canonical($originalId, $names);
        if ($canonicalOriginal !== null) {
            return [
                'field_id' => $canonicalOriginal,
                'original_id' => $canonicalOriginal,
                'blocked' => strcasecmp($submittedId, $canonicalOriginal) !== 0,
            ];
        }
        if (self::listed($submittedId, $names)) {
            return [
                'field_id' => $originalId,
                'original_id' => $originalId,
                'blocked' => true,
            ];
        }

        return [
            'field_id' => $submittedId,
            'original_id' => $originalId,
            'blocked' => false,
        ];
    }

    /**
     * @return list<string>
     */
    public static function forTable(string $table): array
    {
        if ($table === 'patient_data') {
            return [
                'id', 'DOB', 'title', 'language', 'fname', 'lname', 'mname', 'street',
                'postal_code', 'city', 'state', 'ss', 'phone_home', 'phone_cell', 'date',
                'sex', 'providerID', 'email', 'pubpid', 'pid', 'squad', 'home_facility',
                'deceased_date', 'deceased_reason', 'allow_patient_portal', 'soap_import_status',
                'email_direct', 'dupscore', 'cmsportal_login', 'care_team_provider',
                'care_team_status', 'billing_note', 'uuid', 'care_team_facility', 'name_history',
                'patient_groups', 'additional_addresses', 'telecoms', 'related_persons',
            ];
        }
        if ($table === 'history_data') {
            return ['id', 'date', 'pid'];
        }

        return [];
    }
}
