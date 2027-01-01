<?php

/**
 * new_comprehensive_save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2009-2017 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Set $sessionAllowWrite to true since the new patient pid is written to the session via setpid() below.
$sessionAllowWrite = true;
require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Http\RawPostParser;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\PatientBeforeCreatedAuxEvent;
use OpenEMR\Patient\UnsavedContactData;
use OpenEMR\Services\ContactAddressService;
use OpenEMR\Services\ContactService;
use OpenEMR\Services\EmployerService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

if (!AclMain::aclCheckCore('patients', 'demo', '', ['write', 'addonly'])) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo: New Patient", xl("New Patient"));
}

$postedFields = [];
$patientFormUnreadable = false;
try {
    $postedFields = \OpenEMR\Common\Http\RawPostParser::fromGlobals()->applyToGlobals();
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
$alertmsg = '';
if (!empty($_POST["form_pubpid"])) {
    $form_pubpid = trim((string) $_POST["form_pubpid"]);
    $result = sqlQuery("SELECT count(*) AS count FROM patient_data WHERE " .
    "pubpid = ?", [$form_pubpid]);
    if ($result['count']) {
        // Error, not unique.
        $alertmsg = xl('Warning: Patient ID is not unique!');
    }
}

require_once("$srcdir/options.inc.php");

// Update patient_data and employer_data:
// First, we prepare the data for insert into DB by querying the layout
// fields to see what valid fields we have to insert from the post we are receiving
$newdata = [];
$newdata['patient_data'] = [];
$newdata['employer_data'] = [];
$fres = sqlStatement("SELECT * FROM layout_options " .
  "WHERE form_id = 'DEM' AND (uor > 0 OR field_id = 'pubpid') AND field_id != '' " .
  "ORDER BY group_id, seq");
$addressFieldsToSave = [];
while ($frow = sqlFetchArray($fres)) {
    $data_type = $frow['data_type'];
    $field_id  = $frow['field_id'];
    $colname   = $field_id;
    $tblname   = 'patient_data';
    if (str_starts_with((string) $field_id, 'em_')) {
        $colname = substr((string) $field_id, 3);
        $tblname = 'employer_data';
    }

  // get value only if field exist in $_POST (prevent deleting of field with disabled attribute)
    // TODO: why is this a different conditional than demographics_save.php...
    if ($data_type == 54) { // address list
        $addressFieldsToSave[$field_id] = get_layout_form_value($frow);
    } elseif (isset($_POST["form_$field_id"]) || $field_id == "pubpid") {
        $value = get_layout_form_value($frow);
        $newdata[$tblname][$colname] = $value;
    }
}

// Use the global helper to use the PatientService to create a new patient
// The result contains the pid, so use that to set the global session pid
$pid = updatePatientData(null, $newdata['patient_data'], true);
if (empty($pid)) {
    die("Internal error: setpid(" . text($pid) . ") failed!");
}
setpid($pid);
if (!OEGlobalsBag::getInstance()->getBoolean('omit_employers')) {
    (new EmployerService())->updateEmployerData($pid, $newdata['employer_data'], true, $newdata['patient_data']);
}

$addressNotice = '';
if (!empty($addressFieldsToSave)) {
    try {
        // TODO: we would handle other types of address fields here, for now we will just go through and populate the patient
        // address information
        foreach ($addressFieldsToSave as $addressFieldData) {
            // if we need to save other kinds of addresses we could do that here with our field column...
            if (!empty($addressFieldData)) {
                $contactService = new ContactService();
                $contact = $contactService->getOrCreateForEntity('patient_data', $pid);
                $contactAddressService = new ContactAddressService();
                $contactAddressService->saveAddressesForContact($contact->get_id(), $addressFieldData);
            }
        }
    } catch (\Throwable $e) {
        ServiceContainer::getLogger()->error("Fatal error in address processing", [
            'pid' => $pid,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
        // The patient exists now, so say what is missing instead of failing: a retry would add a second patient.
        $addressNotice = UnsavedContactData::notice(UnsavedContactData::Addresses);
        $alertmsg = $alertmsg === '' ? $addressNotice : $alertmsg . PHP_EOL . $addressNotice;
    }
}

/**
 * Parse demographics data to listeners who want data that is not directly available in
 * the patient_data table on update
 */
// PatientBeforeCreatedAuxEvent merges posted data over the server pid.
// A restored field named pid must not send Weno to a different chart.
$listenerPost = $_POST;
unset($listenerPost['pid']);
OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(new PatientBeforeCreatedAuxEvent($pid, $listenerPost, $addressNotice), PatientBeforeCreatedAuxEvent::EVENT_HANDLE);


newHistoryData($pid);
// no need to save insurance for simple demos
if (!OEGlobalsBag::getInstance()->getBoolean('simplified_demographics')) {
    $insuranceTypes = [1 => 'primary'];
    // Dont save more than one insurance since only one is allowed / save space in DB
    if (!OEGlobalsBag::getInstance()->getBoolean('insurance_only_one')) {
        $insuranceTypes[2] = 'secondary';
        $insuranceTypes[3] = 'tertiary';
    }

    $insuranceNotice = '';
    foreach ($insuranceTypes as $n => $insuranceType) {
        // The form names each insurance field i<n><field>, and its select lists form_i<n><field>.
        // Read the restored $_POST. The request bag still holds the truncated body.
        $field = static fn(string $name): ?string => RawPostParser::postedString($postedFields, "i{$n}{$name}");
        $select = static fn(string $name): ?string => RawPostParser::postedString($postedFields, "form_i{$n}{$name}");

        try {
            newInsuranceData(
                $pid,
                $insuranceType,
                $field('provider'),
                $field('policy_number'),
                $field('group_number'),
                $field('plan_name'),
                $field('subscriber_lname'),
                $field('subscriber_mname'),
                $field('subscriber_fname'),
                $select('subscriber_relationship'),
                $field('subscriber_ss'),
                DateToYYYYMMDD($field('subscriber_DOB')),
                $field('subscriber_street'),
                $field('subscriber_postal_code'),
                $field('subscriber_city'),
                $select('subscriber_state'),
                $select('subscriber_country'),
                $field('subscriber_phone'),
                $field('subscriber_employer'),
                $field('subscriber_employer_street'),
                $field('subscriber_employer_city'),
                $field('subscriber_employer_postal_code'),
                $select('subscriber_employer_state'),
                $select('subscriber_employer_country'),
                $field('copay'),
                $select('subscriber_sex'),
                DateToYYYYMMDD($field('effective_date')),
                $field('accept_assignment')
            );
        } catch (SqlQueryException $e) {
            // As with the addresses: the patient exists, so say what is missing instead of failing.
            ServiceContainer::getLogger()->error('Could not save the insurance of a new patient', [
                'pid' => $pid,
                'insurance_type' => $insuranceType,
                'exception' => $e,
            ]);
            $insuranceNotice = xl('Not all of the insurance information was saved. Please check it.');
        }
    }
    if ($insuranceNotice !== '') {
        $alertmsg = $alertmsg === '' ? $insuranceNotice : $alertmsg . PHP_EOL . $insuranceNotice;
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
