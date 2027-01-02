<?php

/**
 * interface/therapy_groups/index.php routing for therapy groups
 *
 * group.inc.php includes methods for groups
 *
 * @package   OpenEMR
 * @author    Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../interface/therapy_groups/therapy_groups_models/therapy_groups_model.php");
require_once(__DIR__ . "/../interface/therapy_groups/therapy_groups_models/group_statuses_model.php");
require_once(__DIR__ . "/../interface/therapy_groups/therapy_groups_models/therapy_groups_counselors_model.php");
require_once(__DIR__ . "/../interface/therapy_groups/therapy_groups_models/users_model.php");
require_once(__DIR__ . "/../interface/therapy_groups/therapy_groups_models/therapy_groups_participants_model.php");
require_once(__DIR__ . "/../interface/therapy_groups/therapy_groups_controllers/therapy_groups_controller.php");

use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\TherapyGroups\Controllers\TherapyGroupsController;
use OpenEMR\TherapyGroups\Models\GroupStatuses;
use OpenEMR\TherapyGroups\Models\TherapyGroups;
use OpenEMR\TherapyGroups\Models\TherapyGroupsCounselors;
use OpenEMR\TherapyGroups\Models\TherapyGroupsParticipants;
use OpenEMR\TherapyGroups\Models\Users;

//Fetches groups data by given search parameter (used in popup search when in add_edit_event for groups)
function getGroup($gid)
{
    $model = new TherapyGroups();
    return $model->getGroup($gid);
}

//Fetches groups data by given search parameter (used in popup search when in add_edit_event for groups)
function getGroupData($search_params, $result_columns, $column): array
{
    $model = new TherapyGroups();
    return $model->getGroupData($search_params, $result_columns, $column);
}

//Fetches group statuses from 'groupstat' list
function getGroupStatuses(): array
{
    $model = new GroupStatuses();
    return $model->getGroupStatuses();
}

//Fetches group attendance statuses from 'attendstat' list
function getGroupAttendanceStatuses(): array
{
    $model = new GroupStatuses();
    return $model->getGroupAttendanceStatuses();
}

//Fetches counselors for specific group
function getCounselors($gid): array
{
    $model = new TherapyGroupsCounselors();
    return $model->getCounselors($gid);
}

//Fetches participants of group
function getParticipants($gid, $onlyActive = false): array
{
    $model = new TherapyGroupsParticipants();
    return $model->getParticipants($gid, $onlyActive);
}

//Fetches group status name by status key
function getTypeName($key)
{
    $types_array = TherapyGroupsController::prepareGroupTypesList();
    return $types_array[$key];
}

//Fetches providers for a specific group event
function getProvidersOfEvent($eid): array
{
    $model = new Users();
    return $model->getProvidersOfEvent($eid);
}

//Fetches name of user by his id
function getUserNameById($uid): string
{
    $model = new Users();
    return $model->getUserNameById($uid);
}

function getGroupCounselorsNames($gid): array
{

    $model = new TherapyGroupsCounselors();
    return $model->getAllCounselorsNames($gid);
}

function unsetGroup(): void
{
    SessionUtil::unsetSession('therapy_group');
}
