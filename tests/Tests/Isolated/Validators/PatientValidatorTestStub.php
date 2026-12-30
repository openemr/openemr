<?php

/**
 * Test stub for specific isExistingUuid testing scenarios
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators;

use OpenEMR\Validators\PatientValidator;

/**
 * Test stub for specific isExistingUuid testing scenarios
 */
class PatientValidatorTestStub extends PatientValidator
{
    /**
     * Override validateId to avoid database calls
     */
    public static function validateId($field, $table, $lookupId, $isUuid = false): bool
    {
        // For testing purposes, assume all IDs are valid
        return true;
    }

    /**
     * Override isExistingUuid to test different scenarios
     */
    public function isExistingUuid($uuid): bool
    {
        // Simulate validation logic without database

        // Return false for invalid UUID format
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $uuid)) {
            return false;
        }
        // Return false for specific "non-existent" UUID
        // Return true for all other valid UUIDs
        return $uuid !== '999e4567-e89b-12d3-a456-426614179999';
    }
}
