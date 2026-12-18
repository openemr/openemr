<?php

/**
 * The stored forms an ICD-10-CM diagnosis code can take. Before
 * openemr/openemr#15254, icd_import() stored 3-character codes such as I10 as
 * "I10.", and diagnoses saved from that list still carry the dot.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Icd10;

final class Icd10DxCodeForms
{
    /**
     * The formatted_dx_code values that match a saved code, so a lookup works
     * before and after the upgrade step removes the dot from the code table.
     *
     * @return non-empty-list<string>
     */
    public static function matchValues(string $code): array
    {
        $code = self::canonical($code);
        if (strlen($code) === 3) {
            return [$code, $code . '.'];
        }
        return [$code];
    }

    /**
     * The form a code is stored in: no trailing space, and no dot after a
     * three-character category ("I10." becomes "I10"), matching the cleaned
     * formatted_dx_code.
     */
    public static function canonical(string $code): string
    {
        $code = rtrim($code);
        if (strlen($code) === 4 && str_ends_with($code, '.')) {
            return substr($code, 0, 3);
        }
        return $code;
    }
}
