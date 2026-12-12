<?php

/**
 * Why EncounterBillingScope::authorize() refused a billing write.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

enum EncounterBillingRefusal
{
    /** The session has no open patient and encounter, or no signed-in user. */
    case NoActiveEncounter;
    /** The user lacks encounters/coding_a and did not create the encounter. */
    case NotEncounterCreator;
}
