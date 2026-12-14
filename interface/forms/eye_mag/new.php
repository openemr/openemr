<?php

/**
 * forms/eye_mag/new.php
 *
 * The page shown when the user requests a new form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ray Magauran <magauran@MedFetch.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016 Raymond Magauran <magauran@MedFetch.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once("../../globals.php");

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

$form_name = "Eye Exam";
$table_name = "form_eye_base";
$form_folder = "eye_mag";
include_once("../../forms/" . $form_folder . "/php/" . $form_folder . "_functions.php");

$request = CurrentRequest::get();
$requestPid = $request->query->getInt('pid');
if ($requestPid > 0) {
    // load_form.php takes the encounter from the same link as the pid.
    // Switching to another patient or encounter needs a CSRF token in the link.
    // A missing or zero encounter stops below before anything is written.
    PatientSessionUtil::requireCsrfForLinkSwitch($request, $requestPid, $request->query->getInt('encounter') ?: null);
    // Through setPid() and setEncounter(), so the open patient tabs follow and the session
    // never holds this patient with another patient's encounter. Only with the link's own
    // encounter: setPid() would bring back the encounter the patient's tab kept, and a link
    // without one must stop at "No active encounter" below, before the patient changes.
    $linkEncounter = isset($encounter) && is_numeric($encounter) ? (int) $encounter : 0;
    if ($linkEncounter > 0) {
        PatientSessionUtil::setPid($requestPid);
        EncounterSessionUtil::setEncounter((string) $linkEncounter);
    }
    $pid = $requestPid;
    $encounter = $linkEncounter;
} else {
    $pid = $session->get('pid');
}

formHeader("Form: " . $form_name);
$returnurl = 'encounter_top.php';

if (empty($user)) {
    $user = $session->get('authUser');
}

if (empty($group)) {
    $group = $session->get('authProvider');
}

// $encounter is already in scope from globals.php / load_form.php.
// Guard against missing encounter (the scenario that caused #10844):
if (!isset($encounter) || (int) $encounter <= 0) { // @phpstan-ignore cast.int ($encounter comes from global scope)
    formHeader(xlt('Error'));
    echo '<div class="alert alert-danger">' .
        xlt('No active encounter. Please select or create an encounter first.') .
        '</div>';
    formFooter();
    exit;
}

$encounterAttr = attr($encounter); // @phpstan-ignore argument.type ($encounter validated above)

$query = "select * from form_encounter where pid =? and encounter= ?";
$encounter_data = sqlQuery($query, [$pid,$encounter]);
$encounter_date = $encounter_data['date'];

$query = "SELECT * " .
    "FROM form_encounter AS fe, forms AS f WHERE " .
    "fe.pid = ? AND fe.date = ? AND " .
    "f.formdir = ? AND f.encounter = fe.encounter AND f.encounter=? AND f.deleted = 0";
$erow = sqlQuery($query, [$pid, $encounter_date, $form_folder, $encounter]);

if (!empty($erow['form_id']) && ($erow['form_id'] > '0')) {
    formHeader("Redirecting....");
    formJump('./view_form.php?formname=' . $form_folder . '&id=' . attr($erow['form_id']) . '&pid=' . attr($pid) . '&encounter=' . $encounterAttr);
    formFooter();
    exit;
} else {
    $id = (!empty($erow2['count'])) ? $erow2['count']++ : null; //erow2['count'] is not defined and formSubmit doesn't use it since we are inserting...
    $providerid = findProvider(attr($pid), $encounter);
    $newid = formSubmit($table_name, $_POST, $id, $providerid);
    $tables = ['form_eye_hpi','form_eye_ros','form_eye_vitals',
        'form_eye_acuity','form_eye_refraction','form_eye_biometrics',
        'form_eye_external', 'form_eye_antseg','form_eye_postseg',
        'form_eye_neuro','form_eye_locking'];
    foreach ($tables as $table) {
        $sql = "INSERT INTO " . $table . " set id=?, pid=?";
        sqlStatement($sql, [$newid, $pid]);
    }
    $sql = "insert into forms (date, encounter, form_name, form_id, pid, " .
            "user, groupname, authorized, formdir) values (NOW(),?,?,?,?,?,?,?,?)";
    $answer = sqlInsert($sql, [$encounter,$form_name,$newid,$pid,$user,$group,$providerid,$form_folder]);
    // Keep the session encounter in sync with the value just written to the
    // forms table.  view.php reads $encounter from the session (via
    // globals.php) and compares it to the stored encounter; a mismatch
    // returns 404 "Form not found".
    // $encounter was checked to be a positive number above.
    EncounterSessionUtil::setEncounter(is_numeric($encounter) ? (string) (int) $encounter : '');
}

    formHeader("Redirecting....");
    formJump('./view_form.php?formname=' . $form_folder . '&id=' . attr($newid) . '&pid=' . attr($pid) . '&encounter=' . $encounterAttr);
    formFooter();
    exit;
