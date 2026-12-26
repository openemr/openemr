<?php

/**
 * StringUtils
 *
 * @package   OpenEMR
 * @author    Matthew Vita <matthewvita48@gmail.com>
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Utils;

class StringUtils
{
    public static function trimExcessWhitespace(mixed $string): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $string));
    }
}
