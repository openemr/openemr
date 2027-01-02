<?php

/**
 * interface/therapy_groups/therapy_groups_models/therapy_groups_participants_model.php contains the model for therapy group participants.
 *
 * This model fetches the participants of the therapy group from the DB.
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

class TherapyGroupsParticipants
{
    const TABLE = 'therapy_groups_participants';
    const PATIENT_TABLE = 'patient_data';

    public function getParticipants($groupId, $onlyActive = false): array
    {

        $sql = "SELECT gp.*, p.fname, p.lname FROM " . self::TABLE . " AS gp ";
        $sql .= "JOIN " . self::PATIENT_TABLE . " AS p ON gp.pid = p.pid ";
        $sql .= "WHERE gp.group_id = ?";
        $binds = [$groupId];

        if ($onlyActive) {
            $sql .= " AND gp.group_patient_status = ?";
            $binds[] = 10;
        }

        $groupParticipants = [];
        $result = sqlStatement($sql, $binds);
        while ($gp = sqlFetchArray($result)) {
            $groupParticipants[] = $gp;
        }

        return $groupParticipants;
    }

    public function updateParticipant(array $participant, $patientId, $groupId): bool
    {

        if (empty($participant['group_patient_end'])) {
            $participant['group_patient_end'] = null;
        }

        $sql = "UPDATE " . self::TABLE . " SET ";
        foreach ($participant as $key => $value) {
            $sql .= $key . '=?,';
        }

        $sql = substr($sql, 0, -1);
        $sql .= ' WHERE pid = ? AND group_id = ?';

        $data = array_merge($participant, [$patientId, $groupId]);
        $result = sqlStatement($sql, $data);
        return (bool) $result;
    }

    public function removeParticipant($groupId, $pid): bool
    {

        $sql = "DELETE FROM " . self::TABLE . " WHERE group_id = ? AND pid = ?";
        $result = sqlStatement($sql, [$groupId, $pid]);
        return (bool) $result;
    }

    public function isAlreadyRegistered($pid, $groupId): bool
    {

        $sql = "SELECT COUNT(*) AS count FROM " . self::TABLE . " WHERE pid = ? AND group_id = ?";

        $count = sqlQuery($sql, [$pid, $groupId]);
        return$count['count'] > 0;
    }

    public function saveParticipant($participantData): bool
    {
        $sql = "INSERT INTO " . self::TABLE . " VALUES(?,?,?,?,?,?);";
        $data[] = $participantData['group_id'];
        $data[] = $participantData['pid'];
        $data[] = $participantData['group_patient_status'];
        $data[] = $participantData['group_patient_start'];
        $data[] = $participantData['group_patient_end'];
        $data[] = $participantData['group_patient_comment'];

        $result = sqlStatement($sql, $data);

        return (bool) $result;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TherapyGroupsParticipants::class, 'Therapy_groups_participants');
