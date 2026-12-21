<?php

/**
 * Fixture for ForbiddenFunctionsRuleTest (the `filter_input` entries).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\data;

use Symfony\Component\HttpFoundation\Request;

function readFromRequest(Request $request): int
{
    // The request bags and filter_var(), which reads no request input, are left alone.
    $flag = filter_var($request->query->getString('flag'), FILTER_VALIDATE_BOOLEAN);
    return $flag ? $request->request->getInt('id') : 0;
}

function legacyFilterInputCalls(): bool
{
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    $all = \filter_input_array(INPUT_POST);
    $name = FILTER_INPUT(INPUT_GET, 'name');
    return $id !== false && $all !== null && $name !== null && filter_has_var(INPUT_POST, 'csrf_token_form');
}
