<?php

/**
 * Facility service whose user-name update fails.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Services\FacilityService;

/**
 * Facility service whose user-name update fails.
 */
final class FacilityUsersUpdateFails extends FacilityService
{
    /**
     * Refuse the user-name update so the facility write has to roll back.
     */
    public function updateUsersFacility(string $facility_name, int|string $facility_id): never
    {
        throw new \RuntimeException('The facility users could not be saved');
    }
}
