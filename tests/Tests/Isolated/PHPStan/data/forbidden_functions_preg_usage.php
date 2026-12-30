<?php

/**
 * Fixture for ForbiddenFunctionsRuleTest (the `preg_*` entries).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\data;

use Composer\Pcre\Preg;

/**
 * @return list<string>
 */
function splitWithPreg(string $given): array
{
    // The typed replacement and preg_quote(), which cannot fail, are left alone.
    return Preg::split('/' . preg_quote(' ', '/') . '+/', $given, 2);
}

function legacyRegexCalls(string $given): bool
{
    $names = preg_split('/\s+/', $given, 2);
    $cleaned = \preg_replace('/\d/', '', $given);
    return $names !== false && $cleaned !== null && preg_match('/^\w+$/', $cleaned) === 1;
}
