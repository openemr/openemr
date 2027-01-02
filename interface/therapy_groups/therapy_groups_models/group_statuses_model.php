<?php

/**
 * interface/therapy_groups/therapy_groups_models/group_statuses_model.php contains the model for therapy group statuses.
 *
 * This model fetches the statuses list for therapy group appointments from the DB.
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

class GroupStatuses
{
    const TABLE = 'list_options';

    /**
     * Gets group appointment statuses
     *
     * @return list<array<string, mixed>>
     */
    public function getGroupStatuses(): array
    {
        $sql = 'SELECT  option_id, title FROM ' . self::TABLE . ' WHERE list_id = ?;';
        $result = sqlStatement($sql, ['groupstat']);
        $final_result = [];
        while ($row = sqlFetchArray($result)) {
            $final_result[] = $row;
        }

        return $final_result;
    }

    /**
     * Gets group meeting attendance statuses
     *
     * @return list<array<string, mixed>>
     */
    public function getGroupAttendanceStatuses(): array
    {
        $sql = 'SELECT  option_id, title FROM ' . self::TABLE . ' WHERE list_id = ?;';
        $result = sqlStatement($sql, ['attendstat']);
        $final_result = [];
        while ($row = sqlFetchArray($result)) {
            $row['title'] = xla(trim((string) $row['title']));
            $final_result[] = $row;
        }

        return $final_result;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(GroupStatuses::class, 'Group_Statuses');
