<?php

/**
 * interface/therapy_groups/therapy_groups_models/therapy_groups_counselors_model.php contains the model for therapy group counselors.
 *
 * This model fetches the counselors for the therapy group from the DB.
 *
 * @package   OpenEMR
 * @author    Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\TherapyGroups\Models;

class TherapyGroupsCounselors
{
    const TABLE = 'therapy_groups_counselors';

    public function getAllCounselors(): array
    {

        $sql = 'SELECT * FROM ' . self::TABLE;

        $counselors = [];
        $result = sqlStatement($sql);
        while ($c = sqlFetchArray($result)) {
            $counselors[] = $c;
        }

        return $counselors;
    }

    public function getCounselors($groupId): array
    {

        $sql = 'SELECT user_id FROM ' . self::TABLE . ' WHERE group_id = ?';

        $counselors = [];
        $result = sqlStatement($sql, [$groupId]);
        while ($c = sqlFetchArray($result)) {
            $counselors[] = $c['user_id'];
        }

        return $counselors;
    }


    public function save($groupId, $userId)
    {

        $sql = "INSERT INTO " . self::TABLE . " (group_id, user_id) VALUES(?,?)";
        sqlStatement($sql, [$groupId, $userId]);
    }

    public function remove($groupId, $userId = null)
    {

        $sql = "DELETE FROM " . self::TABLE . " WHERE group_id = ?";
        $condition[] = $groupId;

        if (!is_null($userId)) {
            $sql .= ' AND user_id = ?';
            $condition[] = $userId;
        }

        sqlStatement($sql, $condition);
    }

    public function getAllCounselorsNames($groupId): array
    {

        $counselors = $this->getCounselors($groupId);
        $userModel = new Users();
        $result = [];
        foreach ($counselors as $counselor) {
            $counselorName = $userModel->getUserNameById($counselor);
            $result[] = $counselorName;
        }

        return $result;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TherapyGroupsCounselors::class, 'Therapy_Groups_Counselors');
