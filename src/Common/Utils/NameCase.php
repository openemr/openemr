<?php

/**
 * Capitalizes personal names that arrive in all caps or all lowercase, such as from a lab.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

use Composer\Pcre\Preg;

final class NameCase
{
    /**
     * The UTF-8 name in lowercase, with each word's first letter in title case.
     *
     * A word starts at the beginning, or after any Unicode whitespace, a hyphen, an apostrophe or
     * a slash, so MUÑOZ becomes Muñoz, O'NEIL becomes O'Neil, and BABY 2ND becomes Baby 2nd. Each
     * invalid UTF-8 byte becomes a question mark.
     */
    public static function capitalize(string $name): string
    {
        // mb_strtolower() replaces invalid UTF-8 with ?, so the /u pattern always gets valid input.
        return Preg::replaceCallbackStrictGroups(
            '~(?:^|(?<=[\s\p{Z}\-\'/]))\p{Ll}~u',
            static fn(array $letter): string => mb_convert_case($letter[0], MB_CASE_TITLE, 'UTF-8'),
            mb_strtolower($name, 'UTF-8'),
        );
    }
}
