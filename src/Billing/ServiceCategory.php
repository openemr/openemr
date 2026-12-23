<?php

/**
 * Service Category (list "superbill", stored in codes.superbill) lookups.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;

final class ServiceCategory
{
    /**
     * Whether a code is in the given Service Category. A code can have a row per
     * modifier: any of them in the category counts.
     *
     * @param string $codeType code_types.ct_key, e.g. HCPCS
     */
    public static function hasCode(string $category, string $codeType, string $code): bool
    {
        return QueryUtils::fetchRecords(
            'SELECT 1 FROM `codes` AS c JOIN `code_types` AS t ON t.`ct_id` = c.`code_type`'
            . ' WHERE t.`ct_key` = ? AND c.`code` = ? AND c.`superbill` = ? LIMIT 1',
            [$codeType, $code, $category]
        ) !== [];
    }
}
