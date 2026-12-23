<?php

/**
 * Code column of an Eye Exam Impression/Plan item, as shown in the prior-visit view.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class ImpPlanCode
{
    /**
     * Label build_IMPPLAN in eye_base.php shows, and saves, for an item with no code.
     */
    public const PLACEHOLDER_HTML = "<i class='fa fa-search-plus'></i>&nbsp;Code";

    /**
     * Return the code as escaped HTML, or the placeholder label for an uncoded item.
     *
     * build_IMPPLAN treats any code containing "Code" as uncoded, so this does too.
     */
    public static function html(mixed $code): string
    {
        $code = is_string($code) ? $code : '';
        if (str_contains($code, 'Code')) {
            return self::PLACEHOLDER_HTML;
        }
        return text($code);
    }
}
