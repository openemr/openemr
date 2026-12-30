<?php

/**
 * Fixture for ForbiddenFunctionsRuleTest (the `base64_decode` entry).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\data;

use ParagonIE\ConstantTime\Base64;

function decodeWithBase64(string $encoded): string
{
    // The typed replacement and base64_encode(), which cannot fail, are left alone.
    return Base64::decode(base64_encode($encoded), true);
}

function legacyBase64Calls(string $encoded): string
{
    $strict = base64_decode($encoded, true);
    $lenient = \base64_decode($encoded);
    return ($strict === false ? '' : $strict) . $lenient;
}
