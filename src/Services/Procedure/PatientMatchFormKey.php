<?php

/**
 * A lab result's patient-match key, carried in the name of the Resolve Orphans form field.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Procedure;

/**
 * Hex-encodes the key, because the JSON key itself does not survive a form field name: browsers
 * escape its quotes as %22 in a multipart body, and PHP ends the array key at its first `]`.
 */
final class PatientMatchFormKey
{
    public static function encode(string $matchKey): string
    {
        return bin2hex($matchKey);
    }

    /**
     * The match key a form field name carries, or null when the name is not one this encoded.
     */
    public static function decode(string $formKey): ?string
    {
        if ($formKey === '' || strlen($formKey) % 2 !== 0 || !ctype_xdigit($formKey)) {
            return null;
        }
        $matchKey = hex2bin($formKey);
        return $matchKey === false ? null : $matchKey;
    }
}
