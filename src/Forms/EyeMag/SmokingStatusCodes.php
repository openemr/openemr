<?php

/**
 * Smoking-status codes shown beside the tobacco field in the Eye Exam issue editor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;

/**
 * The codes of each active `smoking_status` list option, keyed by option ID.
 */
final class SmokingStatusCodes
{
    /**
     * Load the active smoking-status options.
     *
     * @return array<array-key, string> option ID => codes
     */
    public static function fetch(): array
    {
        $sql = <<<'SQL'
            SELECT
                option_id,
                codes
            FROM list_options
            WHERE list_id = ? AND activity = 1
            SQL;
        $rows = QueryUtils::fetchRecords($sql, ['smoking_status']);

        $codes = [];
        foreach ($rows as $row) {
            $optionId = $row['option_id'] ?? null;
            if (!is_string($optionId)) {
                continue;
            }
            $code = $row['codes'] ?? null;
            $codes[$optionId] = is_string($code) ? $code : '';
        }

        return $codes;
    }

    /**
     * Write the codes as a JavaScript object literal for a `<script>` block.
     *
     * JSON encoding escapes quotes and backslashes in both keys and values,
     * and the hex flags keep markup characters from closing the script block.
     *
     * @param array<array-key, string> $codes option ID => codes
     */
    public static function scriptLiteral(array $codes): string
    {
        return Json::encode(
            $codes,
            JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }
}
