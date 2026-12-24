<?php

/**
 * Fixture for ForbiddenDirectOutputRuleTest: calls that look like output
 * functions but send nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\data\Lookalikes;

function header(string $value): string
{
    return $value;
}

function http_response_code(int $code): int
{
    return $code;
}

function lookalikes(): string
{
    // Namespace-local functions with the same names as the built-ins.
    $title = header('title') . http_response_code(200);

    // First-class callables create closures without calling anything.
    $sendHeader = \header(...);
    $setStatus = \http_response_code(...);
    $format = \printf(...);

    // The fully qualified built-in is still a call.
    \header('Content-Type: text/plain');

    return $title . var_export([$sendHeader, $setStatus, $format], true);
}
