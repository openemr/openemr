<?php

/**
 * Test stub that overrides database-dependent methods.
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

class ListOptionRuleStub extends ListOptionRule
{
    /**
     * Override validate to avoid database calls
     * Returns true for most values, false for 'invalid_option' and null
     */
    public function validate(mixed $value): bool
    {
        if ($value === null) {
            return $this->error(self::INVALID_LIST_OPTION);
        }

        // Simulate database lookup - return false for specific test case
        if ($value === 'invalid_option') {
            return $this->error(self::INVALID_LIST_OPTION);
        }

        // For testing purposes, assume all other values are valid
        return true;
    }

    /**
     * Direct validation without error handling for isolated testing
     */
    public function validateDirectly(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        // Simulate database lookup - return false for specific test case
        if ($value === 'invalid_option') {
            return false;
        }

        // For testing purposes, assume all other values are valid
        return true;
    }
}
