<?php

/**
 * Test stub that uses the real validate method.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2025-2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators\Rules;

use OpenEMR\Validators\Rules\ListOptionRule;

class ListOptionRuleReal extends ListOptionRule
{
    // validate method is NOT overridden - uses the real implementation
}
