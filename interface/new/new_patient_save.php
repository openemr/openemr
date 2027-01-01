<?php

/**
 * new_patient_save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\PatientCreatedEventNotifier;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

if (!AclMain::aclCheckCore('patients', 'demo', '', ['write', 'addonly'])) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo: New Patient", xl("New Patient"));
}

$patientFormUnreadable = false;
try {
    \OpenEMR\Common\Http\RawPostParser::fromGlobals()->applyToGlobals();
} catch (\OpenEMR\Common\Http\RawPostParserException $rawPostFailure) {
    \OpenEMR\BC\ServiceContainer::getLogger()->error('Patient form could not be read', [
        'exception' => $rawPostFailure,
    ]);
    $patientFormUnreadable = true;
}
if ($patientFormUnreadable) {
    (new \OpenEMR\Common\Http\RequestTerminator())->error(
        \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST,
        xlt('Save did not complete. Please contact your administrator.'),
    );
}


// Validation for non-unique external patient identifier.
if (!empty($_POST["pubpid"])) {
    $form_pubpid = trim((string) $_POST["pubpid"]);
    $result = sqlQuery("SELECT count(*) AS count FROM patient_data WHERE " .
    "pubpid = ?", [$form_pubpid]);
    if ($result['count']) {
        // Error, not unique.
        require_once("new.php");
        exit();
    }
}


// here, we lock the patient data table while we find the most recent max PID
// other interfaces can still read the data during this lock, however
sqlStatement("lock tables patient_data read");

$result = sqlQuery("select max(pid)+1 as pid from patient_data");

// TBD: This looks wrong to unlock the table before we have added our
// patient with its newly allocated pid!
//
sqlStatement("unlock tables");
// end table lock
$newpid = 1;

if ($result['pid'] > 1) {
    $newpid = $result['pid'];
}

setpid($newpid);

if ($pid == null) {
    $pid = 0;
}

// what do we set for the public pid?
$mypubpid = isset($_POST["pubpid"]) && $_POST["pubpid"] != "" ? $_POST["pubpid"] : $pid;

if ($_POST['form_create']) {
    $form_fname = ucwords(trim((string) $_POST["fname"]));
    $form_lname = ucwords(trim((string) $_POST["lname"]));
    $form_mname = ucwords(trim((string) $_POST["mname"]));

  // ===================
  // DBC SYSTEM WAS REMOVED
    $form_sex               = trim((string) $_POST["sex"]) ;
    $form_dob               = DateToYYYYMMDD(trim((string) $_POST["DOB"])) ;
    $form_street            = '' ;
    $form_city              = '' ;
    $form_postcode          = '' ;
    $form_countrycode       = '' ;
    $form_regdate           = DateToYYYYMMDD(trim((string) $_POST['regdate']));
  // EOS DBC
  // ===================

    newPatientData(
        $_POST["db_id"],
        $_POST["title"],
        $form_fname,
        $form_lname,
        $form_mname,
        $form_sex, // sex
        $form_dob, // dob
        $form_street, // street
        $form_postcode, // postal_code
        $form_city, // city
        "", // state
        $form_countrycode, // country_code
        "", // ss
        "", // occupation
        "", // phone_home
        "", // phone_biz
        "", // phone_contact
        "", // status
        "", // contact_relationship
        "", // referrer
        "", // referrerID
        "", // email
        "", // language
        "", // ethnoracial
        "", // interpreter
        "", // migrantseasonal
        "", // family_size
        "", // monthly_income
        "", // homeless
        "", // financial_review
        "$mypubpid",
        $pid,
        "", // providerID
        "", // genericname1
        "", // genericval1
        "", // genericname2
        "", // genericval2
        "", // billing_note
        "", // phone_cell
        "", // hipaa_mail
        "", // hipaa_voice
        "", // squad
        0,  // $pharmacy_id = 0,
        "", // $drivers_license = "",
        "", // $hipaa_notice = "",
        "", // $hipaa_message = "",
        $form_regdate
    );

    newEmployerData($pid);
    newHistoryData($pid);
    newInsuranceData($pid, "primary");
    newInsuranceData($pid, "secondary");
    newInsuranceData($pid, "tertiary");

  // Set referral source separately because we don't want it messed
  // with later by newPatientData().
    if ($refsource = trim((string) $_POST["refsource"])) {
        sqlQuery("UPDATE patient_data SET referral_source = ? " .
        "WHERE pid = ?", [$refsource, $pid]);
    }

    // Dispatch the modern PatientCreatedEvent so listeners that subscribe to
    // the canonical patient lifecycle event (e.g. those wired through
    // PatientService::databaseInsert()) see chart-UI patient creates too.
    if (is_int($pid)) {
        $newPatientRow = QueryUtils::querySingleRow(
            "SELECT * FROM patient_data WHERE pid = ?",
            [$pid]
        );
        (new PatientCreatedEventNotifier(
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(),
            ServiceContainer::getLogger(),
        ))->notify($pid, $newPatientRow);
    }
}
?>
<html>
<body>
<script>
<?php
if ($alertmsg) {
    echo "alert(" . js_escape($alertmsg) . ");\n";
}

$demographicsUrl = OEGlobalsBag::getInstance()->getString('rootdir') . '/patient_file/summary/demographics.php?'
    . QueryString::buildUntyped(['set_pid' => $pid, 'is_new' => '1']);
echo 'window.location = ' . js_escape($demographicsUrl) . ';' . PHP_EOL;
?>
</script>

</body>
</html>
