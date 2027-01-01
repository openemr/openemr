<?php

/**
 * Encounter form save script.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Set $sessionAllowWrite to true since the encounter is written to the session via setencounter() below.
$sessionAllowWrite = true;
require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\OeUI\RenderFormFieldHelper;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\EncounterService;
use OpenEMR\Services\FacilityService;
use OpenEMR\Services\ListService;
use OpenEMR\Services\PatientIssuesService;
use OpenEMR\Services\PatientService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');
$pid = PatientSessionUtil::getPid();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$facilityService = new FacilityService();
$encounterService = new EncounterService();
$patientService = new PatientService();

// Get patient UUID
/**
 * @global $pid
 */
$patient = $patientService->findByPid($pid);
if (empty($patient)) {
    (new \OpenEMR\Common\Logging\SystemLogger())->error("newpatient/save.php: Patient not found, this should never happen");
    die("Patient not found");
}
$puuid = UuidRegistry::uuidToString($patient['uuid']);

if (InputString::of(CurrentRequest::get()->request, 'mode') == 'new' && (OEGlobalsBag::getInstance()->get('enc_service_date') == 'hide_both' || OEGlobalsBag::getInstance()->get('enc_service_date') == 'show_edit')) {
    $date = (new DateTime())->format('Y-m-d H:i:s');
} elseif (InputString::of(CurrentRequest::get()->request, 'mode') == 'update' && (OEGlobalsBag::getInstance()->get('enc_service_date') == 'hide_both' || OEGlobalsBag::getInstance()->get('enc_service_date') == 'show_new')) {
    $enc_from_id = sqlQuery("SELECT `encounter` FROM `form_encounter` WHERE `id` = ?", [intval(InputString::of(CurrentRequest::get()->request, 'id'))]);
    $enc = $encounterService->getEncounterById($enc_from_id['encounter']);
    $enc_data = $enc->getData();
    $date = $enc_data[0]['date'];
} else {
    $date = CurrentRequest::get()->request->has('form_date') ? DateTimeToYYYYMMDDHHMMSS(InputString::of(CurrentRequest::get()->request, 'form_date')) : null;
}
$defaultPosCode = $encounterService->getPosCode(InputString::of(CurrentRequest::get()->request, 'facility_id'));
$onset_date = CurrentRequest::get()->request->has('form_onset_date') ? DateTimeToYYYYMMDDHHMMSS(InputString::of(CurrentRequest::get()->request, 'form_onset_date')) : null;
$sensitivity = InputString::of(CurrentRequest::get()->request, 'form_sensitivity');
// An empty sensitivity means none, so a malformed one must not be saved as empty.
if ($sensitivity === null && CurrentRequest::get()->request->has('form_sensitivity')) {
    AccessDeniedHelper::deny('newpatient/save.php: malformed sensitivity', 'security-access');
}
$pc_catid = InputString::of(CurrentRequest::get()->request, 'pc_catid') ?? '';
$facility_id = InputString::of(CurrentRequest::get()->request, 'facility_id');
$billing_facility = InputString::of(CurrentRequest::get()->request, 'billing_facility') ?? '';
$reason = InputString::of(CurrentRequest::get()->request, 'reason');
$mode = InputString::of(CurrentRequest::get()->request, 'mode');
$referral_source = InputString::of(CurrentRequest::get()->request, 'form_referral_source');
$class_code = InputString::of(CurrentRequest::get()->request, 'class_code') ?? '';
$pos_code = (InputString::isBlank(CurrentRequest::get()->request, 'pos_code')) ? $defaultPosCode : InputString::of(CurrentRequest::get()->request, 'pos_code');
$in_collection = InputString::of(CurrentRequest::get()->request, 'in_collection');
$parent_enc_id = InputString::of(CurrentRequest::get()->request, 'parent_enc_id');
// The form's validation empties hidden fields, so a hidden Visit Category arrives without a choice.
$pc_catid_hidden = !RenderFormFieldHelper::shouldDisplayFormField(
    OEGlobalsBag::getInstance()->getString('enc_enable_visit_category'),
    $mode === 'update' ? RenderFormFieldHelper::FORM_STATE_EDIT : RenderFormFieldHelper::FORM_STATE_NEW
);
if ($pc_catid_hidden && in_array($pc_catid, ['', '_blank'], true)) {
    $pc_catid = null;
    if ($mode === 'new') {
        // Like the calendar, use an office visit when no default is set.
        $default_catid = OEGlobalsBag::getInstance()->getString('default_visit_category');
        if (in_array($default_catid, ['', '_blank'], true)) {
            $default_catid = '5';
        }
        // A follow-up takes its parent's category.
        $parent_catid = QueryUtils::fetchSingleValue(
            'SELECT `pc_catid` FROM `form_encounter` WHERE `id` = ? AND `pid` = ?',
            'pc_catid',
            [$parent_enc_id, $pid]
        );
        $pc_catid = $parent_catid ?: $default_catid;
    }
}
$encounter_provider = InputString::of(CurrentRequest::get()->request, 'provider_id');
$referring_provider_id = InputString::of(CurrentRequest::get()->request, 'referring_provider_id');
// save therapy group if exist in external_id column
$external_id = InputString::of(CurrentRequest::get()->request, 'form_gid') ?? '';
$ordering_provider_id = InputString::of(CurrentRequest::get()->request, 'ordering_provider_id');
$taxonomyRequest = Request::createFromGlobals()->request;
$provider_taxonomy = $taxonomyRequest->has('provider_taxonomy') ? $taxonomyRequest->getString('provider_taxonomy') : null;

