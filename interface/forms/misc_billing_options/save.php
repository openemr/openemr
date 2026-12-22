<?php

/*
 * This program saves data from the misc_billing_form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Terry Hill <terry@lilysystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (C) 2007 Bo Huynh
 * @copyright Copyright (C) 2016 Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (C) 2018 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (C) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


require_once(__DIR__ . "/../../globals.php");

use OpenEMR\BC\Utilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;
use OpenEMR\Tabs\PatientTabs\PatientTabService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$webroot = OEGlobalsBag::getInstance()->getWebRoot();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// Opened from the billing report: the claim's patient and encounter come with the form's
// address (new.php), so a form left open for one patient never saves to another. They get the
// checks new.php made when it opened them.
$request = CurrentRequest::get();
$billPid = $request->query->getInt('bill_pid');
$billEncounter = $request->query->getInt('bill_encounter');
$fromBilling = $billPid > 0 && $billEncounter > 0;
if ($fromBilling) {
    if (PatientTabService::encounterPatientFromDatabase($billEncounter) !== $billPid) {
        AccessDeniedHelper::deny('misc_billing_options save: the encounter is not the patient\'s');
    }
    if (!PatientTabService::mayViewByEvent($billPid)) {
        AccessDeniedHelper::deny('misc_billing_options save: the patient check refused this patient');
    }
    (new EncounterSensitivityGuard())->requireMayOpen($billPid, $billEncounter);
    $pid = $billPid;
    $encounter = $billEncounter;
    echo "<script src='" . $webroot . "/interface/main/tabs/js/include_opener.js?v=" . attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')) . "'></script>";
}
if (!$encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}

if (Utilities::isDateEmpty($_POST["off_work_from"])) {
    $_POST["is_unable_to_work"] = "0";
    $_POST["off_work_to"] = "";
} else {
    $_POST["is_unable_to_work"] = "1";
}

if (Utilities::isDateEmpty($_POST["hospitalization_date_from"])) {
    $_POST["is_hospitalized"] = "0";
    $_POST["hospitalization_date_to"] = "";
} else {
    $_POST["is_hospitalized"] = "1";
}

$id = (int)($_GET['id'] ?? '');
// An existing form must be this patient's and this encounter's: the save writes both.
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'misc_billing_options', $pid, $encounter);

$sets = "pid = ?,
    groupname = ?,
    user = ?,
    authorized = ?,
    activity = 1,
    date = NOW(),
    employment_related = ?,
    auto_accident = ?,
    accident_state = ?,
    other_accident = ?,
    outside_lab = ?,
    medicaid_referral_code = ?,
    epsdt_flag = ?,
    provider_id = ?,
    provider_qualifier_code = ?,
    lab_amount = ?,
    is_unable_to_work = ?,
    onset_date = ?,
    date_initial_treatment = ?,
    off_work_from = ?,
    off_work_to = ?,
    is_hospitalized = ?,
    hospitalization_date_from = ?,
    hospitalization_date_to = ?,
    resubmission_code = ?,
    original_reference_number = ?,
    prior_auth_number = ?,
    replacement_claim = ?,
    icn_resubmission_number = ?,
    box_14_date_qual = ?,
    box_15_date_qual = ?,
    comments = ?,
    encounter = ?";

if (empty($id)) {
    $newid = sqlInsert(
        "INSERT INTO form_misc_billing_options SET $sets",
        [
            $pid,
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            ($_POST["employment_related"] ?? ''),
            ($_POST["auto_accident"] ?? ''),
            ($_POST["accident_state"] ?? ''),
            ($_POST["other_accident"] ?? ''),
            ($_POST["outside_lab"] ?? ''),
            ($_POST["medicaid_referral_code"] ?? ''),
            ($_POST["epsdt_flag"] ?? ''),
            ($_POST["provider_id"] ?? ''),
            ($_POST["provider_qualifier_code"] ?? ''),
            ($_POST["lab_amount"] ?? ''),
            ($_POST["is_unable_to_work"] ?? ''),
            ($_POST["onset_date"] ?? ''),
            ($_POST["date_initial_treatment"] ?? ''),
            ($_POST["off_work_from"] ?? ''),
            ($_POST["off_work_to"] ?? ''),
            ($_POST["is_hospitalized"] ?? ''),
            ($_POST["hospitalization_date_from"] ?? ''),
            ($_POST["hospitalization_date_to"] ?? ''),
            ($_POST["resubmission_code"] ?? ''),
            ($_POST["original_reference_number"] ?? ''),
            ($_POST["prior_auth_number"] ?? ''),
            ($_POST["replacement_claim"] ?? ''),
            ($_POST["icn_resubmission_number"] ?? ''),
            ($_POST["box_14_date_qual"] ?? ''),
            ($_POST["box_15_date_qual"] ?? ''),
            ($_POST["comments"] ?? ''),
            $encounter
        ]
    );

    (new FormService())->addForm($encounter, "Misc Billing Options", $newid, "misc_billing_options", $pid, $userauthorized);
} else {
    sqlStatement(
        "UPDATE form_misc_billing_options SET $sets WHERE id = ?",
        [
            $pid,
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            ($_POST["employment_related"] ?? ''),
            ($_POST["auto_accident"] ?? ''),
            ($_POST["accident_state"] ?? ''),
            ($_POST["other_accident"] ?? ''),
            ($_POST["outside_lab"] ?? ''),
            ($_POST["medicaid_referral_code"] ?? ''),
            ($_POST["epsdt_flag"] ?? ''),
            ($_POST["provider_id"] ?? ''),
            ($_POST["provider_qualifier_code"] ?? ''),
            ($_POST["lab_amount"] ?? ''),
            ($_POST["is_unable_to_work"] ?? ''),
            ($_POST["onset_date"] ?? ''),
            ($_POST["date_initial_treatment"] ?? ''),
            ($_POST["off_work_from"] ?? ''),
            ($_POST["off_work_to"] ?? ''),
            ($_POST["is_hospitalized"] ?? ''),
            ($_POST["hospitalization_date_from"] ?? ''),
            ($_POST["hospitalization_date_to"] ?? ''),
            ($_POST["resubmission_code"] ?? ''),
            ($_POST["original_reference_number"] ?? ''),
            ($_POST["prior_auth_number"] ?? ''),
            ($_POST["replacement_claim"] ?? ''),
            ($_POST["icn_resubmission_number"] ?? ''),
            ($_POST["box_14_date_qual"] ?? ''),
            ($_POST["box_15_date_qual"] ?? ''),
            ($_POST["comments"] ?? ''),
            $encounter,
            $id
        ]
    );
}

if ($fromBilling) {
    echo "<script>dlgclose('SubmitTheScreen')</script>";
} else {
    formHeader("Redirecting....");
    formJump();
    formFooter();
}
