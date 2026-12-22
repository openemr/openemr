<?php

/**
 * Looks up the sensitivity of a patient's or therapy group's encounter, for access checks that need
 * only that.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

interface EncounterSensitivityLookupInterface
{
    /**
     * The sensitivity of the patient's encounter: an empty string when it has none, and null only
     * when the patient has no such encounter.
     *
     * @throws \RuntimeException when the lookup fails, so access checks fail closed
     */
    public function getSensitivity(int $pid, int $encounter_id): ?string;

    /**
     * The sensitivity of the therapy group's encounter: an empty string when it has none, and null
     * only when the group has no such encounter.
     *
     * @throws \RuntimeException when the lookup fails, so access checks fail closed
     */
    public function getGroupSensitivity(int $groupId, int $encounter): ?string;
}