$discharge_disposition = InputString::of(CurrentRequest::get()->request, 'discharge_disposition');
$discharge_disposition = $discharge_disposition != '_blank' ? $discharge_disposition : null;

$facilityresult = $facilityService->getById($facility_id);
$facility = $facilityresult['name'];

$normalurl = "patient_file/encounter/encounter_top.php";

$nexturl = $normalurl;

$provider_id = $session->get('authUserID') ?: 0;
$provider_id = $encounter_provider ?: $provider_id;

$encounter_type = InputString::of(CurrentRequest::get()->request, 'encounter_type') ?? '';
$encounter_type_code = null;
$encounter_type_description = null;
// we need to lookup the codetype and the description from this if we have one
if (!empty($encounter_type)) {
    $listService = new ListService();
    $option = $listService->getListOption('encounter-types', $encounter_type);
    $encounter_type_code = $option['codes'] ?? null;
    if (!empty($encounter_type_code)) {
        $codeService = new CodeTypesService();
        $encounter_type_description = $codeService->lookup_code_description($encounter_type_code) ?? null;
    } else {
        // we don't have any codes installed here so we will just use the encounter_type
        $encounter_type_code = $encounter_type;
        $encounter_type_description = $option['title'];
    }
}
// RM - class_code can't be empty - use default class or if default not set take first in the list
if (empty($class_code)) {
    // use default from Value Set ActEncounterCode list
    $listService = new ListService();
    $option = $listService->getOptionsByListName('_ActEncounterCode'); // get all classes
    // find the default
    foreach ($option as $code) {
        if ($code['is_default']) {
            $class_code = $code['option_id'];
            break;
        }
    }
    if (empty($class_code)) {
     // what to do? if no default set use first entry ?
        $class_code = $option[0]['option_id'];
    }
}
// Prepare encounter data
$encounterData = [
    'date' => $date,
    'onset_date' => $onset_date,
    'sensitivity' => $sensitivity,
    'facility_id' => $facility_id,
    'facility' => $facility,
    'billing_facility' => $billing_facility,
    'reason' => $reason,
    'referral_source' => $referral_source,
    'class_code' => $class_code,
    'pos_code' => $pos_code,
    'in_collection' => $in_collection,
    'provider_id' => $provider_id,
    'referring_provider_id' => $referring_provider_id,
    'ordering_provider_id' => $ordering_provider_id,
    'discharge_disposition' => $discharge_disposition,
    'external_id' => $external_id,
    'encounter_type_code' => $encounter_type_code,
    'encounter_type_description' => $encounter_type_description,
    'pid' => $pid,
    'parent_encounter_id' => $parent_enc_id,
    'user' => $session->get('authUser'),
    'group' => $session->get('authProvider'),
];

// Without a category, an update leaves the stored one alone.
if ($pc_catid !== null) {
    $encounterData['pc_catid'] = $pc_catid;
}

// Only a posted field changes the choice: a form without the select leaves the stored one alone.
if ($provider_taxonomy !== null) {
    $encounterData['provider_taxonomy'] = $provider_taxonomy;
}

