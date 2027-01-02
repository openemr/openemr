<?php

/**
 * interface/forms/group_attendance/save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
require_once("functions.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\GroupAttendanceForm;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\FormService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();
$therapy_group = EncounterFormAccess::requireOpenGroup('group_attendance');
$id = EncounterFormAccess::requireSaveAccess(CurrentRequest::get()->query, 'id', 'group_attendance');
// The rows below take the open encounter's date and appointment, so the form must be in it.
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'group_attendance', sessionEncounter: $encounter);
GroupAttendanceForm::requireOwnRecord($id, $therapy_group, $encounter);

// Save only if has permission to edit
$can_edit = AclMain::aclCheckCore("groups", "gadd", false, 'write');
if (!$can_edit) {
    formJump();
}

// Get relevant data from group appt (the appt that created the group encounter)
$appt_data = get_appt_data($encounter);

// Get relevant data from group encounter
$group_encounter_data = get_group_encounter_data($encounter);

// If saving new form
if (InputString::of(CurrentRequest::get()->query, 'mode') == 'new') {
    // Insert the record first, so the form is registered under the id the database gave it
    $newid = QueryUtils::sqlInsert(
        <<<'SQL'
        INSERT INTO form_group_attendance (
            date, group_id, user, groupname, authorized, encounter_id, activity
        )
        VALUES (NOW(), ?, ?, ?, ?, ?, 1)
        SQL,
        [$therapy_group, $session->get('authUser'), $session->get('authProvider'), $userauthorized, $encounter],
    );

    // Insert into 'forms' table
    (new FormService())->addForm($encounter, "Group Attendance Form", $newid, "group_attendance", null, $userauthorized, therapy_group: $therapy_group);

    // Database insertions for participants
    participant_insertions($newid, $therapy_group, $group_encounter_data, $appt_data);
} elseif (InputString::of(CurrentRequest::get()->query, 'mode') == 'update') { // If editing a form
    // Update form_group_attendance table
    $id = EncounterFormAccess::requirePositiveFormId($id, 'group_attendance');
    $sql_for_form_tga = "UPDATE form_group_attendance SET date = NOW(), user = ?, groupname = ?, authorized = ? WHERE id = ?;";
    $sqlBindArray = [];
    array_push($sqlBindArray, $session->get('authUser'), $session->get('authProvider'), $userauthorized, $id);
    sqlStatement($sql_for_form_tga, $sqlBindArray);

    // Delete from therapy_groups_participant_attendance table
    $sql_delete_from_table_tgpa = "DELETE FROM therapy_groups_participant_attendance WHERE form_id = ?;";
    sqlStatement($sql_delete_from_table_tgpa, [$id]);

    // Database insertions for participants
    participant_insertions($id, $therapy_group, $group_encounter_data, $appt_data);
}

formJump();
