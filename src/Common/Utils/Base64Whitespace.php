<?php

/**
 * Removes the whitespace that strict base64_decode() skipped, for input that
 * may have been wrapped or edited by hand before a strict decode.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

final class Base64Whitespace
{
    /**
     * Strip tab, line feed, carriage return and space: the four bytes strict
     * base64_decode() skipped and ParagonIE\ConstantTime\Base64::decode()
     * rejects. Every other byte is left for the decoder to judge.
     */
    public static function strip(string $encoded): string
    {
        return str_replace([chr(9), chr(10), chr(13), ' '], '', $encoded);
    }
}
