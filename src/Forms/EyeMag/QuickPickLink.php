<?php

/**
 * Click handler of an Eye Exam Quick Pick link.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

use OpenEMR\Common\Utils\Json;

final class QuickPickLink
{
    /**
     * Sides that fill both eyes (OU) or both sides (B) through fill_QP_2fields in eye_base.php.
     */
    private const BOTH_SIDES = ['OU', 'B'];

    /**
     * Return the onclick attribute value that fills one Quick Pick entry into the exam.
     */
    public static function onclick(string $zone, string $side, string $mapping, string $notes, string $action): string
    {
        $function = in_array($side, self::BOTH_SIDES, true) ? 'fill_QP_2fields' : 'fill_QP_field';
        $arguments = implode(',', array_map(Json::encode(...), [$zone, $side, $mapping, $notes, $action]));
        return attr("{$function}({$arguments});");
    }
}
