<?php

/**
 * Filters DEM layout fields for the Procedure Statistics report so only real
 * patient_data columns are offered and queried.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Altispeed Technologies <https://www.altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Procedure;

final class ProcedureStatsDemographicsFilter
{
    private const EXCLUDED_NAME_FIELDS = ['fname', 'mname', 'lname'];

    /**
     * @param list<string> $patientDataColumns Column names present in patient_data.
     */
    public static function isSelectablePatientColumn(string $fieldId, array $patientDataColumns): bool
    {
        if ($fieldId === '' || in_array($fieldId, self::EXCLUDED_NAME_FIELDS, true)) {
            return false;
        }

        return in_array($fieldId, $patientDataColumns, true);
    }
}
