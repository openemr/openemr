<?php

/**
 * Namespace-local functions named like built-in output functions, for
 * ForbiddenDirectOutputRuleTest. The test loads this file so reflection
 * knows them when it analyses data/direct_output_lookalikes.php.txt.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\Lookalikes;

function header(string $value): string
{
    return $value;
}

function http_response_code(int $code): int
{
    return $code;
}
