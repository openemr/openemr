<?php

/**
 * Test stub that overrides database-dependent methods
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators;

use OpenEMR\Validators\PatientValidator;

/**
 * Test stub that overrides database-dependent methods
 */
class PatientValidatorStub extends PatientValidator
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
     * Override isExistingUuid to avoid database calls
     */
    public function isExistingUuid($uuid): bool
    {
        // For testing purposes, assume all UUIDs exist
        return true;
    }
}
