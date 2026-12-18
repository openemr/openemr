<?php

/**
 * A glasses prescription the patient wears, as stored in form_eye_mag_wearing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class WearingRx
{
    /**
     * The lens columns of a form_eye_mag_wearing row, prism as its horizontal
     * and vertical power and base. The acuities with the glasses (ODVA, OSVA)
     * are left out: the report shows them with the other acuities, and they
     * can be entered with no prescription.
     */
    public const LENS_COLUMNS = [
        'ODSPH', 'ODCYL', 'ODAXIS', 'ODADD', 'ODMIDADD', 'ODHPD', 'ODHBASE', 'ODVPD', 'ODVBASE',
        'OSSPH', 'OSCYL', 'OSAXIS', 'OSADD', 'OSMIDADD', 'OSHPD', 'OSHBASE', 'OSVPD', 'OSVBASE',
    ];

    /**
     * Whether a stored row holds a prescription. Every save of the form
     * stores Rx #1, so most rows are blank.
     *
     * @param array<mixed> $row a form_eye_mag_wearing row
     */
    public static function hasLensValues(array $row): bool
    {
        foreach (self::LENS_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
        return false;
    }
}