if ($mode == 'new') {
    $result = $encounterService->insertEncounter($puuid, $encounterData);
    if (!$result->isValid()) {
        // Handle errors
        die("Error creating encounter: " . var_export($result->getValidationMessages(), true));
    }
    $encounter = $result->getData()[0]['eid'];
} elseif ($mode == 'update') {
    $id = InputString::of(CurrentRequest::get()->request, "id");
    // Get encounter UUID
    $encResult = QueryUtils::querySingleRow('SELECT `uuid`, `pid`, `encounter` FROM `form_encounter` WHERE `id` = ?', [$id]);
    if (!is_array($encResult)) {
        AccessDeniedHelper::deny('newpatient/save.php: encounter not found', 'security-access', Response::HTTP_NOT_FOUND);
    }
    // The saved encounter becomes the session's below, so the user must hold its sensitivity,
    // which also keeps them from lowering it.
    $encPid = EncounterFormAccess::canonicalId($encResult['pid'] ?? null);
    $encNumber = EncounterFormAccess::canonicalId($encResult['encounter'] ?? null);
    if ($encPid === null || $encNumber === null) {
        AccessDeniedHelper::deny('newpatient/save.php: encounter not found', 'security-access', Response::HTTP_NOT_FOUND);
    }
    (new EncounterSensitivityGuard())->requireMayOpen($encPid, $encNumber);
    $euuid = UuidRegistry::uuidToString($encResult['uuid']);

    $result = $encounterService->updateEncounter($puuid, $euuid, $encounterData);
    if (!$result->isValid()) {
        // Handle errors
        die("Error updating encounter: " . var_export($result->getValidationMessages(), true));
    }
    $encounter = $result->getData()[0]['eid'];
} else {
    die("Unknown mode '" . text($mode ?? '') . "'");
}

setencounter($encounter);

// Update the list of issues associated with this encounter.
// always delete the issues for this encounter
$patientIssueService = new PatientIssuesService();
$patientIssueService->replaceIssuesForEncounter((string) $pid, (string) EncounterSessionUtil::getEncounter(), CurrentRequest::get()->request->all('issues'));

$result4 = sqlStatement("SELECT fe.encounter,fe.date,openemr_postcalendar_categories.pc_catname FROM form_encounter AS fe " .
    " left join openemr_postcalendar_categories on fe.pc_catid=openemr_postcalendar_categories.pc_catid  WHERE fe.pid = ? order by fe.date desc", [$pid]);
?>
<html>
<body>
    <script>
        EncounterDateArray = Array();
        CalendarCategoryArray = Array();
        EncounterIdArray = Array();
        Count = 0;
        <?php
        if (sqlNumRows($result4) > 0) {
            while ($rowresult4 = sqlFetchArray($result4)) {
                ?>
        EncounterIdArray[Count] =<?php echo js_escape($rowresult4['encounter']); ?>;
        EncounterDateArray[Count] =<?php echo js_escape(oeFormatShortDate(date("Y-m-d", strtotime((string) $rowresult4['date'])))); ?>;
        CalendarCategoryArray[Count] =<?php echo js_escape(xl_appt_category($rowresult4['pc_catname'])); ?>;
        Count++;
                <?php
            }
        }
        ?>

        // Get the left_nav window, and the name of its sibling (top or bottom) frame that this form is in.
        // This works no matter how deeply we are nested

        var my_left_nav = top.left_nav;
        var w = window;
        for (; w.parent != top; w = w.parent) ;
        var my_win_name = w.name;
        my_left_nav.setPatientEncounter(EncounterIdArray, EncounterDateArray, CalendarCategoryArray);
        top.restoreSession();
        <?php if ($mode === 'new') { ?>
        my_left_nav.setEncounter(<?php echo js_escape(oeFormatShortDate($date)) . ", " . js_escape($encounter) . ", window.name"; ?>);
        // Load the tab set for the new encounter, w is usually the RBot frame.
        w.location.href = '<?php echo "$rootdir/patient_file/encounter/encounter_top.php"; ?>';
        <?php } else { // not new encounter ?>
        // Always return to encounter summary page.
        window.location.href = '<?php echo "$rootdir/patient_file/encounter/forms.php"; ?>';
        <?php } // end if not new encounter ?>

    </script>
</body>
</html>
