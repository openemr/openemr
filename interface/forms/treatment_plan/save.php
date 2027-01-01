<?php

/**
 * treatment plan form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Naina Mohamed <naina@capminds.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2012-2013 Naina Mohamed <naina@capminds.com> CapMinds Technologies
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

if (!$encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}

$id = EncounterFormAccess::requireRequestId(CurrentRequest::get()->query, 'id', 'treatment_plan');
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'treatment_plan');

$sets = "pid = ?,
  groupname = ?,
  user = ?,
  authorized = ?,
  activity = 1,
  date = NOW(),
  provider = ?,
  client_name = ?,
  client_number = ?,
  admit_date = ?,
  presenting_issues = ?,
  patient_history = ?,
  medications = ?,
  anyother_relevant_information = ?,
  diagnosis = ?,
  treatment_received = ?,
  recommendation_for_follow_up = ?";

if (empty($id)) {
    $newid = sqlInsert(
        "INSERT INTO form_treatment_plan SET $sets",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "provider"),
            InputString::of(CurrentRequest::get()->request, "client_name"),
            InputString::of(CurrentRequest::get()->request, "client_number"),
            InputString::of(CurrentRequest::get()->request, "admit_date"),
            InputString::of(CurrentRequest::get()->request, "presenting_issues"),
            InputString::of(CurrentRequest::get()->request, "patient_history"),
            InputString::of(CurrentRequest::get()->request, "medications"),
            InputString::of(CurrentRequest::get()->request, "anyother_relevant_information"),
            InputString::of(CurrentRequest::get()->request, "diagnosis"),
            InputString::of(CurrentRequest::get()->request, "treatment_received"),
            InputString::of(CurrentRequest::get()->request, "recommendation_for_follow_up")
        ]
    );

    (new FormService())->addForm($encounter, "Treatment Plan", $newid, "treatment_plan", $pid, $userauthorized);
} else {
    sqlStatement(
        "UPDATE form_treatment_plan SET $sets WHERE id = ?",
        [
            $session->get("pid"),
            $session->get("authProvider"),
            $session->get("authUser"),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "provider"),
            InputString::of(CurrentRequest::get()->request, "client_name"),
            InputString::of(CurrentRequest::get()->request, "client_number"),
            InputString::of(CurrentRequest::get()->request, "admit_date"),
            InputString::of(CurrentRequest::get()->request, "presenting_issues"),
            InputString::of(CurrentRequest::get()->request, "patient_history"),
            InputString::of(CurrentRequest::get()->request, "medications"),
            InputString::of(CurrentRequest::get()->request, "anyother_relevant_information"),
            InputString::of(CurrentRequest::get()->request, "diagnosis"),
            InputString::of(CurrentRequest::get()->request, "treatment_received"),
            InputString::of(CurrentRequest::get()->request, "recommendation_for_follow_up"),
            $id
        ]
    );
}

formHeader("Redirecting....");
formJump();
formFooter();
