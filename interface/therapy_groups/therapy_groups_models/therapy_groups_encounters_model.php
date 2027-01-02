<?php

/**
 * interface/therapy_groups/therapy_groups_models/therapy_groups_encounters_model.php contains the model for therapy group encounters.
 *
 * This model fetches the encounters for the therapy group from the DB.
 *
 * @package OpenEMR
 * @author  Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author  Amiel Elboim <amielel@matrix.co.il>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\TherapyGroups\Models;

class TherapyGroupsEncounters
{
    const TABLE = 'form_groups_encounter';

    /**
     * Get all encounters of specified group.
     *
     * @return list<array<string, mixed>>
     */
    public function getGroupEncounters($gid): array
    {
        $sql = "SELECT * FROM " . self::TABLE . " WHERE group_id = ? AND date >= CURDATE();";
        $result = sqlStatement($sql, [$gid]);
        $encounters = [];
        while ($row = sqlFetchArray($result)) {
            $encounters[] = $row;
        }

        return $encounters;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TherapyGroupsEncounters::class, 'Therapy_Groups_Encounters');
