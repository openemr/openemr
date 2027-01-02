<?php

/**
 * Encounter form save script.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @author    Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\FormAclGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FacilityService;
use OpenEMR\Services\FormService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$id = EncounterFormAccess::requireRequestId(CurrentRequest::get()->request, 'id', 'newGroupEncounter');
FormAclGuard::assertCanSave('newGroupEncounter', $id);
$group_id = EncounterFormAccess::requireOpenGroup('newGroupEncounter', ['write']);
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'newGroupEncounter');

$facilityService = new FacilityService();

$provider_id = $userauthorized ? $session->get('authUserID') : 0;

$date             = (CurrentRequest::get()->request->has('form_date'))            ? DateToYYYYMMDD(InputString::of(CurrentRequest::get()->request, 'form_date')) : '';
$onset_date       = (CurrentRequest::get()->request->has('form_onset_date'))      ? DateToYYYYMMDD(InputString::of(CurrentRequest::get()->request, 'form_onset_date')) : '';
$sensitivity      = InputString::of(CurrentRequest::get()->request, 'form_sensitivity');
// An empty sensitivity means none, so a malformed one must not be saved as empty.
if ($sensitivity === null && CurrentRequest::get()->request->has('form_sensitivity')) {
    AccessDeniedHelper::deny('newGroupEncounter/save.php: malformed sensitivity', 'security-access');
}
$sensitivity      ??= '';
$pc_catid         = InputString::of(CurrentRequest::get()->request, 'pc_catid') ?? '';
$facility_id      = InputString::of(CurrentRequest::get()->request, 'facility_id') ?? '';
$billing_facility = InputString::of(CurrentRequest::get()->request, 'billing_facility') ?? '';
$reason           = InputString::of(CurrentRequest::get()->request, 'reason') ?? '';
$mode             = InputString::of(CurrentRequest::get()->request, 'mode') ?? '';
$referral_source  = InputString::of(CurrentRequest::get()->request, 'form_referral_source') ?? '';
$pos_code         = InputString::of(CurrentRequest::get()->request, 'pos_code') ?? '';
$counselors       = (isset($_POST['counselors']) && is_array($_POST['counselors']))  ?  implode(', ', $_POST['counselors']) : $provider_id;


$facilityresult = $facilityService->getById($facility_id);
$facility = $facilityresult['name'];

if ($mode === 'new') {
    $provider_id = $userauthorized ? $session->get('authUserID') : 0;
    $encounter = QueryUtils::generateId();
    (new FormService())->addForm(
        $encounter,
        "New Therapy Group Encounter",
        sqlInsert(
            "INSERT INTO form_groups_encounter SET
                date = ?,
                onset_date = ?,
                reason = ?,
                facility = ?,
                pc_catid = ?,
                facility_id = ?,
                billing_facility = ?,
                sensitivity = ?,
                referral_source = ?,
                group_id = ?,
                encounter = ?,
                pos_code = ?,
                provider_id = ?,
                counselors = ?",
            [
                $date,
                $onset_date,
                $reason,
                $facility,
                $pc_catid,
                $facility_id,
                $billing_facility,
                $sensitivity,
                $referral_source,
                $group_id,
                $encounter,
                $pos_code,
                $provider_id,
                $counselors
            ]
        ),
        "newGroupEncounter",
        null,
        $userauthorized,
        $date
    );
} elseif ($mode === 'update') {
    $id = EncounterFormAccess::requirePositiveFormId($id, 'newGroupEncounter');
    $result = sqlQuery("SELECT encounter, sensitivity FROM form_groups_encounter WHERE id = ?", [$id]);
    if ($result['sensitivity'] && !AclMain::aclCheckCore('sensitivities', $result['sensitivity'])) {
        AccessDeniedHelper::deny('Unauthorized access to sensitive group encounter');
    }

    $encounter = $result['encounter'];
    // See view.php to allow or disallow updates of the encounter date.
    $datepart = "";
    $sqlBindArray = [];
    if (AclMain::aclCheckCore('encounters', 'date_a')) {
        $datepart = "date = ?, ";
        $sqlBindArray[] = $date;
    }
    array_push(
        $sqlBindArray,
        $onset_date,
        $reason,
        $facility,
        $pc_catid,
        $facility_id,
        $billing_facility,
        $sensitivity,
        $referral_source,
        $counselors,
        $pos_code,
        $id
    );
    sqlStatement(
        "UPDATE form_groups_encounter SET
            $datepart
            onset_date = ?,
            reason = ?,
            facility = ?,
            pc_catid = ?,
            facility_id = ?,
            billing_facility = ?,
            sensitivity = ?,
            referral_source = ?,
            counselors = ?,
            pos_code = ? WHERE id = ?",
        $sqlBindArray
    );
} else {
    die("Unknown mode '" . text($mode) . "'");
}

$normalurl = 'patient_file/encounter/encounter_top.php?' . http_build_query([
    'set_encounter' => $encounter,
    'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
]);

$nexturl = $normalurl;

// todo - check else solution
// setencounter($encounter);

/*// Update the list of issues associated with this encounter.
sqlStatement("DELETE FROM issue_encounter WHERE " .
  "pid = ? AND encounter = ?", array($pid,$encounter) );
