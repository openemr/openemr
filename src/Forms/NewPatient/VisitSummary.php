<?php

/**
 * What the encounter form's report (the visit summary) reads for a visit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\NewPatient;

use OpenEMR\Common\Database\QueryUtils;

/**
 * The summary shows the service facility next to the provider and the billing
 * facility on its own line. Both facilities are left joined, so a visit whose
 * facility row is gone (deleted, or never set) still has its summary shown.
 */
final class VisitSummary
{
    /**
     * The visit's form_encounter row, with facility_name and billing_facility_name.
     *
     * @return list<array<mixed>>
     */
    public static function rows(int $pid, int $formId): array
    {
        $sql = <<<'SQL'
            SELECT
                e.*,
                f.name AS facility_name,
                bf.name AS billing_facility_name
            FROM form_encounter AS e
            LEFT JOIN facility AS f ON e.facility_id = f.id
            LEFT JOIN facility AS bf ON e.billing_facility = bf.id
            WHERE e.pid = ? AND e.id = ?
            SQL;
        return QueryUtils::fetchRecords($sql, [$pid, $formId]);
    }

    /**
     * The facility names to show for a row from rows(); false for a name that is
     * missing, and for both when the user may not see the visit's details.
     *
     * @param array<mixed> $row
     * @return array{facility: string|false, billingFacility: string|false}
     */
    public static function facilityNames(array $row, bool $hasAccess): array
    {
        if (!$hasAccess) {
            return ['facility' => false, 'billingFacility' => false];
        }
        return [
            'facility' => self::name($row['facility_name'] ?? null),
            'billingFacility' => self::name($row['billing_facility_name'] ?? null),
        ];
    }

    /**
     * Whether to look up and show the visit's dispensed medications: only with
     * the in-house pharmacy on, and never for a visit the user may not see.
     */
    public static function showsDispensedMedications(bool $hasAccess, bool $inhousePharmacy): bool
    {
        return $hasAccess && $inhousePharmacy;
    }

    private static function name(mixed $value): string|false
    {
        return is_string($value) && $value !== '' ? $value : false;
    }
}