if (is_array($_POST['issues'])) {
  foreach ($_POST['issues'] as $issue) {
    $query = "INSERT INTO issue_encounter ( pid, list_id, encounter ) VALUES (?,?,?)";
    sqlStatement($query, array($pid,$issue,$encounter));
  }
}*/

$result4 = sqlStatement("SELECT fe.encounter,fe.date,openemr_postcalendar_categories.pc_catname FROM form_groups_encounter AS fe " .
    " left join openemr_postcalendar_categories on fe.pc_catid=openemr_postcalendar_categories.pc_catid  WHERE fe.group_id = ? order by fe.date desc", [$group_id]);
?>
<html>
<body>
<script>
    EncounterDateArray=new Array;
    CalendarCategoryArray=new Array;
    EncounterIdArray=new Array;
    Count=0;
        <?php
        if (sqlNumRows($result4) > 0) {
            while ($rowresult4 = sqlFetchArray($result4)) {
                ?>
        EncounterIdArray[Count]=<?php echo js_escape($rowresult4['encounter']); ?>;
    EncounterDateArray[Count]=<?php echo js_escape(oeFormatShortDate(date("Y-m-d", strtotime((string) $rowresult4['date'])))); ?>;
    CalendarCategoryArray[Count]=<?php echo js_escape(xl_appt_category($rowresult4['pc_catname'])); ?>;
            Count++;
                <?php
            }
        }
        ?>
     top.window.parent.left_nav.setPatientEncounter(EncounterIdArray,EncounterDateArray,CalendarCategoryArray);
 top.restoreSession();
<?php
if ($mode === 'new') {
    $shortDate = oeFormatShortDate($date);
    $shortDate = is_string($shortDate) ? $shortDate : '';
    ?>
    //todo - checking necessary
    if(parent.left_nav) {
        parent.left_nav.setEncounter(<?php echo js_escape($shortDate) . ", " . js_escape((string) $encounter) . ", window.name"; ?>);
        //console.log('new - parent.left_nav is defined');
    }
    else {
        parent.parent.frames["left_nav"].setEncounter(<?php echo js_escape($shortDate) . ", " . js_escape((string) $encounter) . ", window.name"; ?>);
        //console.log('new - parent.left_nav is undefined');
    }
<?php } // end if new encounter ?>
    if(parent.left_nav) {
        parent.left_nav.loadFrame('enc2', window.name, <?php echo js_escape($nexturl); ?>);
        //console.log('modify - parent.left_nav is defined');
    }
    else {
        parent.parent.frames["left_nav"].loadFrame('enc2', parent.name, <?php echo js_escape($nexturl); ?>);
        //console.log('modify - parent.left_nav is undefined');
    }
</script>

</body>
</html>
