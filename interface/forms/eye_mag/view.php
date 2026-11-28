<?php

/**
 * forms/eye_mag/view.php
 *
 * Central view for the eye_mag form.  Here is where all new data is entered
 * New forms are created via new.php and then this script is displayed.
 * Edit requests come here too...
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ray Magauran <rmagauran@gmail.com>
 * @copyright Copyright (c) 2016- Raymond Magauran <rmagauran@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\EyeMag\EyeFormData;

use function OpenEMR\Forms\EyeMag\Clinical\display_VisualAcuitiesModern;
use function OpenEMR\Forms\EyeMag\Clinical\display_wear_colgroup;
use function OpenEMR\Forms\EyeMag\Clinical\display_wear_comment_tail_cells;
use function OpenEMR\Forms\EyeMag\Clinical\display_wear_distance_cells;
use function OpenEMR\Forms\EyeMag\Clinical\display_wear_header_cells;
use function OpenEMR\Forms\EyeMag\Clinical\display_wear_lower_cells;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_dilation_med_options;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_ensure_handout_category;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_iop_method_options;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_material_ids;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_motility_display_preference;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_prior_refractions;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_report_documents;

require_once(__DIR__ . "/../../globals.php");
require_once(OEGlobalsBag::getInstance()->getSrcDir() . "/FeeSheetHtml.class.php");
include_once(__DIR__ . "/php/eye_mag_functions.php");

$session = SessionWrapperFactory::getInstance()->getActiveSession();


$form_name   = "eye_mag";
$form_folder = "eye_mag";
$Form_Name   = "Eye Exam";
$id          = intval($_REQUEST['id'] ?? 0);
$form_id     = $id;
$action      = $_REQUEST['action'] ?? null;
$finalize    = $_REQUEST['finalize'] ?? null;
$display     = $_REQUEST['display'] ?? null;
// $pid and $encounter are set by globals.php from the session; use them
// instead of request parameters.
$pid = (int) $pid; // @phpstan-ignore variable.undefined (set by globals.php)
$encounter = (int) $encounter; // @phpstan-ignore variable.undefined (set by globals.php)
$refresh     = $_REQUEST['refresh'] ?? null;

// Get user preferences, for this user
$query  = "SELECT * FROM form_eye_mag_prefs where PEZONE='PREFS' AND (id=?) ORDER BY id,ZONE_ORDER,ordering";
$result = sqlStatement($query, [$session->get('authUserID')]);
while ($prefs = sqlFetchArray($result)) {
    $LOCATION = $prefs['LOCATION'];
    ${$LOCATION} = text($prefs['GOVALUE']);
}
$session = SessionWrapperFactory::getInstance()->getActiveSession();
// These settings are sticky user preferences linked to a given page.
// Could do ALL preferences this way instead of the modified extract above...
// mdsupport - user_settings prefix
$uspfx = "EyeFormSettings_";
$setting_tabs_left  = prevSetting($uspfx, 'setting_tabs_left', 'setting_tabs_left', '0');
$setting_HPI        = prevSetting($uspfx, 'setting_HPI', 'setting_HPI', '1');
$setting_PMH        = prevSetting($uspfx, 'setting_PMH', 'setting_PMH', '1');
$setting_EXT        = prevSetting($uspfx, 'setting_EXT', 'setting_EXT', '1');
$setting_ANTSEG     = prevSetting($uspfx, 'setting_ANTSEG', 'setting_ANTSEG', '1');
$setting_RETINA     = prevSetting($uspfx, 'setting_RETINA', 'setting_RETINA', '1');
$setting_SDRETINA   = prevSetting($uspfx, 'setting_SDRETINA', 'setting_SDRETINA', '1');
$setting_NEURO      = prevSetting($uspfx, 'setting_NEURO', 'setting_NEURO', '1');
$setting_IMPPLAN    = prevSetting($uspfx, 'setting_IMPPLAN', 'setting_IMPPLAN', '1');

// Verify the requested form exists and belongs to the session's active patient and encounter.
if ($id > 0) {
    $formOwner = QueryUtils::querySingleRow(
        "SELECT pid, encounter FROM forms WHERE form_id = ? AND formdir = 'eye_mag' AND deleted != '1'",
        [$id]
    );
    if ($formOwner === false) {
        http_response_code(404);
        die(xlt('Form not found'));
    }
    if ((int) $formOwner['pid'] !== $pid || (int) $formOwner['encounter'] !== $encounter) {
        ServiceContainer::getLogger()->warning(
            "An attempt was made to view an eye form belonging to a different patient or encounter",
            ['user-id' => $session->get('authUserID') ?? '', 'requested-form-id' => $id, 'session-pid' => $pid, 'session-encounter' => $encounter]
        );
        EventAuditLogger::getInstance()->newEvent(
            "security-access",
            $session->get('authUser') ?? '',
            $session->get('authProvider') ?? '',
            0,
            "Unauthorized attempt to view eye form " . $id . " for pid " . $pid
        );
        http_response_code(404);
        die(xlt('Form not found'));
    }
}


$materialsHandoutCategoryId = eye_mag_ensure_handout_category();
$iopMethodOptions = eye_mag_iop_method_options();
$motilityDisplay = eye_mag_motility_display_preference();
$motilityCsrfToken = EyeFormData::text(CsrfUtils::collectCsrfToken($session));


// Older encounters can be missing one or more form_eye_* child rows. Use LEFT JOIN
// so the form still loads; the defaults below fill any columns that are absent.
$query10 = "select  *,form_encounter.date as encounter_date

               from forms
               left join form_encounter on forms.encounter=form_encounter.encounter and forms.pid=form_encounter.pid
               left join form_eye_base on forms.form_id=form_eye_base.id and forms.pid=form_eye_base.pid
               left join form_eye_hpi on forms.form_id=form_eye_hpi.id and forms.pid=form_eye_hpi.pid
               left join form_eye_ros on forms.form_id=form_eye_ros.id and forms.pid=form_eye_ros.pid
               left join form_eye_vitals on forms.form_id=form_eye_vitals.id and forms.pid=form_eye_vitals.pid
               left join form_eye_acuity on forms.form_id=form_eye_acuity.id and forms.pid=form_eye_acuity.pid
               left join form_eye_refraction on forms.form_id=form_eye_refraction.id and forms.pid=form_eye_refraction.pid
               left join form_eye_biometrics on forms.form_id=form_eye_biometrics.id and forms.pid=form_eye_biometrics.pid
               left join form_eye_external on forms.form_id=form_eye_external.id and forms.pid=form_eye_external.pid
               left join form_eye_antseg on forms.form_id=form_eye_antseg.id and forms.pid=form_eye_antseg.pid
               left join form_eye_postseg on forms.form_id=form_eye_postseg.id and forms.pid=form_eye_postseg.pid
               left join form_eye_neuro on forms.form_id=form_eye_neuro.id and forms.pid=form_eye_neuro.pid
               left join form_eye_locking on forms.form_id=form_eye_locking.id and forms.pid=form_eye_locking.pid
                    where
                    forms.deleted != '1'  and
                    forms.formdir='eye_mag' and
                    forms.form_id =? and
                    forms.pid =? and
                    forms.encounter =? ";

$encounter_data = sqlQuery($query10, [$id, $pid, $encounter]);
if (!is_array($encounter_data)) {
    $encounter_data = [];
}
@extract($encounter_data);
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$iopMethodOptions = eye_mag_iop_method_options();
// Default columns from joined form_eye_* tables so PHPStan can verify them after @extract.
$ACT ??= null; $ACT10CCDIST ??= null; $ACT10CCNEAR ??= null; $ACT10SCDIST ??= null; $ACT10SCNEAR ??= null;
$ACT11CCDIST ??= null; $ACT11CCNEAR ??= null; $ACT11SCDIST ??= null; $ACT11SCNEAR ??= null;
$ACT1CCDIST ??= null; $ACT1CCNEAR ??= null; $ACT1SCDIST ??= null; $ACT1SCNEAR ??= null; $ACT2CCDIST ??= null;
$ACT2CCNEAR ??= null; $ACT2SCDIST ??= null; $ACT2SCNEAR ??= null; $ACT3CCDIST ??= null; $ACT3CCNEAR ??= null;
$ACT3SCDIST ??= null; $ACT3SCNEAR ??= null; $ACT4CCDIST ??= null; $ACT4CCNEAR ??= null; $ACT4SCDIST ??= null;
$ACT4SCNEAR ??= null; $ACT5CCDIST ??= null; $ACT5CCNEAR ??= null; $ACT5SCDIST ??= null; $ACT5SCNEAR ??= null;
$ACT6CCDIST ??= null; $ACT6CCNEAR ??= null; $ACT6SCDIST ??= null; $ACT6SCNEAR ??= null; $ACT7CCDIST ??= null;
$ACT7CCNEAR ??= null; $ACT7SCDIST ??= null; $ACT7SCNEAR ??= null; $ACT8CCDIST ??= null; $ACT8CCNEAR ??= null;
$ACT8SCDIST ??= null; $ACT8SCNEAR ??= null; $ACT9CCDIST ??= null; $ACT9CCNEAR ??= null; $ACT9SCDIST ??= null;
$ACT9SCNEAR ??= null; $AMSLEROD ??= null; $AMSLEROS ??= null; $ANTSEG_COMMENTS ??= null; $ARNEARODVA ??= null;
$ARNEAROSVA ??= null; $ARODADD ??= null; $ARODAXIS ??= null; $ARODCYL ??= null; $ARODPRISM ??= null;
$ARODSPH ??= null; $ARODVA ??= null; $AROSADD ??= null; $AROSAXIS ??= null; $AROSCYL ??= null;
$AROSPRISM ??= null; $AROSSPH ??= null; $AROSVA ??= null; $ASSOCIATED1 ??= null; $ASSOCIATED2 ??= null;
$ASSOCIATED3 ??= null; $ATROPINE ??= null; $BALANCED ??= null; $BINOCVA ??= null; $CACCDIST ??= null;
$CACCNEAR ??= null; $CC1 ??= null; $CC2 ??= null; $CC3 ??= null; $CHRONIC1 ??= null; $CHRONIC2 ??= null;
$CHRONIC3 ??= null; $CONTEXT1 ??= null; $CONTEXT2 ??= null; $CONTEXT3 ??= null; $CRCOMMENTS ??= null;
$CRODAXIS ??= null; $CRODCYL ??= null; $CRODSPH ??= null; $CRODVA ??= null; $CROSAXIS ??= null;
$CROSCYL ??= null; $CROSSPH ??= null; $CROSVA ??= null; $CTLBRANDOD ??= null; $CTLBRANDOS ??= null;
$CTLBRAND_list_OD ??= null; $CTLBRAND_list_OS ??= null; $CTLMANUFACTUREROD ??= null;
$CTLMANUFACTUREROS ??= null; $CTLODADD ??= null; $CTLODAXIS ??= null; $CTLODBC ??= null; $CTLODCYL ??= null;
$CTLODDIAM ??= null; $CTLODSPH ??= null; $CTLODVA ??= null; $CTLOSADD ??= null; $CTLOSAXIS ??= null;
$CTLOSBC ??= null; $CTLOSCYL ??= null; $CTLOSDIAM ??= null; $CTLOSSPH ??= null; $CTLOSVA ??= null;
$CTLSUPPLIEROD ??= null; $CTLSUPPLIEROS ??= null; $CTL_COMMENTS ??= null; $CYCLOGYL ??= null;
$CYCLOMYDRIL ??= null; $DACCDIST ??= null; $DACCNEAR ??= null; $DIL_MEDS ??= null; $DIL_RISKS ??= null;
$DIMODPUPILSIZE1 ??= null; $DIMODPUPILSIZE2 ??= null; $DIMOSPUPILSIZE1 ??= null; $DIMOSPUPILSIZE2 ??= null;
$DURATION1 ??= null; $DURATION2 ??= null; $DURATION3 ??= null; $EXT_COMMENTS ??= null; $GLAREODVA ??= null;
$GLAREOSVA ??= null; $HERTELBASE ??= null; $HPI1 ??= null; $HPI2 ??= null; $HPI3 ??= null; $IMP ??= null;
$IOPTIME ??= null; $LADNEXA ??= null; $LBROW ??= null; $LCAROTID ??= null; $LCNV ??= null; $LCNVII ??= null;
$LIODVA ??= null; $LIOSVA ??= null; $LLF ??= null; $LLL ??= null; $LMCT ??= null; $LMRD ??= null;
$LOCATION1 ??= null; $LOCATION2 ??= null; $LOCATION3 ??= null; $LOCKED ??= null; $LOCKEDBY ??= null;
$LTEMPART ??= null; $LUL ??= null; $LVFISSURE ??= null; $MODIFY1 ??= null; $MODIFY2 ??= null;
$MODIFY3 ??= null; $MOTILITYNORMAL ??= null; $MOTILITY_LI ??= null; $MOTILITY_LL ??= null;
$MOTILITY_LLIO ??= null; $MOTILITY_LLSO ??= null; $MOTILITY_LR ??= null; $MOTILITY_LRIO ??= null;
$MOTILITY_LRSO ??= null; $MOTILITY_LS ??= null; $MOTILITY_RI ??= null; $MOTILITY_RL ??= null;
$MOTILITY_RLIO ??= null; $MOTILITY_RLSO ??= null; $MOTILITY_RR ??= null; $MOTILITY_RRIO ??= null;
$MOTILITY_RRSO ??= null; $MOTILITY_RS ??= null; $MRNEARODVA ??= null; $MRNEAROSVA ??= null; $MRODADD ??= null;
$MRODAXIS ??= null; $MRODCYL ??= null; $MRODPRISM ??= null; $MRODSPH ??= null; $MRODVA ??= null;
$MROSADD ??= null; $MROSAXIS ??= null; $MROSCYL ??= null; $MROSPRISM ??= null; $MROSSPH ??= null;
$MROSVA ??= null; $NEO25 ??= null; $NEURO_COMMENTS ??= null; $NPC ??= null; $ODAC ??= null; $ODACD ??= null;
$ODAPD ??= null; $ODAXIALLENGTH ??= null; $ODCMT ??= null; $ODCOINS ??= null; $ODCOLOR ??= null;
$ODCONJ ??= null; $ODCORNEA ??= null; $ODCUP ??= null; $ODDISC ??= null; $ODGONIO ??= null;
$ODHERTEL ??= null; $ODIOPAP ??= null; $ODIOPFTN ??= null; $ODIOPPOST ??= null; $ODIOPTPN ??= null;
$ODIRIS ??= null; $ODK1 ??= null; $ODK2 ??= null; $ODK2AXIS ??= null; $ODKTHICKNESS ??= null;
$ODLENS ??= null; $ODLT ??= null; $ODMACULA ??= null; $ODNPA ??= null; $ODPDMeasured ??= null;
$ODPERIPH ??= null; $ODPUPILREACTIVITY ??= null; $ODPUPILSIZE1 ??= null; $ODPUPILSIZE2 ??= null;
$ODREDDESAT ??= null; $ODSCHIRMER1 ??= null; $ODSCHIRMER2 ??= null; $ODTBUT ??= null; $ODVESSELS ??= null;
$ODVF ??= null; $ODVF1 ??= null; $ODVF2 ??= null; $ODVF3 ??= null; $ODVF4 ??= null; $ODVITREOUS ??= null;
$ODW2W ??= null; $OSAC ??= null; $OSACD ??= null; $OSAPD ??= null; $OSAXIALLENGTH ??= null; $OSCMT ??= null;
$OSCOINS ??= null; $OSCOLOR ??= null; $OSCONJ ??= null; $OSCORNEA ??= null; $OSCUP ??= null; $OSDISC ??= null;
$OSGONIO ??= null; $OSHERTEL ??= null; $OSIOPAP ??= null; $OSIOPFTN ??= null; $OSIOPPOST ??= null;
$OSIOPTPN ??= null; $OSIRIS ??= null; $OSK1 ??= null; $OSK2 ??= null; $OSK2AXIS ??= null;
$OSKTHICKNESS ??= null; $OSLENS ??= null; $OSLT ??= null; $OSMACULA ??= null; $OSNPA ??= null;
$OSPDMeasured ??= null; $OSPERIPH ??= null; $OSPUPILREACTIVITY ??= null; $OSPUPILSIZE1 ??= null;
$OSPUPILSIZE2 ??= null; $OSREDDESAT ??= null; $OSSCHIRMER1 ??= null; $OSSCHIRMER2 ??= null; $OSTBUT ??= null;
$OSVESSELS ??= null; $OSVF ??= null; $OSVF1 ??= null; $OSVF2 ??= null; $OSVF3 ??= null; $OSVF4 ??= null;
$OSVITREOUS ??= null; $OSW2W ??= null; $PAMODVA ??= null; $PAMOSVA ??= null; $PHODVA ??= null;
$PHOSVA ??= null; $PUPIL_COMMENTS ??= null; $PUPIL_NORMAL ??= null; $QUALITY1 ??= null; $QUALITY2 ??= null;
$QUALITY3 ??= null; $RADNEXA ??= null; $RBROW ??= null; $RCAROTID ??= null; $RCNV ??= null; $RCNVII ??= null;
$RETINA_COMMENTS ??= null; $RLF ??= null; $RLL ??= null; $RMCT ??= null; $RMRD ??= null; $RTEMPART ??= null;
$RUL ??= null; $RVFISSURE ??= null; $SCNEARODVA ??= null; $SCNEAROSVA ??= null; $SCODVA ??= null;
$SCOSVA ??= null; $SEVERITY1 ??= null; $SEVERITY2 ??= null; $SEVERITY3 ??= null; $STEREOPSIS ??= null;
$TIMING1 ??= null; $TIMING2 ??= null; $TIMING3 ??= null; $TROPICAMIDE ??= null; $VERTFUSAMPS ??= null;
$WETTYPE ??= null; $alert ??= null; $confused ??= null; $encounter_date ??= null; $oriented ??= null;
$provider_id ??= null; $VF_UNABLE ??= null;
// End column defaults.
$id = $form_id;

[$ODIOPTARGET, $OSIOPTARGET] = getIOPTARGETS($pid, $id, $provider_id);

$query          = "SELECT * FROM patient_data where pid=?";
$pat_data       =  EyeFormData::row(QueryUtils::querySingleRow($query, [$pid]));

$query          = "SELECT * FROM users where id = ?";
$prov_data      = EyeFormData::row(QueryUtils::querySingleRow($query, [$provider_id]));

// Encounter-level long-form material supplied to the patient after the visit.
// This lives outside the 3,000-character per-diagnosis Plan column.

$CRODPRISM ??= '';
$CROSPRISM ??= '';
$clinicalBPDD = trim(EyeFormData::text($encounter_data['BPDD'] ?? ''));
if ($clinicalBPDD === '' && is_numeric($ODPDMeasured ?? null) && is_numeric($OSPDMeasured ?? null)) {
    $clinicalBPDD = rtrim(rtrim(number_format(EyeFormData::number($ODPDMeasured) + EyeFormData::number($OSPDMeasured), 2, '.', ''), '0'), '.');
}
$materialsRow = QueryUtils::querySingleRow(
    "SELECT content, include_text, handout_document_id, handout_document_ids, report_document_ids FROM form_eye_mag_materials WHERE form_id=? AND pid=?",
    [$id, $pid]
);
$materialsToPrint = $materialsRow['content'] ?? '';
$materialsTextIncluded = EyeFormData::integer($materialsRow['include_text'] ?? 0) === 1;
$materialsHandoutIds = eye_mag_material_ids($materialsRow ?: []);
$materialsReportDocuments = eye_mag_report_documents($pid, $encounter);
$materialsHandouts = [];
$materialsHandoutResult = QueryUtils::sqlStatementThrowException(
    "SELECT DISTINCT d.id, d.name, d.url, d.foreign_id
       FROM documents d
       JOIN categories_to_documents ctd ON ctd.document_id = d.id
       JOIN categories c ON c.id = ctd.category_id
  LEFT JOIN categories p ON p.id = c.parent
      WHERE d.deleted = 0
        AND (d.mimetype = 'application/pdf' OR LOWER(d.url) LIKE '%.pdf')
        AND (d.foreign_id = ? OR d.foreign_id IN (0, -1))
        AND ((c.name = 'Handouts' AND p.name = 'Patient Education')
             OR c.name = 'Patient Education/Handouts')
   ORDER BY COALESCE(NULLIF(d.name, ''), d.url)",
    [$pid]
);
while ($materialsHandout = QueryUtils::fetchArrayFromResultSet($materialsHandoutResult)) {
    $materialsHandouts[] = $materialsHandout;
}


$query = "SELECT * FROM users WHERE id=?";
$pcp_data =  EyeFormData::row(QueryUtils::querySingleRow($query, [$pat_data['providerID']]));
$ref_data =  EyeFormData::row(QueryUtils::querySingleRow($query, [$pat_data['ref_providerID']]));
$insurance_info[1] = getInsuranceData($pid, "primary");
$insurance_info[2] = getInsuranceData($pid, "secondary");
$insurance_info[3] = getInsuranceData($pid, "tertiary");
$ins_coA = $insurance_info[1]['provider_name'];
$ins_coB = $insurance_info[2]['provider_name'];
$ins_coC = $insurance_info[3]['provider_name'];
// build $PMSFH array
global $priors;
global $earlier;
$PMSFH = build_PMSFH($pid);
$fs = new FeeSheetHtml();
/*
  Two windows anywhere with the same chart open is not compatible with the autosave feature.
  Data integrity problems will arise.
  We use a random number generated for each instance - each time the form is opened - == uniqueID.
  If:   the form is LOCKED
        and the LOCKEDBY variable != uniqueID
        and less than one hour has passed since it was locked
  then: a pop-up signals READ-ONLY mode.
  This user can take control if they wish.  If they confirm yes, take control,
  LOCKEDBY is changed to their uniqueID,
  Any other instance of the form cannot save data, and if they try,
  they will receive a popup saying hey buddy, you lost ownership, entering READ-ONLY mode.
  "Do you want to take control" is offered, should they wish to regain write privileges
  If they stay in READ-ONLY mode, the fields are locked and submit_form is not allowed...
  In READ-ONLY mode, the form is refreshed via ajax every 15 seconds with changed fields' css
  background-color attribute set to purple.
  Once the active user with write privileges closes their instance of the form, the form_id is unlocked.
  READ-ONLY users stay read only if they do nothing.
 */

$warning = 'nodisplay';
$uniqueID = mt_rand();
$warning_text = 'READ-ONLY mode.';

if (!$LOCKED || !$LOCKEDBY) { //no one else has write privs.
    $LOCKEDBY = $uniqueID;
    $LOCKED = '1';
} else {
    //warning.  This form is locked by another user.
    $warning = ""; //remove nodisplay class
    $take_ownership = $uniqueID;
}

/**
 * Remove TIME component from $encounter_date (which is in DATETIME format) to just get the date,
 * since OpenEMR assumes input is yyyy-mm-dd.
 */
$dated = new DateTime($encounter_data['encounter_date']);
$dated = $dated->format('Y-m-d');
$visit_date = oeFormatShortDate($dated);

if (!$form_id && !$encounter) {
    echo text($encounter) . "-" . text($form_id) . xlt('No encounter...');
    exit;
}

if ($refresh !== null && $refresh !== 'fullscreen') {
    match ($refresh) {
        "PMSFH" => (function () use ($id, $pid): void {
            echo display_PRIOR_section("PMSFH", $id, $id, $pid);
        })(),
        "PMSFH_panel" => (function () use ($PMSFH): void {
            echo show_PMSFH_panel($PMSFH);
        })(),
        "page" => send_json_values($PMSFH),
        "GFS" => display_GlaucomaFlowSheet($pid, 'byday', $dated),
        /** Reload prior exams and return the visual-acuity history after an AJAX refresh. */
        "VAHx" => (function () use ($id, $pid, &$priors, $dated): void {
            priors_select("ALL", $id, $id, EyeFormData::text($pid));
            echo display_VisualAcuitiesModern($pid, is_array($priors) ? array_map(EyeFormData::row(...), $priors) : [], EyeFormData::text($dated));
        })(),
        default => null,
    };
    exit;
}
?><!DOCTYPE html>
<html>
  <head>
      <title> <?php echo xlt('Chart'); ?>: <?php echo text($pat_data['fname']) . " " . text($pat_data['lname']) . " " . text($visit_date); ?></title>
      <meta name="description" content="OpenEMR: Eye Exam" />
      <meta name="author" content="OpenEMR: Ophthalmology" />


      <?php Header::setupHeader([ 'jquery-ui', 'jquery-ui-redmond','datetime-picker', 'dialog' ,'jscolor', 'chart' ]); ?>
      <link rel="stylesheet" href="../../forms/<?php echo $form_folder; ?>/css/style.css?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;vfutp=1&amp;overaction=6&amp;impplan=2&amp;vitals=1&amp;drawing-dialog=1&amp;fullscreen=4&amp;panel-layout=1&amp;pencil-body=1&amp;fullwidth=1&amp;share=3&amp;canvas-header=3&amp;va-center=3&amp;cb=<?php echo time(); ?>" type="text/css">
      <link rel="stylesheet" href="../../forms/<?php echo $form_folder; ?>/css/dotphrases.css?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>" type="text/css">
      <script>window.eyeMagDpCssV = "<?php echo attr(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>";</script>

  </head>
  <!--Need a margin-top due to fixed nav, move to style.css to separate view stuff? Long way from that... -->
  <body class="bgcolor2" background="<?php echo OEGlobalsBag::getInstance()->get('backpic')?>" style="margin:5px 0 0 0;">

  <div id="tabs_left" class="tabs ui-tabs ui-widget-content ui-corner-all nodisplay">
      <ul class="ui-tabs-nav ui-helper-reset ui-helper-clearfix ui-corner-all">

          <li id="tabs-left-HPI" class="btn-primary">
              <span><?php echo xlt('HPI'); ?></span>
          </li>
          <li id="tabs-left-PMH" class="btn-primary">
              <span><?php echo xlt('PMH'); ?></span>
          </li>
          <li id="tabs-left-EXT" class="btn-primary">
              <span><?php echo xlt('Ext'); ?></span>
          </li>
          <li id="tabs-left-ANTSEG" class="btn-primary">
              <span><?php echo xlt('Ant'); ?></span>
          </li>
          <li id="tabs-left-RETINA" class="btn-primary">
              <span><?php echo xlt('Retina'); ?></span>
          </li>
          <li id="tabs-left-NEURO" class="btn-primary">
              <span><?php echo xlt('Neuro'); ?></span>
          </li>
          <li id="tabs-left-IMPPLAN" class="btn-primary">
              <span><?php echo xlt('Imp'); ?></span>
          </li>

      </ul>
  </div>

    <?php
      menu_overhaul_top($pid, $encounter);
    ?><br /><br />

    <div id="page-wrapper" data-role="page">
      <div id="Layer2" name="Layer2" class="nodisplay">
      </div>
      <div id="Layer3" name="Layer3" class="container-fluid">
        <?php
        $output_priors = priors_select("ALL", $id, $id, EyeFormData::text($pid));

        menu_overhaul_left($pid, $encounter);
        //define if this is a new or est patients for coding auto-suggestions
            //TODO: develop logic to recognize post-op visits 99024
            // if a prior encounter within 90 days are procedures with a global period still in effect, then post-op code
        ?>
          <script>
              var Code_new_est = <?php
                if ($output_priors == '') {
                    echo xlj("New");
                } else {
                    echo xlj("Est");
                }
                ?>;
          </script>
        <!-- start form -->
        <form method="post" action="<?php echo OEGlobalsBag::getInstance()->get('rootdir');?>/forms/<?php echo $form_folder; ?>/save.php?mode=update" id="eye_mag" class="eye_mag pure-form" name="eye_mag">
          <input type="hidden" id="csrf_token_form" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken($session)); ?>">
          <div id="Layer1" name="Layer1" class="display">
            <div id="warning" name="warning" class="alert alert-warning <?php echo $warning; ?>">
              <span type="button" class="close" data-dismiss="alert">&times;</span>
              <h4><?php echo xlt('Warning'); ?>!
                <?php echo text($warning_text); ?></h4>
            </div>

            <!-- start form_container for the main body of the form -->
            <div class="body_top text-center row" id="form_container" name="form_container">
              <input type="hidden" name="menustate" id="menustate" value="start">
              <input type="hidden" name="form_folder" id="form_folder" value="<?php echo attr($form_folder); ?>">
              <input type="hidden" name="form_id" id="form_id" value="<?php echo attr($form_id); ?>">
              <input type="hidden" name="pid" id="pid" value="<?php echo attr($pid); ?>">
              <?php
              // Dot phrases visible to this user: their own (private + shared) + all active shared rows.
                $dpAuthUserID = EyeFormData::integer($session->get('authUserID') ?? 0);
                $dpIsAdmin = \OpenEMR\Common\Acl\AclMain::aclCheckCore('admin', 'super');
                $dpQuery = "SELECT id,phrase_key,name,owner_uid,visibility,content_type,content,zones,improvement_of
                          FROM form_eye_dotphrases
                          WHERE owner_uid=? OR (visibility='shared' AND active=1)
                          ORDER BY CASE WHEN owner_uid=? THEN 1 ELSE 0 END,name,id";
                $dpResult = QueryUtils::sqlStatementThrowException($dpQuery, [$dpAuthUserID, $dpAuthUserID]);
                $dpPhrases = [];
                $dpPhraseMeta = [];
                while ($dpRow = QueryUtils::fetchArrayFromResultSet($dpResult)) {
                    $dpRow = EyeFormData::textRow(EyeFormData::row($dpRow));
                    $dpPhrases[$dpRow['phrase_key']] = ($dpRow['content_type'] === 'object')
                      ? json_decode($dpRow['content'], true)
                      : $dpRow['content'];
                    $dpPhraseMeta[$dpRow['phrase_key']] = [
                      'id'            => EyeFormData::integer($dpRow['id']),
                      'name'          => $dpRow['name'],
                      'owner_uid'     => EyeFormData::integer($dpRow['owner_uid']),
                      'visibility'    => $dpRow['visibility'],
                      'zones'         => $dpRow['zones'],
                      'improvement_of'=> EyeFormData::integer($dpRow['improvement_of'] ?? 0),
                    ];
                }
                $dpJsonAttrs = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG;
                $dpPatientName = trim((EyeFormData::text($pat_data['fname'] ?? '')) . ' ' . (EyeFormData::text($pat_data['lname'] ?? '')));
                $dpProviderName = trim((EyeFormData::text($prov_data['fname'] ?? '')) . ' ' . (EyeFormData::text($prov_data['lname'] ?? '')));
                $dpAge = '';
                if (EyeFormData::text($pat_data['DOB'] ?? '') !== '' && EyeFormData::text($pat_data['DOB'] ?? '') !== '0000-00-00') {
                    try {
                        $dpAge = EyeFormData::text((new DateTime(EyeFormData::text($pat_data['DOB'])))->diff(new DateTime($dated))->y);
                    } catch (DateMalformedStringException) {
                        $dpAge = '';
                    }
                }
                $dpSubstitutions = [
                  'PATIENT_NAME' => $dpPatientName,
                  'FIRST_NAME'   => EyeFormData::text($pat_data['fname'] ?? ''),
                  'LAST_NAME'    => EyeFormData::text($pat_data['lname'] ?? ''),
                  'DOB'          => EyeFormData::text($pat_data['DOB'] ?? '') !== '' && EyeFormData::text($pat_data['DOB'] ?? '') !== '0000-00-00' ? oeFormatShortDate(EyeFormData::text($pat_data['DOB'] ?? '')) : '',
                  'AGE'          => $dpAge,
                  'PRONOUN'      => $pat_data['pronoun'] ?? '',
                  'PROVIDER'     => $dpProviderName,
                  'VISIT_DATE'   => $visit_date,
                ];
                ?>
              <input type="hidden" name="DOTPHRASES_USER" id="DOTPHRASES_USER" value="<?php echo attr(json_encode($dpPhrases, $dpJsonAttrs | JSON_THROW_ON_ERROR)); ?>">
              <input type="hidden" name="DOTPHRASES_META" id="DOTPHRASES_META" value="<?php echo attr(json_encode($dpPhraseMeta, $dpJsonAttrs | JSON_THROW_ON_ERROR)); ?>">
              <input type="hidden" name="DOTPHRASES_AUTH" id="DOTPHRASES_AUTH" value="<?php echo attr((string) $dpAuthUserID); ?>">
              <input type="hidden" name="DOTPHRASES_ADMIN" id="DOTPHRASES_ADMIN" value="<?php echo attr($dpIsAdmin ? '1' : '0'); ?>">
              <input type="hidden" name="DOTPHRASES_SUBST" id="DOTPHRASES_SUBST" value="<?php echo attr(json_encode($dpSubstitutions, $dpJsonAttrs | JSON_THROW_ON_ERROR)); ?>">
              <input type="hidden" name="encounter" id="encounter" value="<?php echo attr($encounter); ?>">
              <input type="hidden" name="visit_date" id="visit_date" value="<?php echo attr($encounter_date); ?>">
              <input type="hidden" name="PREFS_VA" id="PREFS_VA" value="<?php echo attr($VA ?? ''); ?>">
              <input type="hidden" name="PREFS_W" id="PREFS_W" value="<?php echo attr($W ?? ''); ?>">
              <input type="hidden" name="PREFS_W_width" id="PREFS_W_width" value="<?php echo attr($W_width ?? ''); ?>">
              <input type="hidden" name="PREFS_MR" id="PREFS_MR" value="<?php echo attr($MR ?? ''); ?>">
              <input type="hidden" name="PREFS_MR_width" id="PREFS_MR_width" value="<?php echo attr($MR_width ?? ''); ?>">
              <input type="hidden" name="PREFS_CR" id="PREFS_CR" value="<?php echo attr($CR ?? ''); ?>">
              <input type="hidden" name="PREFS_CTL" id="PREFS_CTL" value="<?php echo attr($CTL ?? ''); ?>">
              <input type="hidden" name="PREFS_VAX" id="PREFS_VAX" value="<?php echo attr($VAX ?? ''); ?>">
              <input type="hidden" name="PREFS_VAHx" id="PREFS_VAHx" value="<?php echo attr($VAHx ?? '0'); ?>">
              <input type="hidden" name="PREFS_VAHX_EXCLUDE" id="PREFS_VAHX_EXCLUDE" value="<?php echo attr($VAHX_EXCLUDE ?? ''); ?>">
              <input type="hidden" name="PREFS_RXHX" id="PREFS_RXHX" value="<?php echo attr($RXHX ?? ''); ?>">
              <input type="hidden" name="PREFS_ADDITIONAL" id="PREFS_ADDITIONAL" value="<?php echo attr($ADDITIONAL ?? ''); ?>">
              <input type="hidden" name="PREFS_CLINICAL" id="PREFS_CLINICAL" value="<?php echo attr($CLINICAL ?? ''); ?>">
              <input type="hidden" name="PREFS_IOP" id="PREFS_IOP" value="<?php echo attr($IOP ?? ''); ?>">
              <input type="hidden" name="PREFS_EXAM" id="PREFS_EXAM" value="<?php echo attr($EXAM ?? ''); ?>">
              <input type="hidden" name="PREFS_CYL" id="PREFS_CYL" value="<?php echo attr($CYLINDER ?? ''); ?>">
              <input type="hidden" name="PREFS_HPI_VIEW" id="PREFS_HPI_VIEW" value="<?php echo attr($HPI_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_EXT_VIEW" id="PREFS_EXT_VIEW" value="<?php echo attr($EXT_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_ANTSEG_VIEW" id="PREFS_ANTSEG_VIEW" value="<?php echo attr($ANTSEG_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_RETINA_VIEW" id="PREFS_RETINA_VIEW" value="<?php echo attr($RETINA_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_SDRETINA_VIEW" id="PREFS_SDRETINA_VIEW" value="<?php echo attr($SDRETINA_VIEW ?? '1'); ?>">
              <input type="hidden" name="PREFS_NEURO_VIEW" id="PREFS_NEURO_VIEW" value="<?php echo attr($NEURO_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_ACT_VIEW" id="PREFS_ACT_VIEW" value="<?php echo attr($ACT_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_PMH_RIGHT" id="PREFS_PMH_RIGHT" value="<?php echo attr($PMH_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_HPI_RIGHT" id="PREFS_HPI_RIGHT" value="<?php echo attr($HPI_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_EXT_RIGHT" id="PREFS_EXT_RIGHT" value="<?php echo attr($EXT_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_ANTSEG_RIGHT" id="PREFS_ANTSEG_RIGHT" value="<?php echo attr($ANTSEG_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_RETINA_RIGHT" id="PREFS_RETINA_RIGHT" value="<?php echo attr($RETINA_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_SDRETINA_RIGHT" id="PREFS_SDRETINA_RIGHT" value="<?php echo attr($SDRETINA_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_NEURO_RIGHT" id="PREFS_NEURO_RIGHT" value="<?php echo attr($NEURO_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_IMPPLAN_RIGHT" id="PREFS_IMPPLAN_RIGHT" value="<?php echo attr($IMPPLAN_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_PANEL_RIGHT" id="PREFS_PANEL_RIGHT" value="<?php echo attr($PANEL_RIGHT ?? ''); ?>">
              <input type="hidden" name="PREFS_KB" id="PREFS_KB" value="<?php echo attr($KB_VIEW ?? ''); ?>">
              <input type="hidden" name="PREFS_TOOLTIPS" id="PREFS_TOOLTIPS" value="<?php echo attr($TOOLTIPS ?? ''); ?>">
              <input type="hidden" name="ownership" id="ownership" value="<?php echo attr($ownership ?? ''); ?>">
              <input type="hidden" name="PREFS_ACT_SHOW"  id="PREFS_ACT_SHOW" value="<?php echo attr($ACT_SHOW ?? ''); ?>">
              <input type="hidden" name="COPY_SECTION"  id="COPY_SECTION" value="">
              <input type="hidden" name="UNDO_ID"  id="UNDO_ID" value="<?php echo attr($UNDO_ID ?? ''); ?>">
              <input type="hidden" name="LOCKEDBY" id="LOCKEDBY" value="<?php echo attr($LOCKEDBY ?? ''); ?>">
              <input type="hidden" name="LOCKEDDATE" id="LOCKEDDATE" value="<?php echo attr($LOCKEDDATE ?? ''); ?>">
              <input type="hidden" name="LOCKED"  id="LOCKED" value="<?php echo attr($LOCKED ?? ''); ?>">
              <input type="hidden" name="uniqueID" id="uniqueID" value="<?php echo attr($uniqueID ?? ''); ?>">
              <input type="hidden" name="chart_status" id="chart_status" value="on">
              <input type="hidden" name="finalize"  id="finalize" value="0">
                <input type='hidden' name='setting_tabs_left' id='setting_tabs_left' value='<?php echo attr($setting_tabs_left); ?>'>
                <input type='hidden' name='setting_HPI' id='setting_HPI' value='<?php echo attr($setting_HPI); ?>'>
                <input type='hidden' name='setting_PMH' id='setting_PMH' value='<?php echo attr($setting_PMH); ?>'>
                <input type='hidden' name='setting_EXT' id='setting_EXT' value='<?php echo attr($setting_EXT); ?>'>
                <input type='hidden' name='setting_ANTSEG' id='setting_ANTSEG' value='<?php echo attr($setting_ANTSEG); ?>'>
                <input type='hidden' name='setting_RETINA' id='setting_RETINA' value='<?php echo attr($setting_RETINA); ?>'>
                <input type='hidden' name='setting_SDRETINA' id='setting_SDRETINA' value='<?php echo attr($setting_SDRETINA ?? '1'); ?>'>
                <input type='hidden' name='setting_NEURO' id='setting_NEURO' value='<?php echo attr($setting_NEURO); ?>'>
                <input type='hidden' name='setting_IMPPLAN' id='setting_IMPPLAN' value='<?php echo attr($setting_IMPPLAN); ?>'>

                <!-- start first div -->
              <div id="first" name="first" class="text_clinical" style="margin-bottom:20px;">
                <!-- start    HPI spinner -->
                <div class="loading" id="HPI_sections_loading" name="HPI_sections_loading"><i class="fa fa-spinner fa-spin"></i>
                </div>
                <!-- end      HPI spinner -->
                <?php (($CLINICAL ?? null) == '1') ? ($display_Add = "size100") : ($display_Add = "size50"); ?>
                <?php (($CLINICAL ?? null) == '0') ? ($display_Visibility = "display") : ($display_Visibility = "nodisplay"); ?>
                <!-- start    HPI_PMH row -->
                <div id="HPIPMH_sections" class="nodisplay">
                  <!-- start    HPI_section -->
                  <div id="HPI_1" name="HPI_1" class="<?php echo attr($display_Add); ?>">
                    <span class="anchor" id="HPI_anchor"></span>

                    <!-- start  HPI Left -->
                    <div id="HPI_left" name="HPI_left" class="exam_section_left borderShadow">
                      <div id="HPI_left_text" class="TEXT_class">
                        <span class="closeButton_2 fa fa-paint-brush" title="<?php echo xla('Open/Close the HPI Canvas'); ?>" id="BUTTON_DRAW_HPI" name="BUTTON_DRAW_HPI"></span>
                        <i class="closeButton_3 fa fa-database" title="<?php echo xla('Open/Close the detailed HPI panel'); ?>" id="BUTTON_QP_HPI" name="BUTTON_QP_HPI"></i>
                        <i class="closeButton_4 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and display Shorthand Codes."); ?>"></i>
                          <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Minimize this panel'); ?>" id="BUTTON_TAB_HPI" name="BUTTON_TAB_HPI"></i>

                          <b><?php echo xlt('HPI'); ?>:</b> <i class="fas fa-question-circle"></i><br />
                          <div id="tabs_wrapper" >
                            <div id="tabs_container">
                              <ul id="tabs">
                                <li id="tab0_CC" class="inactive"></li>
                                <li id="tab1_CC" class="active" >
                                    <a href="#tab1">
                                        <span class='fa fa-check'></span>
                                        <?php echo xlt('CC{{Chief Complaint}}'); ?> 1</a>
                                </li>
                                <li id="tab2_CC"><a href="#tab2">
                                        <?php if ($CC2 > '') {
                                            echo "<span class='fa fa-check'></span>";
                                        } ?><?php echo xlt('CC{{Chief Complaint}}'); ?> 2</a></li>
                                <li id="tab3_CC">
                                    <a href="#tab3"><?php if ($CC3 > '') {
                                            echo "<span class='fa fa-check'></span>";
                                                    } ?><?php echo xlt('CC{{Chief Complaint}}'); ?> 3</a></li>
                              </ul>
                            </div>
                            <div id="tabs_content_container" class="borderShadow">
                              <div id="tab1_CC_text" class="tab_content">
                                <table border="0" width="100%" cellspacing="0" cellpadding="0">
                                  <tr>
                                    <td class="pad10" colspan="2">
                                      <div class="kb kb_left">CC</div><b><span title="<?php echo xla('In the patient\'s words'); ?>"><?php echo xlt('Chief Complaint'); ?> 1:
                                      </span>  </b>
                                      <br />
                                      <textarea name="CC1" id="CC1" class="HPI_text" tabindex="10"><?php echo text($CC1); ?></textarea>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="top pad10">
                                      <span id="HPI_HELP" title="<?php echo xla('History of Present Illness: A detailed HPI may be completed by using either four or more HPI elements OR the status of three chronic or inactive problems.'); ?>"><?php echo xlt('HPI'); ?>:
                                        </span><div class="kb kb_left">HPI</div>
                                      <br />
                                      <textarea name="HPI1" id="HPI1" class="HPI_text" tabindex="21"><?php echo text($HPI1); ?></textarea>
                                      <br />
                                    </td>
                                    <td class="top pad10"><span id="CHRONIC_HELP" title="<?php echo xla('Chronic/Inactive Problems') . ":&nbsp\n" . xla('document 3 and their status to reach the detailed HPI level') . "&nbsp\n";
                                    echo "PMH items flagged as Chronic with a comment regarding status will automatically appear here.";?>"><?php echo xlt('Chronic Problems') ?>:</span>
                                      <span class="kb_off"><br /></span><div class="kb kb_right">CHRONIC1</div>
                                      <textarea name="CHRONIC1" id="CHRONIC1" class="HPI_text chronic_HPI" tabindex="22"><?php echo text($CHRONIC1); ?></textarea>
                                      <span class="kb_off"><br /></span><div class="kb kb_right">CHRONIC2</div><textarea name="CHRONIC2" id="CHRONIC2" class="HPI_text chronic_HPI" tabindex="23"><?php echo text($CHRONIC2); ?></textarea>
                                      <span class="kb_off"><br /></span><div class="kb kb_right">CHRONIC3</div><textarea name="CHRONIC3" id="CHRONIC3" class="HPI_text chronic_HPI" tabindex="24"><?php echo text($CHRONIC3); ?></textarea>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td colspan="2" class="center">
                                      <i id="CODE_HIGH_0" name="CODE_HIGH" class="CODE_HIGH fa fa-check nodisplay" value="1"></i>
                                      <span id="CODE_HIGH_HELP">
                                        <span class="detailed_HPI" name=""><?php echo xlt('Detailed HPI') ?>:</span>
                                        <span class="detail_4_elements" name=""><?php echo xlt('> 3 HPI elements'); ?></span> <?php echo xlt('OR{{as in AND/OR, ie. not an abbreviation}}'); ?>
                                        <span class="chronic_3_elements"><?php echo xlt('the status of three chronic/inactive problems'); ?></span>
                                      </span>
                                    </td>
                                  </tr>
                                </table>
                              </div>

                              <div id="tab2_CC_text" class="tab_content">
                                  <table class="CC_table" border="0" width="100%" cellspacing="0" cellpadding="0">
                                    <tr>
                                      <td class="top pad10" colspan="2">
                                        <b><span title="<?php echo xla('In the patient\'s words'); ?>"><?php echo xlt('Chief Complaint'); ?> 2:
                                        </span>  </b>
                                        <br />
                                        <textarea name="CC2" id="CC2" class="HPI_text CC_Box" tabindex="10"><?php echo text($CC2); ?></textarea>
                                      </td>
                                    </tr>
                                    <tr>
                                      <td class="top pad10">
                                        <span class="HPI_TITLE" title="<?php echo xla('History of Present Illness: A detailed HPI may be completed by using either four or more HPI elements OR the status of three chronic or inactive problems.'); ?>"><?php echo xlt('HPI'); ?> 2:
                                        </span>
                                        <br />
                                        <textarea name="HPI2" id="HPI2" class="HPI_text" tabindex="21"><?php echo text($HPI2); ?></textarea>
                                        <br />
                                      </td>
                                    </tr>
                                  </table>
                              </div>
                              <div id="tab3_CC_text" class="tab_content">
                                  <table class="CC_table" border="0" width="100%" cellspacing="0" cellpadding="0">
                                    <tr>
                                      <td class="top pad10" colspan="2">
                                        <b><span title="<?php echo xla('In the patient\'s words'); ?>"><?php echo xlt('Chief Complaint'); ?> 3:
                                        </span>  </b>
                                        <br />
                                        <textarea name="CC3" id="CC3" class="HPI_text CC_Box" tabindex="10"><?php echo text($CC3); ?></textarea>
                                      </td>
                                    </tr>
                                    <tr>
                                      <td class="top pad10">
                                        <span class="HPI_TITLE" title="<?php echo xla('History of Present Illness: A detailed HPI may be completed by using either four or more HPI elements OR the status of three chronic or inactive problems.'); ?>"><?php echo xlt('HPI'); ?> 3:
                                        </span>
                                        <br />
                                        <textarea name="HPI3" id="HPI3" class="HPI_text" tabindex="21"><?php echo text($HPI3); ?></textarea>
                                        <br />
                                      </td>
                                    </tr>
                                  </table>
                              </div>
                            </div>
                          </div>

                        <?php (($HPI_VIEW ?? null) != 2) ? ($display_HPI_view = "wide_textarea") : ($display_HPI_view = "narrow_textarea");?>
                        <?php ($display_HPI_view == "wide_textarea") ? ($marker = "fa-minus-square") : ($marker = "fa-plus-square");?>
                      </div>
                    </div>
                    <!-- end    HPI Left -->

                    <!-- start  HPI Right -->
                    <div id="HPI_right" name="HPI_right" class="exam_section_right borderShadow">
                        <?php display_draw_section("HPI", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                      <!-- start    QP_HPI_Build -->
                      <div id="QP_HPI" name="QP_HPI" class="QP_class left">
                        <div id="HPI_text_list" name="HPI_text_list">
                          <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_HPI" name="BUTTON_TEXTD_HPI" value="1"></span>
                          <b><?php echo xlt('HPI Elements'); ?>:</b> <br />
                          <div id="tabs_wrapper" >
                            <div id="tabs_container">
                              <ul id="tabs">
                                <li id="tab1_HPI_tab" class="active">
                                    <a href="#tab1"><?php if ($CC1 > '') {
                                            echo "<span class='fa fa-check'></span>";
                                                    } ?><?php echo xlt('HPI'); ?> 1</a>
                                </li>
                                <li id="tab2_HPI_tab">
                                    <a href="#tab2"><?php if ($CC2 > '') {
                                            echo "<span class='fa fa-check'></span>";
                                                    } ?><?php echo xlt('HPI'); ?> 2</a>
                                </li>
                                <li id="tab3_HPI_tab">
                                    <a href="#tab3"><?php if ($CC3 > '') {
                                            echo "<span class='fa fa-check'></span>";
                                                    } ?><?php echo xlt('HPI'); ?> 3</a>
                                </li>
                              </ul>
                            </div>
                            <div id="tabs_content_container" class="borderShadow">
                              <div id="tab1_HPI_text" class="tab_content">
                                <table>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Timing'); ?>:</b></td>
                                    <td>
                                      <textarea name="TIMING1" id="TIMING1" class="count_HPI" tabindex="30"><?php echo text($TIMING1); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('When and how often?'); ?></i><br /></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Context'); ?>:</b></td>
                                    <td>
                                      <textarea name="CONTEXT1" id="CONTEXT1" class="count_HPI" tabindex="31"><?php echo text($CONTEXT1); ?></textarea>
                                    </td>
                                    <td>
                                      <i><?php echo xlt('Does it occur in certain situations?'); ?></i>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Severity'); ?>:</b></td>
                                    <td>
                                      <textarea name="SEVERITY1" id="SEVERITY1" class="count_HPI" tabindex="32"><?php echo text($SEVERITY1); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('How bad is it? 0-10, mild, mod, severe?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td  class="right"><b><?php echo xlt('Modifying'); ?>:</b></td>
                                    <td>
                                      <textarea name="MODIFY1" id="MODIFY1" class="count_HPI" tabindex="33"><?php echo text($MODIFY1); ?></textarea>
                                    </td>
                                    <td><i ><?php echo xlt('Does anything make it better? Worse?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Associated'); ?>:</b></td>
                                    <td>
                                      <textarea name="ASSOCIATED1" id="ASSOCIATED1" class="count_HPI" tabindex="34"><?php echo text($ASSOCIATED1); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('Anything else occur at the same time?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Location'); ?>:</b></td>
                                    <td>
                                      <textarea name="LOCATION1" id="LOCATION1" class="count_HPI" tabindex="35"><?php echo text($LOCATION1); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('Where on your body does it occur?'); ?></i>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Quality'); ?>:</b></td>
                                    <td>
                                      <textarea name="QUALITY1" id="QUALITY1" class="count_HPI" tabindex="36"><?php echo text($QUALITY1); ?></textarea>
                                    </td>
                                    <td>
                                      <i><?php echo xlt('eg. aching, burning, radiating pain'); ?></i>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Duration'); ?>:</b></td>
                                    <td><textarea name="DURATION1" id="DURATION1" class="count_HPI" tabindex="37"><?php echo text($DURATION1); ?></textarea>
                                    </td>
                                    <td>
                                        <i><?php echo xlt('How long does it last?'); ?></i>
                                    </td>
                                  </tr>
                                </table>
                                <center>
                                  <i id="CODE_HIGH_1" name="CODE_HIGH" class="CODE_HIGH fa fa-check nodisplay" value="1"></i>
                                  <span id="CODE_HELP_1">
                                    <span class="detailed_HPI"><?php echo xlt('Detailed HPI') ?>:</span>
                                    <span class="detail_4_elements"><?php echo xlt('> 3 HPI elements'); ?></span> <?php echo xlt('OR{{as in AND/OR, ie. not an abbreviation}}'); ?>
                                    <span class="chronic_3_elements"><?php echo xlt('the status of three chronic/inactive problems'); ?></span>
                                  </span>
                                </center>

                              </div>
                              <div id="tab2_HPI_text" class="tab_content">
                                <table>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Timing'); ?>:</b></td>
                                    <td>
                                      <textarea name="TIMING2" id="TIMING2" tabindex="30" class="count_HPI"><?php echo text($TIMING2); ?></textarea>
                                    </td>
                                  </td><td><i><?php echo xlt('When and how often?'); ?></i><br /></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Context'); ?>:</b></td>
                                    <td>
                                      <textarea name="CONTEXT2" id="CONTEXT2" tabindex="31" class="count_HPI"><?php echo text($CONTEXT2); ?></textarea>
                                        <br />
                                    </td>
                                    <td>
                                      <i><?php echo xlt('Does it occur in certain situations?'); ?></i><br />
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Severity'); ?>:</b></td>
                                    <td>
                                      <textarea name="SEVERITY2" id="SEVERITY2" tabindex="32"><?php echo text($SEVERITY2); ?></textarea>
                                      </td>
                                      <td><i><?php echo xlt('How bad is it? 0-10, mild, mod, severe?'); ?></i>
                                      </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Modifying'); ?>:</b></td>
                                    <td>
                                      <textarea name="MODIFY2" id="MODIFY2" tabindex="33"  class="count_HPI"><?php echo text($MODIFY2); ?></textarea>
                                        </td>
                                        <td><i ><?php echo xlt('Does anything make it better? Worse?'); ?></i>
                                        </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Associated'); ?>:</b></td>
                                    <td>
                                      <textarea name="ASSOCIATED2" id="ASSOCIATED2" tabindex="34" class="count_HPI"><?php echo text($ASSOCIATED2); ?></textarea>
                                      </td>
                                      <td><i><?php echo xlt('Anything else occur at the same time?'); ?></i>
                                      </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Location'); ?>:</b></td>
                                    <td>
                                      <textarea name="LOCATION2" id="LOCATION2" tabindex="35" class="count_HPI"><?php echo text($LOCATION2); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('Where on your body does it occur?'); ?></i>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Quality'); ?>:</b></td>
                                    <td>
                                      <textarea name="QUALITY2" id="QUALITY2" tabindex="36" class="count_HPI"><?php echo text($QUALITY2); ?></textarea>

                                    </td><td>
                                    <i><?php echo xlt('eg. aching, burning, radiating pain'); ?></i>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Duration'); ?>:</b></td>
                                    <td><textarea name="DURATION2" id="DURATION2" tabindex="37" class="count_HPI"><?php echo text($DURATION2); ?></textarea>
                                    </td>
                                    <td>
                                      <i><?php echo xlt('How long does it last?'); ?></i>
                                    </td>
                                  </tr>
                                </table>
                                <center>
                                  <i id="CODE_HIGH_2" name="CODE_HIGH" class="CODE_HIGH fa fa-check nodisplay" value="1"></i>
                                  <span id="CODE_HELP_2">
                                    <span class="detailed_HPI"><?php echo xlt('Detailed HPI') ?>:</span>
                                    <span class="detail_4_elements"><?php echo xlt('> 3 HPI elements'); ?></span> <?php echo xlt('OR{{as in AND/OR, ie. not an abbreviation}}'); ?>
                                    <span class="chronic_3_elements"><?php echo xlt('the status of three chronic/inactive problems'); ?></span>
                                  </span>
                                </center>
                              </div>
                              <div id="tab3_HPI_text" class="tab_content">
                                <table>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Timing'); ?>:</b></td>
                                    <td>
                                      <textarea name="TIMING3" id="TIMING3" tabindex="30" class="count_HPI"><?php echo text($TIMING3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('When and how often?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Context'); ?>:</b></td>
                                    <td>
                                      <textarea name="CONTEXT3" id="CONTEXT3" tabindex="31"  class="count_HPI"><?php echo text($CONTEXT3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('Does it occur in certain situations?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Severity'); ?>:</b></td>
                                    <td>
                                      <textarea name="SEVERITY3" id="SEVERITY3" tabindex="32" class="count_HPI"><?php echo text($SEVERITY3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('How bad is it? 0-10, mild, mod, severe?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Modifying'); ?>:</b></td>
                                    <td>
                                      <textarea name="MODIFY3" id="MODIFY3" tabindex="33"  class="count_HPI"><?php echo text($MODIFY3); ?></textarea>
                                    </td>
                                    <td><i ><?php echo xlt('Does anything make it better? Worse?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Associated'); ?>:</b></td>
                                    <td>
                                      <textarea name="ASSOCIATED3" id="ASSOCIATED3" tabindex="34" class="count_HPI"><?php echo text($ASSOCIATED3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('Anything else occur at the same time?'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Location'); ?>:</b></td>
                                    <td>
                                      <textarea name="LOCATION3" id="LOCATION3" tabindex="35" class="count_HPI"><?php echo text($LOCATION3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('Where on your body does it occur?'); ?></i>
                                    </td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Quality'); ?>:</b></td>
                                    <td>
                                      <textarea name="QUALITY3" id="QUALITY3" tabindex="36" class="count_HPI"><?php echo text($QUALITY3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('eg. aching, burning, radiating pain'); ?></i></td>
                                  </tr>
                                  <tr>
                                    <td class="right"><b><?php echo xlt('Duration'); ?>:</b></td>
                                    <td>
                                      <textarea name="DURATION3" id="DURATION3" tabindex="37" class="count_HPI"><?php echo text($DURATION3); ?></textarea>
                                    </td>
                                    <td><i><?php echo xlt('How long does it last?'); ?></i></td>
                                  </tr>
                                </table>
                                <center>
                                  <i id="CODE_HIGH_3" name="CODE_HIGH" class="CODE_HIGH fa fa-check nodisplay" value="1"></i>
                                  <span ID="CODE_HELP_3">
                                    <span class="detailed_HPI"><?php echo xlt('Detailed HPI') ?>:</span>
                                    <span class="detail_4_elements"><?php echo xlt('> 3 HPI elements'); ?></span> <?php echo xlt('OR{{as in AND/OR, ie. not an abbreviation}}'); ?>
                                    <span class="chronic_3_elements"><?php echo xlt('the status of three chronic/inactive problems'); ?></span>
                                  </span>
                                </center>
                              </div>
                            </div>
                          </div>
                        </div>
                      </div>
                      <!-- end      QP_HPI -->
                    </div>
                    <!-- end    HPI Right -->
                  </div>
                  <!-- end      HPI_section -->
                  <!-- start    PMH_section -->
                  <div id="PMH_1" name="PMH_1" class="<?php echo attr($display_Add); ?> clear_both">
                    <span class="anchor" id="PMH_anchor"></span>
                    <!-- start  PMH Left -->
                    <div id="PMH_left" name="PMH_left" class="exam_section_left borderShadow">
                      <div id="PMH_left_text" class="TEXT_class">
                        <b class="left"><?php echo xlt('PMSFH{{Abbreviation for Past medical Surgical Family and Social History}}'); ?>:</b> <i class="fas fa-question-circle"></i><br />
                          <a class="closeButton_2 fa fa-list" title="<?php echo xla('Toggle the right-sided PMSFH panel'); ?>" id="right-panel-link" name="right-panel-link" href="#right-panel"></a>
                          <i class="closeButton_3 fa fa-paint-brush" title="<?php echo xla('Open/Close the PMH draw panel'); ?>" id="BUTTON_DRAW_PMH" name="BUTTON_DRAW_PMH"></i>
                        <i class="closeButton_4 fa fa-database" title="<?php echo xla('Open/Close the PMSFH panel'); ?>" id="BUTTON_QP_PMH" name="BUTTON_QP_PMH"></i>
                        <i class="closeButton_5 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and display Shorthand Codes"); ?>"></i>
                          <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Minimize this panel'); ?>" id="BUTTON_TAB_PMH" name="BUTTON_TAB_PMH"></i>

                        <?php (($PMH_VIEW ?? null) != 2) ? ($display_PMH_view = "wide_textarea") : ($display_PMH_view = "narrow_textarea");?>
                        <?php ($display_PMH_view == "wide_textarea") ? ($marker = "fa-minus-square") : ($marker = "fa-plus-square");?>
                        <div id="PMSFH_sections" name="PMSFH_sections">
                          <div id="Enter_PMH" name="Enter_PMH" class="PMH_class">
                              <iframe id="iframe" name="iframe"
                                src="../../forms/eye_mag/a_issue.php?uniqueID=<?php echo attr_url($uniqueID); ?>&form_type=POH&pid=<?php echo attr_url($pid); ?>&encounter=<?php echo attr_url($encounter); ?>&form_id=<?php echo attr_url($form_id); ?>"
                                width="510" height="380" scrolling= "yes" frameBorder= "0" >
                              </iframe>
                          </div>
                        </div>
                      </div>
                    </div>
                    <!-- end    PMH Left -->
                    <!-- start  PMH Right -->
                    <div id="PMH_right" name="PMH_right" class="exam_section_right borderShadow">
                      <a class="nodisplay left_PMSFH_tab" id="right-panel-link" href="#right-panel">
                        <img src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/eye_mag/images/PMSFHx.png">
                      </a>
                      <?php display_draw_section("PMH", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                      <div id="QP_PMH" name="QP_PMH" class="QP_class" style="max-height:100%">
                        <?php echo display_PRIOR_section("PMSFH", $id, $id, $pid); ?>
                      </div>
                    </div>
                    <!-- end    PMH Right -->
                  </div>
                  <!-- end      PMH_section -->
                </div>
                <!-- end    HPI_PMH row -->
              </div>
              <!-- end first div -->

              <div id="clinical_anchor" name="clinical_anchor" class="clear_both"></div>
              <br />

              <!-- start of the CLINICAL BOX -->
                <?php
                $wearValues = [];
                $count_rx = 0;
                $wearRows = QueryUtils::fetchRecords(
                    "SELECT * FROM form_eye_mag_wearing WHERE PID=? AND FORM_ID=? AND ENCOUNTER=? ORDER BY RX_NUMBER",
                    [$pid, $form_id, $encounter]
                );
                foreach ($wearRows as $wearing) {
                    ++$count_rx;
                    $wearing = EyeFormData::textRow(EyeFormData::row($wearing));
                    foreach (['OD', 'OS'] as $eye) {
                        $wearing[$eye . 'PRISM'] = trim($wearing[$eye . 'PRISM'] ?? '')
                            ?: trim(trim(($wearing[$eye . 'HPD'] ?? '') . ' ' . ($wearing[$eye . 'HBASE'] ?? ''))
                                . ' ' . trim(($wearing[$eye . 'VPD'] ?? '') . ' ' . ($wearing[$eye . 'VBASE'] ?? '')));
                    }
                    $wearValues[$count_rx] = $wearing;
                }

                // Data for the Wear shortcuts. Prior W uses every Wear entry
                // from the most recent earlier Eye Form; Last Rx uses the most
                // recently dispensed spectacle prescription (never a contact lens).
                $wearImports = ['prior' => [], 'lastRx' => null];
                $priorWearVisit = QueryUtils::querySingleRow(
                    "SELECT FORM_ID, ENCOUNTER
                       FROM form_eye_mag_wearing
                      WHERE PID=? AND FORM_ID < ?
                      ORDER BY FORM_ID DESC, RX_NUMBER ASC
                      LIMIT 1",
                    [$pid, $form_id]
                );
                if (!empty($priorWearVisit['FORM_ID'])) {
                    $priorWearResult = QueryUtils::sqlStatementThrowException(
                        "SELECT * FROM form_eye_mag_wearing
                          WHERE PID=? AND FORM_ID=? AND ENCOUNTER=?
                          ORDER BY RX_NUMBER",
                        [$pid, $priorWearVisit['FORM_ID'], $priorWearVisit['ENCOUNTER']]
                    );
                    while ($priorWear = QueryUtils::fetchArrayFromResultSet($priorWearResult)) {
                        $wearImports['prior'][] = $priorWear;
                    }
                }

                $dispensedResult = QueryUtils::sqlStatementThrowException(
                    "SELECT * FROM form_eye_mag_dispense WHERE pid=? ORDER BY date DESC, id DESC LIMIT 20",
                    [$pid]
                );
                while ($dispensedRx = QueryUtils::fetchArrayFromResultSet($dispensedResult)) {
                    $dispenseSource = strtoupper(trim(EyeFormData::text($dispensedRx['REFTYPE'] ?? '')));
                    $isContactLens = $dispenseSource === 'CTL'
                        || trim(EyeFormData::text($dispensedRx['ODBC'] ?? '') . EyeFormData::text($dispensedRx['OSBC'] ?? '')
                            . EyeFormData::text($dispensedRx['ODDIAM'] ?? '') . EyeFormData::text($dispensedRx['OSDIAM'] ?? '')) !== '';
                    if ($isContactLens) {
                        continue;
                    }
                    $hasSpectacleRx = trim(EyeFormData::text($dispensedRx['ODSPH'] ?? '') . EyeFormData::text($dispensedRx['ODCYL'] ?? '')
                        . EyeFormData::text($dispensedRx['ODAXIS'] ?? '') . EyeFormData::text($dispensedRx['OSSPH'] ?? '')
                        . EyeFormData::text($dispensedRx['OSCYL'] ?? '') . EyeFormData::text($dispensedRx['OSAXIS'] ?? '')
                        . EyeFormData::text($dispensedRx['ODADD2'] ?? '') . EyeFormData::text($dispensedRx['OSADD2'] ?? '')) !== '';
                    if ($hasSpectacleRx) {
                        $wearImports['lastRx'] = $dispensedRx;
                        break;
                    }
                }
                ?>
                <style>
                    .wear-panel-heading { height: 2.1rem; padding: 0 !important; position: relative; text-align: left !important; }
                    .wear-header-bar { align-items: center; display: flex; flex-wrap: nowrap; gap: .25rem; left: .65rem; min-width: 0; position: absolute; right: 10rem; top: .35rem; }
                    .wear-header-title { font-size: .85rem; font-weight: 700; margin-right: .2rem; white-space: nowrap; }
                    .wear-header-actions { display: inline-flex; flex-wrap: nowrap; gap: .25rem; }
                    .wear-header-actions .wear-action { border-radius: .3rem; cursor: pointer; font-size: .62rem; font-style: normal; font-weight: 600; line-height: 1.1; padding: .22rem .32rem; white-space: nowrap; }
                    .wear-source-label:empty { display: none; }
                    @media (max-width: 1050px) {
                        .wear-header-bar { right: 7rem; }
                    }
                </style>
                <script>
                    window.eyeMagWearImports = <?php echo json_encode(
                        $wearImports,
                        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                    ); ?>;
                    (function($) {
                        const wearFields = [
                            'ODSPH', 'ODCYL', 'ODAXIS', 'ODVA', 'ODMIDADD', 'ODADD', 'ODNEARVA',
                            'OSSPH', 'OSCYL', 'OSAXIS', 'OSVA', 'OSMIDADD', 'OSADD', 'OSNEARVA',
                            'ODPRISM', 'OSPRISM',
                            'ODHPD', 'ODHBASE', 'ODVPD', 'ODVBASE', 'ODSLABOFF', 'ODVERTEXDIST',
                            'OSHPD', 'OSHBASE', 'OSVPD', 'OSVBASE', 'OSSLABOFF', 'OSVERTEXDIST',
                            'ODMPDD', 'ODMPDN', 'OSMPDD', 'OSMPDN', 'BPDD', 'BPDN',
                            'LENS_MATERIAL', 'COMMENTS'
                        ];
                        const wearPdMismatchTitle = <?php echo json_encode(xl('This Wear PD differs from the synchronized Auto Refraction, Manifest Refraction, and Additional Data Points PD.')); ?>;

                        /** Normalize numeric pupillary distances and optional millimeter suffixes for comparison. */
                        function comparablePd(value) {
                            const cleaned = String(value || '').trim().replace(/\s*mm$/i, '');
                            if (/^[+]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(cleaned)) {
                                return String(Number(cleaned));
                            }
                            return cleaned.toLowerCase();
                        }

                        /** Mark Wear pupillary distances that differ from the synchronized clinical distance. */
                        function updateWearPdMismatches() {
                            const shared = String($('#BPDD').val() || $('.shared-clinical-pd').first().val() || '').trim();
                            $('.wear-pd-input').each(function() {
                                const wear = String(this.value || '').trim();
                                const mismatch = shared !== '' && wear !== '' && comparablePd(shared) !== comparablePd(wear);
                                $(this)
                                    .toggleClass('wear-pd-mismatch', mismatch)
                                    .attr('aria-invalid', mismatch ? 'true' : 'false');
                                if (mismatch) {
                                    this.title = wearPdMismatchTitle;
                                } else {
                                    this.removeAttribute('title');
                                }
                            });
                        }

                        /** Copy a clinical pupillary distance to the shared fields and refresh Wear mismatch markers. */
                        function syncClinicalPd(source) {
                            const value = source ? source.value : ($('#BPDD').val() || $('.shared-clinical-pd').first().val() || '');
                            $('.shared-clinical-pd').each(function() {
                                if (this !== source) {
                                    this.value = value;
                                }
                            });
                            updateWearPdMismatches();
                        }

                        $(document).on('input change', '.shared-clinical-pd', function() {
                            syncClinicalPd(this);
                        });
                        $(document).on('input change', '.wear-pd-input', updateWearPdMismatches);
                        /** Check whether a Wear slot has no prescription measurements or selected lens treatments. */
                        function slotIsBlank(slot) {
                            const hasValue = wearFields.some(function(field) {
                                return $.trim(String($('#' + field + '_' + slot).val() || '')) !== '';
                            });
                            const hasTreatment = $('#LayerVision_W_' + slot + ' input[name="LENS_TREATMENTS_' + slot + '[]"]:checked').length > 0;
                            return !hasValue && !hasTreatment;
                        }

                        /** Find the first unused or empty Wear panel, returning null when all five are occupied. */
                        function nextSlot() {
                            if (slotIsBlank(1)) {
                                return 1;
                            }
                            for (let slot = 2; slot <= 5; slot++) {
                                if ($('#W_' + slot).val() !== '1' || slotIsBlank(slot)) {
                                    return slot;
                                }
                            }
                            return null;
                        }

                        /** Read imported Wear values with combined-prism and legacy add-power fallbacks. */
                        function sourceValue(data, field) {
                            if (field === 'ODPRISM' || field === 'OSPRISM') {
                                const eye = field.substring(0, 2);
                                const single = String(data[field] || '').trim();
                                if (single) return single;
                                return [data[eye + 'HPD'], data[eye + 'HBASE'], data[eye + 'VPD'], data[eye + 'VBASE']]
                                    .filter(function(value) { return String(value || '').trim() !== ''; })
                                    .join(' ');
                            }
                            if (field === 'ODADD') {
                                return data.ODADD != null ? data.ODADD : (data.ODADD2 != null ? data.ODADD2 : '');
                            }
                            if (field === 'OSADD') {
                                return data.OSADD != null ? data.OSADD : (data.OSADD2 != null ? data.OSADD2 : '');
                            }
                            return data[field] != null ? data[field] : '';
                        }

                        /** Fill a Wear panel from an imported prescription, including lens type and treatments. */
                        function populateSlot(slot, data, designation) {
                            $('#W_' + slot).val('1');
                            $('#LayerVision_W_' + slot).removeClass('nodisplay');
                            wearFields.forEach(function(field) {
                                const $field = $('#' + field + '_' + slot);
                                if ($field.length) {
                                    $field.val(sourceValue(data, field));
                                }
                            });

                            let rxType = data.RX_TYPE != null ? data.RX_TYPE : (data.RXTYPE != null ? data.RXTYPE : '0');
                            const rxTypeMap = {Single: '0', Bifocal: '1', Trifocal: '2', Progressive: '3'};
                            rxType = rxTypeMap[rxType] != null ? rxTypeMap[rxType] : String(rxType);
                            $('input[name="RX_TYPE_' + slot + '"][value="' + rxType + '"]').prop('checked', true);

                            const treatments = String(data.LENS_TREATMENTS || '').split('|').filter(Boolean);
                            const $treatmentInputs = $('#LayerVision_W_' + slot + ' input[name="LENS_TREATMENTS_' + slot + '[]"]');
                            $treatmentInputs.prop('checked', false).each(function() {
                                this.checked = treatments.includes(String(this.value));
                            });
                            $('#W_source_label_' + slot).text(designation);
                            if (slot === 5) {
                                $('#Add_Glasses').addClass('nodisplay');
                            }
                            updateWearPdMismatches();
                        }

                        $(function() {
                            syncClinicalPd(document.getElementById('BPDD'));
                        });

                        $(document).on('click', '#Import_Prior_Wear', function() {
                            const priorWear = (window.eyeMagWearImports && window.eyeMagWearImports.prior) || [];
                            if (!priorWear.length) {
                                alert(<?php echo xlj('No prior Wear prescriptions were found.'); ?>);
                                return;
                            }
                            let imported = 0;
                            priorWear.forEach(function(wear) {
                                const slot = nextSlot();
                                if (slot !== null) {
                                    populateSlot(slot, wear, <?php echo xlj('Prior Wear'); ?>);
                                    imported++;
                                }
                            });
                            if (imported < priorWear.length) {
                                alert(<?php echo xlj('Some prior Wear prescriptions could not be added because all five Wear panels are in use.'); ?>);
                            }
                        });

                        $(document).on('click', '#Import_Last_Rx', function() {
                            const lastRx = (window.eyeMagWearImports && window.eyeMagWearImports.lastRx) || null;
                            if (!lastRx) {
                                alert(<?php echo xlj('No previously dispensed spectacle refraction was found.'); ?>);
                                return;
                            }
                            const slot = nextSlot();
                            if (slot === null) {
                                alert(<?php echo xlj('All five Wear panels are in use.'); ?>);
                                return;
                            }
                            populateSlot(slot, lastRx, <?php echo xlj('Last Refraction'); ?>);
                        });
                    })(jQuery);
                </script>
                <?php
                ?>
              <div class="loading" id="LayerTechnical_sections_loading" name="LayerTechnical_sections_loading"><i class="fa fa-spinner fa-spin"></i>
              </div>
              <div class="clear_both row" id="LayerTechnical_sections_1" name="LayerTechnical_sections" >
                <!-- start of the Mood BOX -->
                <div id="LayerMood" class="vitals">
                  <div id="Lyr2.9" class="top_left">
                    <th class="text_clinical" nowrap><b id="MS_tab"><?php echo xlt('Mental Status'); ?>:</b></th>
                  </div>
                  <br />
                  <input type="checkbox" name="alert" id="alert" <?php if ($alert) {
                        echo "checked='checked'";
                                                                 } ?> value="1">
                  <label for="alert" class="input-helper input-helper--checkbox"><?php echo xlt('Alert{{Mental Status}}'); ?></label><br />
                  <input type="checkbox" name="oriented" id="oriented" <?php if ($oriented) {
                        echo "checked='checked'";
                                                                       } ?> value="1">
                  <label for="oriented" class="input-helper input-helper--checkbox"><?php echo xlt('Oriented TPP{{oriented to person and place}}'); ?></label><br />
                  <input type="checkbox" name="confused" id="confused" <?php if ($confused) {
                        echo "checked='checked'";
                                                                       } ?> value="1">
                  <label for="confused" class="input-helper input-helper--checkbox"><?php echo xlt('Mood/Affect Nml{{Mood and affect normal}}'); ?></label><br />

                </div>
                <!-- end of the Mood BOX -->

                <!-- start of the VISION BOX -->
                <div id="LayerVision" class="vitals">
                  <button type="button" id="LayerVision_VAHx_lightswitch" name="LayerVision_VAHx_lightswitch"
                          class="closeButton vision-history-toggle" title="<?php echo xla('Display the Visual Acuity History'); ?>"
                          aria-label="<?php echo xla('Display the Visual Acuity History'); ?>"
                          aria-controls="LayerVision_VAHx" aria-expanded="false">
                      <i class="fa fa-chart-line" aria-hidden="true"></i>
                  </button>
                  <div id="Lyr30" class="top_left">
                    <th class="text_clinical"><b id="vision_tab" title="Show/hide the refraction panels"><?php echo xlt('Vision'); ?>:</b></th>
                  </div>
                        <?php
                                              //if the prefs show a field, ie visible, the highlight the zone.
                        if (($W ?? null) == '1') {
                            $button_W = "buttonRefraction_selected";
                        }

                        if (($MR ?? null) == '1') {
                            $button_MR = "buttonRefraction_selected";
                        }

                        if (($CR ?? null) == '1') {
                            $button_AR = "buttonRefraction_selected";
                        }

                        if (($CTL ?? null) == '1') {
                            $button_CTL = "buttonRefraction_selected";
                        }

                        if (($ADDITIONAL ?? null) == '1') {
                            $button_ADDITIONAL = "buttonRefraction_selected";
                        }

                        if (($VAX ?? null) == '1') {
                            $button_VAX = "buttonRefraction_selected";
                        }
                        if (($RXHX ?? null) == '1') {
                            $button_RXHX = "buttonRefraction_selected";
                        }
                        ?>
                  <div class="top_right">
                          <span >
                              <ul id="tabs_vision">
                                  <li id="LayerVision_RXHX_lightswitch" class="<?php echo attr($button_RXHX ?? ''); ?>" value="Prior Refractions" title="<?php echo xla("Show the last three Refractions"); ?>"><?php echo xlt('R{{History of Refraction}}'); ?></li> |
                                  <li id="LayerVision_W_lightswitch" class="<?php echo attr($button_W ?? ''); ?>" value="Current" title="<?php echo xla("Display the patient's current glasses"); ?>"><?php echo xlt('W{{Current Rx - wearing}}'); ?></li> |
                                  <li id="LayerVision_MR_lightswitch" class="<?php echo attr($button_MR ?? ''); ?>" value="Auto" title="<?php echo xla("Display the Manifest Refraction panel"); ?>"><?php echo xlt('MR{{Manifest Refraction}}'); ?></li> |
                                  <li id="LayerVision_CR_lightswitch" class="<?php echo attr($button_AR ?? ''); ?>" value="Cyclo" title="<?php echo xla("Display the Autorefraction Panel"); ?>"><?php echo xlt('AR{{autorefraction}}'); ?></li> |
                                  <li id="LayerVision_CTL_lightswitch" class="<?php echo attr($button_CTL ?? ''); ?>" value="Contact Lens" title="<?php echo xla("Display the Contact Lens Panel"); ?>"><?php echo xlt('CTL{{Contact Lens}}'); ?></li> |
                                  <li id="LayerVision_ADDITIONAL_lightswitch" class="<?php echo attr($button_ADDITIONAL ?? ''); ?>" value="Additional" title="<?php echo xla("Display Additional measurements (Ks, IOL cals, etc)"); ?>"><?php echo xlt('Add.{{Additional Measurements}}'); ?></li> |
                                  <li id="LayerVision_VAX_lightswitch" class="<?php echo attr($button_VAX ?? ''); ?>" value="Visual Acuities" title="<?php echo xla("Summary of Acuities for this patient"); ?>"><?php echo xlt('Va{{Visual Acuities}}'); ?></li>
                             </ul>
                          </span>
                  </div>

                  <div id="Lyr31">
                      <?php echo xlt('V{{One letter abbreviation for Vision}}'); ?>
                  </div>
                  <div id="Visions_A" name="Visions_A">
                      <b>OD</b>
                      <input type="TEXT" tabindex="40" id="SCODVA" name="SCODVA" value="<?php echo attr($SCODVA); ?>">
                      <input type="TEXT" tabindex="42" id="ODVA_1_copy" name="ODVA_1_copy" value="<?php echo attr($wearValues[1]["ODVA"] ?? ''); ?>">
                      <input type="TEXT" tabindex="44" id="PHODVA_copy" name="PHODVA_copy" value="<?php echo attr($PHODVA ?? ''); ?>">
                      <br />
                      <b>OS</b>
                      <input type="TEXT" tabindex="41" id="SCOSVA" name="SCOSVA" value="<?php echo attr($SCOSVA ?? ''); ?>">
                      <input type="TEXT" tabindex="43" id="OSVA_1_copy" name="OSVA_1_copy" value="<?php echo attr($wearValues[1]["OSVA"] ?? ''); ?>">
                      <input type="TEXT" tabindex="45" id="PHOSVA_copy" name="PHOSVA_copy" value="<?php echo attr($PHOSVA ?? ''); ?>">
                      <br />
                      <span id="more_visions_1" name="more_visions_1"><b><?php echo xlt('Acuity'); ?></b> </span>
                      <span><b><?php echo xlt('SC{{without correction}}'); ?></b></span>
                      <span><b><?php echo xlt('CC{{with correction}}'); ?></b></span>
                      <span><b><?php echo xlt('PH{{pinhole acuity}}'); ?></b></span>
                  </div>
                  <div id="Visions_B" name="Visions_B" class="nodisplay">
                      <b><?php echo xlt('OD'); ?> </b>
                      <input type="TEXT" tabindex="46" id="ARODVA_copy" name="ARODVA_copy" value="<?php echo attr($ARODVA); ?>">
                      <input type="TEXT" tabindex="48" id="MRODVA_copy" name="MRODVA_copy" value="<?php echo attr($MRODVA); ?>">
                      <input type="TEXT" tabindex="50" id="CRODVA_copy" name="CRODVA_copy" value="<?php echo attr($CRODVA); ?>">
                      <br />
                      <b><?php echo xlt('OS'); ?> </b>
                      <input type="TEXT" tabindex="47" id="AROSVA_copy" name="AROSVA_copy" value="<?php echo attr($AROSVA); ?>">
                      <input type="TEXT" tabindex="49" id="MROSVA_copy" name="MROSVA_copy" value="<?php echo attr($MROSVA); ?>">
                      <input type="TEXT" tabindex="51" id="CROSVA_copy" name="CROSVA_copy" value="<?php echo attr($CROSVA); ?>">
                      <br />
                      <span id="more_visions_2" name="more_visions_2"><b><?php echo xlt('Acuity'); ?></b> </span>
                      <span><b><?php echo xlt('AR{{Autorefraction Acuity}}'); ?></b></span>
                      <span><b><?php echo xlt('MR{{Manifest Refraction}}'); ?></b></span>
                      <span><b><?php echo xlt('CR{{Cycloplegic Refraction}}'); ?></b></span>
                  </div>
                </div>
                <!-- end of the VISION BOX -->

                <!-- START OF THE PRESSURE BOX -->
                <?php
                $iopFields = [
                    'AP' => ['od' => 'ODIOPAP', 'os' => 'OSIOPAP', 'od_value' => $ODIOPAP, 'os_value' => $OSIOPAP, 'od_tab' => 52, 'os_tab' => 53],
                    'TPN' => ['od' => 'ODIOPTPN', 'os' => 'OSIOPTPN', 'od_value' => $ODIOPTPN, 'os_value' => $OSIOPTPN, 'od_tab' => 54, 'os_tab' => 55],
                    'FT' => ['od' => 'ODIOPFTN', 'os' => 'OSIOPFTN', 'od_value' => $ODIOPFTN, 'os_value' => $OSIOPFTN],
                    'POST' => ['od' => 'ODIOPPOST', 'os' => 'OSIOPPOST', 'od_value' => $ODIOPPOST, 'os_value' => $OSIOPPOST],
                ];
                /** Include only practice-enabled IOP methods when sizing and rendering the tension panel. */
                $activeIopMethods = array_filter($iopMethodOptions, static fn(array $option): bool => $option['active']);
                $iopMethodCount = max(1, count($activeIopMethods));
                $iopPanelWidth = max(1.65, 0.88 + ($iopMethodCount * 0.48));
                ?>
                <div id="LayerTension" class="vitals" style="width: <?php echo attr(number_format($iopPanelWidth, 2, '.', '')); ?>in;">

                      <span title="Display the Glaucoma Flow Sheet" id="LayerVision_IOP_lightswitch" name="LayerVision_IOP_lightswitch" class="closeButton fa fa-chart-line"></span>
                      <!-- -->
                      <div id="Lyr40">
                          <span class="top_left">
                              <b id="tension_tab"><?php echo xlt('Tension'); ?>:</b>
                              <a href="JavaScript:void(0);" class="iop-method-editor"
                                 title="<?php echo xla('Edit the practice IOP measurement types'); ?>"
                                 onclick="openNewForm('<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/eye_mag/iop_methods.php', '<?php echo xla('IOP Measurement Types'); ?>'); return false;">
                                  <i class="fa fa-pencil-alt fa-fw"></i>
                              </a>
                              <div>
                                    <?php
                                    if (($IOPTIME == '00:00:00') || (!$IOPTIME)) {
                                        $IOPTIME =  date('H:i:s');
                                    }

                                    $show_IOPTIME = date('g:i A', strtotime((string) $IOPTIME));
                                    ?>
                                  <input type="text" name="IOPTIME" id="IOPTIME" tabindex="-1" value="<?php echo attr($show_IOPTIME); ?>">

                              </div>
                          </span>
                      </div>
                      <div id="Lyr41">
                            <?php echo xlt('T{{one letter abbreviation for Tension/Pressure}}'); ?>
                      </div>
                      <div id="Lyr42"
                           data-method-ap-label="<?php echo attr($iopMethodOptions['AP']['title']); ?>"
                           data-method-tpn-label="<?php echo attr($iopMethodOptions['TPN']['title']); ?>">
                          <div class="iop-method-grid" style="--iop-method-count: <?php echo attr(EyeFormData::text($iopMethodCount)); ?>;">
                              <b><?php echo xlt('OD{{right eye}}'); ?></b>
                              <?php foreach ($activeIopMethods as $method => $option) {
                                    $field = $iopFields[$method]; ?>
                                  <input type="text"<?php echo isset($field['od_tab']) ? ' tabindex="' . attr(EyeFormData::text($field['od_tab'])) . '"' : ''; ?>
                                         name="<?php echo attr($field['od']); ?>" id="<?php echo attr($field['od']); ?>"
                                         value="<?php echo attr($field['od_value']); ?>"
                                         title="<?php echo attr($option['description'] . ', right eye'); ?>">
                              <?php } ?>
                              <b><?php echo xlt('OS{{left eye}}'); ?></b>
                              <?php foreach ($activeIopMethods as $method => $option) {
                                    $field = $iopFields[$method]; ?>
                                  <input type="text"<?php echo isset($field['os_tab']) ? ' tabindex="' . attr(EyeFormData::text($field['os_tab'])) . '"' : ''; ?>
                                         name="<?php echo attr($field['os']); ?>" id="<?php echo attr($field['os']); ?>"
                                         value="<?php echo attr($field['os_value']); ?>"
                                         title="<?php echo attr($option['description'] . ', left eye'); ?>">
                              <?php } ?>
                              <span aria-hidden="true"></span>
                              <?php foreach ($activeIopMethods as $method => $option) { ?>
                                  <span class="iop-method-label" title="<?php echo attr($option['description']); ?>"><b><?php echo text($option['title']); ?></b></span>
                              <?php } ?>
                          </div>
                          <?php foreach ($iopMethodOptions as $method => $option) {
                                if ($option['active']) {
                                    continue;
                                }
                                $field = $iopFields[$method]; ?>
                              <input type="hidden" name="<?php echo attr($field['od']); ?>" id="<?php echo attr($field['od']); ?>" value="<?php echo attr($field['od_value']); ?>">
                              <input type="hidden" name="<?php echo attr($field['os']); ?>" id="<?php echo attr($field['os']); ?>" value="<?php echo attr($field['os_value']); ?>">
                          <?php } ?>
                          <input type="hidden" name="IOPPOSTTIME" id="IOPPOSTTIME" value="">
                      </div>
                </div>
                <!-- END OF THE PRESSURE BOX -->

                <!-- start of the Amsler box -->
                <div id="LayerAmsler" class="vitals">
                    <div id="Lyr50">
                        <span class="top_left">
                            <b><?php echo xlt('Amsler'); ?>:</b>
                        </span>
                    </div>
                    <?php
                    if (!$AMSLEROD) {
                        $AMSLEROD = "0";
                    }

                    if (!$AMSLEROS) {
                        $AMSLEROS = "0";
                    }

                    $checked = $AMSLEROD || $AMSLEROS ? 'value="0"' : 'value="1" checked';

                    ?>
                    <input type="hidden" id="AMSLEROD" name="AMSLEROD" value='<?php echo attr($AMSLEROD); ?>'>
                    <input type="hidden" id="AMSLEROS" name="AMSLEROS" value='<?php echo attr($AMSLEROS); ?>'>

                    <div id="Lyr501">
                        <label for="Amsler-Normal" class="input-helper input-helper--checkbox"><?php echo xlt('Normal'); ?></label>
                        <input id="Amsler-Normal" type="checkbox" <?php echo attr($checked); ?> tabindex="56">
                    </div>
                    <div id="Lyr51">
                        <table cellpadding=0 cellspacing=0>
                            <tr>
                                <td colspan=3 class="center"><b><?php echo xlt('OD{{right eye}}'); ?></b>
                                </td>
                                <td></td>
                                <td colspan=3 class="center"><b><?php echo xlt('OS{{left eye}}'); ?></b>
                                </td>
                            </tr>

                            <tr>
                                <td colspan=3>
                                    <img src="../../forms/<?php echo $form_folder; ?>/images/Amsler_<?php echo attr($AMSLEROD); ?>.jpg" id="AmslerOD" /></td>
                                <td></td>
                                <td colspan=3>
                                    <img src="../../forms/<?php echo $form_folder; ?>/images/Amsler_<?php echo attr($AMSLEROS); ?>.jpg" id="AmslerOS" />
                                </td>
                            </tr>
                            <tr>
                                <td colspan=3 class="center">
                                    <div class="AmslerValue">
                                        <span id="AmslerODvalue"><?php echo text($AMSLEROD); ?></span>/5
                                    </div>
                                </td>
                                <td></td>
                                <td colspan=3 style="text-align:center;">
                                    <div class="AmslerValue">
                                        <span id="AmslerOSvalue"><?php echo text($AMSLEROS); ?></span>/5
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
                <!-- end of the Amsler box -->

                <!-- start of the Fields box -->
                <div id="LayerFields" class="vitals">
                    <div>
                        <span class="top_left"><b id="fields"><?php echo xlt('Fields{{visual fields}}'); ?>:</b></span>
                    </div>
                        <?php
                            // if the VF zone is checked, display it
                            // if ODVF1 = 1 (true boolean) the value="0" checked="true"
                            $bad = 0;
                        for ($z = 1; $z < 5; $z++) {
                            $ODzone = "ODVF" . $z;
                            if (${$ODzone} == '1') {
                                $ODVF[$z] = 'checked value=1';
                                $bad++;
                            } else {
                                $ODVF[$z] = 'value=0';
                            }

                            $OSzone = "OSVF" . $z;
                            if (${$OSzone} == "1") {
                                $OSVF[$z] = 'checked value=1';
                                $bad++;
                            } else {
                                $OSVF[$z] = 'value=0';
                            }
                        }

                        if (!$bad && EyeFormData::integer($VF_UNABLE) !== 1) {
                            $VFFTCF = "checked";
                        }
                        ?>
                    <div id="Lyr60">
                                <label for="VF_UNABLE" class="input-helper input-helper--checkbox" title="<?php echo xla('Unable to perform'); ?>"><?php echo xlt('UTP'); ?></label>
                                <input id="VF_UNABLE" name="VF_UNABLE" type="checkbox" value="1" title="<?php echo xla('Unable to perform'); ?>" <?php echo EyeFormData::integer($VF_UNABLE) === 1 ? 'checked' : ''; ?>>
                                <label for="FieldsNormal" class="input-helper input-helper--checkbox" title="<?php echo xla('Full to count fingers'); ?>"><?php echo xlt('Full'); ?></label>
                                <input id="FieldsNormal" type="checkbox" value="1" <?php echo attr($VFFTCF ?? ''); ?>>
                    </div>
                    <div id="Lyr511">
                        <table cellpadding="1" cellspacing="1">
                            <tr>
                                <td class="center" colspan="2"><b><?php echo xlt('OD{{right eye}}'); ?></b><br /></td>
                                <td>&nbsp;&nbsp;&nbsp;&nbsp;</td>
                                <td class="center" colspan="2"><b><?php echo xlt('OS{{left eye}}'); ?></b></td>
                            </tr>
                            <tr>
                                <td class="VF_1">
                                    <input name="ODVF1" id="ODVF1" type="checkbox" <?php echo attr($ODVF['1'])?> class="hidden">
                                    <label for="ODVF1" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                                <td class="VF_2">
                                    <input name="ODVF2" id="ODVF2" type="checkbox" <?php echo attr($ODVF['2'])?> class="hidden">
                                    <label for="ODVF2" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                                <td></td>
                                <td class="VF_1">
                                    <input name="OSVF1" id="OSVF1" type="checkbox" <?php echo attr($OSVF['1']); ?> class="hidden" >
                                    <label for="OSVF1" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                                <td class="VF_2">
                                    <input name="OSVF2" id="OSVF2" type="checkbox" <?php echo attr($OSVF['2']); ?> class="hidden">
                                    <label for="OSVF2" class="input-helper input-helper--checkbox boxed"> </label>
                                </td>
                            </tr>
                            <tr>
                                <td class="VF_3">
                                    <input name="ODVF3" id="ODVF3" type="checkbox"  class="hidden" <?php echo attr($ODVF['3']); ?>>
                                    <label for="ODVF3" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                                <td class="VF_4">
                                    <input  name="ODVF4" id="ODVF4" type="checkbox"  class="hidden" <?php echo attr($ODVF['4']); ?>>
                                    <label for="ODVF4" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                                <td></td>
                                <td class="VF_3">
                                    <input name="OSVF3" id="OSVF3" type="checkbox"  class="hidden" <?php echo attr($OSVF['3']); ?>>
                                    <label for="OSVF3" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                                <td class="VF_4">
                                    <input name="OSVF4" id="OSVF4" type="checkbox"  class="hidden" <?php echo attr($OSVF['4']); ?>>
                                    <label for="OSVF4" class="input-helper input-helper--checkbox boxed"></label>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
                <!-- end of the Fields box -->

                <!-- start of the Pupils box -->
                <div id="LayerPupils" class="vitals">
                  <span class="top_left"><b id="pupils"><?php echo xlt('Pupils'); ?>:</b> </span>
                  <div id="Lyr701">
                              <label for="PUPIL_NORMAL" class="input-helper input-helper--checkbox"><?php echo xlt('Normal'); ?></label>
                              <input id="PUPIL_NORMAL" name="PUPIL_NORMAL" type="checkbox"  <?php if ($PUPIL_NORMAL == '1') {
                                    echo 'checked="checked" value="1"';
                                                                                            } ?>>
                  </div>
                  <div id="Lyr70">
                    <table>
                      <tr>
                          <th> &nbsp;
                          </th>
                          <th><?php echo xlt('size'); ?> (<?php echo xlt('mm{{millimeters}}'); ?>)
                          </th>
                          <th><?php echo xlt('react{{reactivity}}'); ?>
                          </th>
                          <th><?php echo xlt('APD{{afferent pupillary defect}}'); ?>
                          </th>
                      </tr>
                      <tr>
                          <td><b><?php echo xlt('OD{{right eye}}'); ?></b>
                          </td>
                          <td class="pupil_1">
                              <input type="text" id="ODPUPILSIZE1" name="ODPUPILSIZE1" value="<?php echo attr($ODPUPILSIZE1); ?>">
                              <font>&#8594;</font>
                              <input type="text" id="ODPUPILSIZE2" size="1" name="ODPUPILSIZE2" value="<?php echo attr($ODPUPILSIZE2); ?>">
                          </td>
                          <td class="pupil_2">
                              <input type="text" class="pupil_input_2" name='ODPUPILREACTIVITY' id='ODPUPILREACTIVITY' value='<?php echo attr($ODPUPILREACTIVITY); ?>'>
                          </td>
                          <td class="pupil_3">
                              <input type="text" class="pupil_input_2" name="ODAPD" id='ODAPD' value='<?php echo attr($ODAPD); ?>'>
                          </td>
                      </tr>
                      <tr>
                          <td><b><?php echo xlt('OS{{left eye}}'); ?></b>
                          </td>
                          <td class="pupil_4">
                              <input type="text" size="1" name="OSPUPILSIZE1" id="OSPUPILSIZE1" class="pupil_input" value="<?php echo attr($OSPUPILSIZE1); ?>">
                              <font>&#8594;</font>
                              <input type="text" size="1" name="OSPUPILSIZE2" id="OSPUPILSIZE2" class="pupil_input" value="<?php echo attr($OSPUPILSIZE2); ?>">
                          </td>
                          <td class="pupil_5">
                              <input type="text" class="pupil_input_2" name='OSPUPILREACTIVITY' id='OSPUPILREACTIVITY' value="<?php echo attr($OSPUPILREACTIVITY); ?>">
                          </td>
                          <td class="pupil_6">
                              <input type="text" class="pupil_input_2" name="OSAPD" id="OSAPD" value='<?php echo attr($OSAPD); ?>'>
                          </td>
                      </tr>
                    </table>
                  </div>
                </div>
                <!-- end of the Pupils box -->

                <br />

                <!-- start of slide down pupils_panel -->
                <?php (($DIMODPUPILSIZE ?? '') != '') ? ($display_dim_pupils_panel = "display") : ($display_dim_pupils_panel = "nodisplay"); ?>
                <div id="dim_pupils_panel" name="dim_pupils_panel" class="vitals <?php echo attr($display_dim_pupils_panel); ?>">
                  <span class="top_left"><b id="pupils_DIM"><?php echo xlt('Pupils') ?>: <?php echo xlt('Dim'); ?></b> </span>
                  <div id="Lyr71">
                    <table>
                      <tr>
                          <th></th>
                          <th><?php echo xlt('size'); ?> (<?php echo xlt('mm{{millimeters}}'); ?>)</th>
                      </tr>
                      <tr>
                          <td><b><?php echo xlt('OD{{right eye}}'); ?></b>
                          </td>
                          <td claa="border-bottom">
                              <input type="text" id ="DIMODPUPILSIZE1" name="DIMODPUPILSIZE1" value='<?php echo attr($DIMODPUPILSIZE1); ?>'>
                              <font>&#8594;</font>
                              <input type="text" id ="DIMODPUPILSIZE2"name="DIMODPUPILSIZE2" value='<?php echo attr($DIMODPUPILSIZE2); ?>'>
                          </td>
                      </tr>
                      <tr>
                          <td ><b><?php echo xlt('OS{{left eye}}'); ?></b>
                          </td>
                          <td class="border-top">
                              <input type="text" name="DIMOSPUPILSIZE1" id="DIMOSPUPILSIZE1" value="<?php echo attr($DIMOSPUPILSIZE1); ?>">
                              <font>&#8594;</font>
                              <input type="text" name="DIMOSPUPILSIZE2" id="DIMOSPUPILSIZE2" value="<?php echo attr($DIMOSPUPILSIZE2); ?>">
                          </td>
                      </tr>
                    </table>
                  </div>
                  <div class="pupil_dim_comments">
                      <b><?php echo xlt('Comments'); ?>:</b><br />
                      <textarea id="PUPIL_COMMENTS" name="PUPIL_COMMENTS"><?php echo text($PUPIL_COMMENTS); ?></textarea>
                  </div>
                </div>
                <!-- end of slide down pupils_panel -->
              </div>
              <!-- end of the CLINICAL BOX -->

                <!-- start Visual Acuity chart section -->
                <div id="LayerVision_VAHx" class="borderShadow nodisplay">
                    <?php echo display_VisualAcuitiesModern($pid, is_array($priors) ? array_map(EyeFormData::row(...), $priors) : [], EyeFormData::text($dated)); ?>
                </div>
                <!-- end Visual Acuity chart section -->

                <!-- start IOP chart section -->
                <?php (($IOP ?? null) == 1) ? ($display_IOP = "") : ($display_IOP = "nodisplay"); ?>
                <div id="LayerVision_IOP" class="borderShadow <?php echo $display_IOP; ?>">
                    <?php echo display_GlaucomaFlowSheet($pid, 'byday', $dated); ?>
                </div>
                <!-- end IOP chart section -->

                <!-- start of the refraction box -->
              <span class="anchor" id="REFRACTION_anchor"></span>
              <div class="loading" id="EXAM_sections_loading" name="REFRACTION_sections_loading"><i class="fa fa-spinner fa-spin"></i></div>
              <div id="REFRACTION_sections" name="REFRACTION_sections" class="row nodisplay clear_both">
                <div id="LayerVision2">
                    <?php (($RXHX ?? null) == 1) ? ($display_Add = "") : ($display_Add = "nodisplay"); ?>
                    <div id="LayerVision_RXHX" class="refraction borderShadow old_refractions ui-draggable ui-draggable-handle <?php echo $display_Add; ?>">
                        <span title="<?php echo attr('Close this panel and make this a Preference to stay closed'); ?>" class="closeButton fa  fa-times" id="Close_RXHX" name="Close_RXHX"></span>
                        <table class="GFS_table">
                            <tr>
                                <th class="text-center"><?php echo xlt('Prior Refractions'); ?></th>
                            </tr>
                        </table>


                        <div id="PRIORS_REFRACTIONS_left_text" name="PRIORS_REFRACTIONS_left_text">
                            <?php
                                $result = eye_mag_prior_refractions($pid, $id, 3);
                            foreach ($result as $visit) {
                                echo display_PRIOR_section('REFRACTIONS', $visit['id'], $visit['id'], $pid);
                            }
                                //display_PRIOR_section('REFRACTIONS', $id, $id, $pid, '1');
                            ?>
                        </div>

                    </div>
                    <?php
                    (($W ?? null) == 1) ? ($display_W = "") : ($display_W = "nodisplay");
                    (($W_width ?? null) == '1') ? ($display_W_width = "refraction_wide") : ($display_W_width = "");
                    ?>
                  <div id="LayerVision_W" class="<?php echo $display_W; ?> ">
                    <input type="hidden" id="W_1" name="W_1" value="1">
                    <div id="LayerVision_W_1" name="currentRX" class="refraction current_W borderShadow <?php echo $display_W_width; ?>">
                      <i class="closeButton fa fa-times" id="Close_W_1" name="Close_W_1"
                        title="<?php echo xla('Close All Current Rx Panels and make this a Preference to stay closed'); ?>"></i>
                      <i class="closeButton_2 fas fa-arrows-alt-h" id="W_width_display_1" name="W_width_display"
                        title="<?php echo xla("Rx Details"); ?>" ></i>
                      <i onclick="top.restoreSession();  doscript('W','<?php echo attr($pid); ?>','<?php echo attr($encounter); ?>','1'); return false;"
                        title="<?php echo xla("Dispense this Rx"); ?>" class="closeButton_3 fa fa-print"></i>
                      <i onclick="top.restoreSession();  dispensed('<?php echo attr($pid); ?>');return false;"
                         title="<?php echo xla("List of previously dispensed Spectacle and Contact Lens Rxs"); ?>" class="closeButton_4 fa fa-list-ul"></i>
                      <?php $wearDetails1 = [
                          'ODPRISM' => $wearValues[1]["ODPRISM"] ?? '', 'OSPRISM' => $wearValues[1]["OSPRISM"] ?? '',
                          'ODHPD' => $wearValues[1]["ODHPD"] ?? '', 'ODHBASE' => $wearValues[1]["ODHBASE"] ?? '', 'ODVPD' => $wearValues[1]["ODVPD"] ?? '', 'ODVBASE' => $wearValues[1]["ODVBASE"] ?? '',
                          'OSHPD' => $wearValues[1]["OSHPD"] ?? '', 'OSHBASE' => $wearValues[1]["OSHBASE"] ?? '', 'OSVPD' => $wearValues[1]["OSVPD"] ?? '', 'OSVBASE' => $wearValues[1]["OSVBASE"] ?? '',
                          'ODMPDD' => $wearValues[1]["ODMPDD"] ?? '', 'ODMPDN' => $wearValues[1]["ODMPDN"] ?? '', 'OSMPDD' => $wearValues[1]["OSMPDD"] ?? '', 'OSMPDN' => $wearValues[1]["OSMPDN"] ?? '',
                          'BPDD' => $wearValues[1]["BPDD"] ?? '', 'BPDN' => $wearValues[1]["BPDN"] ?? '',
                          'ODVERTEXDIST' => $wearValues[1]["ODVERTEXDIST"] ?? '', 'OSVERTEXDIST' => $wearValues[1]["OSVERTEXDIST"] ?? '',
                          'ODSLABOFF' => $wearValues[1]["ODSLABOFF"] ?? '', 'OSSLABOFF' => $wearValues[1]["OSSLABOFF"] ?? '',
                          'RX_TYPE' => $wearValues[1]["RX_TYPE"] ?? '', 'LENS_MATERIAL' => $wearValues[1]["LENS_MATERIAL"] ?? '', 'LENS_TREATMENTS' => $wearValues[1]["LENS_TREATMENTS"] ?? '',
                      ]; ?>
                      <table id="wearing_1" class="wear-rx-table">
                        <?php display_wear_colgroup(); ?>
                        <tr>
                          <th colspan="10" class="refraction-panel-title wear-panel-heading">
                            <div class="wear-header-bar">
                              <span class="wear-header-title"><?php echo xlt('Current Glasses'); ?>: #1</span>
                              <span id="W_source_label_1" class="wear-source-label badge badge-info"></span>
                              <span class="wear-header-actions">
                                <button type="button" id="Add_Glasses" name="Add_Glasses" class="btn btn-primary btn-sm wear-action" title="<?php echo xla('Open another blank Wear prescription'); ?>"><?php echo xlt('Add Rx'); ?></button>
                                <button type="button" class="btn btn-secondary btn-sm wear-action or-toggle" data-rx="1" title="<?php echo xla('Over-refraction for this Wear Rx'); ?>"><?php echo xlt('Over Refraction'); ?></button>
                                <?php if (!empty($wearImports['prior'])) { ?>
                                  <button type="button" id="Import_Prior_Wear" class="btn btn-secondary btn-sm wear-action" title="<?php echo xla('Bring forward Wear prescriptions from the last Eye Form encounter'); ?>"><?php echo xlt('Prior W'); ?></button>
                                <?php } ?>
                                <?php if (!empty($wearImports['lastRx'])) { ?>
                                  <button type="button" id="Import_Last_Rx" class="btn btn-secondary btn-sm wear-action" title="<?php echo xla('Bring forward the last dispensed spectacle refraction'); ?>"><?php echo xlt('Last Rx'); ?></button>
                                <?php } ?>
                              </span>
                            </div>
                          </th>
                        </tr>
                        <tr>
                          <td><i class="fa fa-gamepad" name="reverseme" title="<?php echo xla('Convert between plus and minus cylinder'); ?>" aria-hidden="true" id="revW1" ></i></td>
                          <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                          <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                          <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                          <td><?php echo xlt('Acuity'); ?></td>
                          <?php display_wear_header_cells(1, $wearDetails1); ?>
                        </tr>
                        <tr>
                          <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                          <td><input type="text" class="sphere" id="ODSPH_1" name="ODSPH_1"  value="<?php echo attr($wearValues[1]["ODSPH"] ?? ''); ?>" tabindex="100"></td>
                          <td><input type="text" class="cylinder" id="ODCYL_1" name="ODCYL_1"  value="<?php echo attr($wearValues[1]["ODCYL"] ?? ''); ?>" tabindex="101"></td>
                          <td><input type="text" class="axis" id="ODAXIS_1" name="ODAXIS_1" value="<?php echo attr($wearValues[1]["ODAXIS"] ?? ''); ?>" tabindex="102"></td>
                          <td><input type="text" class="acuity" id="ODVA_1" name="ODVA_1" value="<?php echo attr($wearValues[1]["ODVA"] ?? ''); ?>" tabindex="108"></td>
                          <?php display_wear_distance_cells(1, 'OD', $wearDetails1); ?>
                        </tr>
                        <tr>
                          <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                          <td><input type="text" class="sphere" id="OSSPH_1" name="OSSPH_1" value="<?php echo attr($wearValues[1]["OSSPH"] ?? ''); ?>" tabindex="103"></td>
                          <td><input type="text" class="cylinder" id="OSCYL_1" name="OSCYL_1" value="<?php echo attr($wearValues[1]["OSCYL"] ?? ''); ?>" tabindex="104"></td>
                          <td><input type="text" class="axis" id="OSAXIS_1" name="OSAXIS_1" value="<?php echo attr($wearValues[1]["OSAXIS"] ?? ''); ?>" tabindex="105"></td>
                          <td><input type="text" class="acuity" id="OSVA_1" name="OSVA_1" value="<?php echo attr($wearValues[1]["OSVA"] ?? ''); ?>" tabindex="109"></td>
                          <?php display_wear_distance_cells(1, 'OS', $wearDetails1); ?>
                        </tr>
                        <tr class="WNEAR">
                          <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                            <?php echo '<input type="hidden" name="RXStart_1" id="RXStart_1" value="' . ($wearValues[1]["RX_TYPE"] ?? '') . '">'; ?>
                          <td class="WMid"><input type="text" class="presbyopia" id="ODMIDADD_1" name="ODMIDADD_1" value="<?php echo attr($wearValues[1]["ODMIDADD"] ?? ''); ?>"></td>
                          <td class="WAdd2"><input type="text" class="presbyopia" id="ODADD_1" name="ODADD_1" value="<?php echo attr($wearValues[1]["ODADD"] ?? ''); ?>" tabindex="106"></td>
                          <td></td>
                          <td><input class="jaeger" type="text" id="ODNEARVA_1" name="ODNEARVA_1" value="<?php echo attr($wearValues[1]["ODNEARVA"] ?? ''); ?>" tabindex="110"></td>
                          <?php display_wear_lower_cells(1, 'OD', $wearDetails1); ?>
                        </tr>
                        <tr class="WNEAR">
                          <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                          <td class="WMid"><input type="text" class="presbyopia" id="OSMIDADD_1" name="OSMIDADD_1" value="<?php echo attr($wearValues[1]["OSMIDADD"] ?? ''); ?>"></td>
                          <td class="WAdd2"><input type="text" class="presbyopia" id="OSADD_1" name="OSADD_1" value="<?php echo attr($wearValues[1]["OSADD"] ?? ''); ?>" tabindex="107"></td>
                          <td></td>
                          <td><input class="jaeger" type="text" id="OSNEARVA_1" name="OSNEARVA_1" value="<?php echo attr($wearValues[1]["OSNEARVA"] ?? ''); ?>" tabindex="110"></td>
                          <?php display_wear_lower_cells(1, 'OS', $wearDetails1); ?>
                        </tr>
                        <tr>
                          <td class="right bold current-glasses-comments-label"><?php echo xlt('Comments'); ?>:</td>
                          <td colspan="4" class="current-glasses-comments-cell">
                            <textarea id="COMMENTS_1" name="COMMENTS_1" class="current-glasses-comments" tabindex="111"><?php echo text($wearValues[1]["COMMENTS"] ?? ''); ?></textarea>
                          </td>
                          <?php display_wear_comment_tail_cells(); ?>
                        </tr>
                      </table>
                    </div>
                    <div id="LayerVision_OR_1" class="refraction current_W borderShadow nodisplay">
                      <i class="closeButton fa fa-times or-toggle" data-rx="1" title="<?php echo xla('Close Over Refraction panel'); ?>"></i>
                      <i onclick="top.restoreSession(); doscript('OR','<?php echo attr($pid); ?>','<?php echo attr($encounter); ?>','1'); return false;" title="<?php echo xla('Dispense Over Refraction'); ?>" class="closeButton_3 fa fa-print"></i>
                      <table style="width:100%;border-collapse:collapse;">
                        <tr><th colspan="6" class="right" style="text-align:left;"><?php echo xlt('Over Refraction'); ?> — <?php echo xlt('Current Glasses'); ?> #1</th></tr>
                        <tr><td></td><td><?php echo xlt('Sph'); ?></td><td><?php echo xlt('Cyl'); ?></td><td><?php echo xlt('Axis'); ?></td><td><?php echo xlt('Add'); ?></td><td><?php echo xlt('Prism'); ?></td></tr>
                        <tr style="background:#f7f7f7;color:#555;"><td><b><?php echo xlt('Wearing OD'); ?></b></td><td><?php echo text($wearValues[1]['ODSPH'] ?? ''); ?></td><td><?php echo text($wearValues[1]['ODCYL'] ?? ''); ?></td><td><?php echo text($wearValues[1]['ODAXIS'] ?? ''); ?></td><td><?php echo text($wearValues[1]['ODADD'] ?? ''); ?></td><td><?php echo text($wearValues[1]['ODPRISM'] ?? ''); ?></td></tr>
                        <tr style="background:#f7f7f7;color:#555;"><td><b><?php echo xlt('Wearing OS'); ?></b></td><td><?php echo text($wearValues[1]['OSSPH'] ?? ''); ?></td><td><?php echo text($wearValues[1]['OSCYL'] ?? ''); ?></td><td><?php echo text($wearValues[1]['OSAXIS'] ?? ''); ?></td><td><?php echo text($wearValues[1]['OSADD'] ?? ''); ?></td><td><?php echo text($wearValues[1]['OSPRISM'] ?? ''); ?></td></tr>
                        <tr><td><b><?php echo xlt('OR OD'); ?></b></td>
                          <td><input type="text" class="sphere" name="ORODSPH_1" id="ORODSPH_1" value="<?php echo attr($wearValues[1]['ORODSPH'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" class="cylinder" name="ORODCYL_1" id="ORODCYL_1" value="<?php echo attr($wearValues[1]['ORODCYL'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" class="axis" name="ORODAXIS_1" id="ORODAXIS_1" value="<?php echo attr($wearValues[1]['ORODAXIS'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" name="ORODADD_1" id="ORODADD_1" value="<?php echo attr($wearValues[1]['ORODADD'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" name="ORODPRISM_1" id="ORODPRISM_1" value="<?php echo attr($wearValues[1]['ORODPRISM'] ?? ''); ?>" style="width:80px;"></td></tr>
                        <tr><td><b><?php echo xlt('OR OS'); ?></b></td>
                          <td><input type="text" class="sphere" name="OROSPH_1" id="OROSPH_1" value="<?php echo attr($wearValues[1]['OROSPH'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" class="cylinder" name="OROSCYL_1" id="OROSCYL_1" value="<?php echo attr($wearValues[1]['OROSCYL'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" class="axis" name="OROSAXIS_1" id="OROSAXIS_1" value="<?php echo attr($wearValues[1]['OROSAXIS'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" name="OROSADD_1" id="OROSADD_1" value="<?php echo attr($wearValues[1]['OROSADD'] ?? ''); ?>" style="width:60px;"></td>
                          <td><input type="text" name="OROSPRISM_1" id="OROSPRISM_1" value="<?php echo attr($wearValues[1]['OROSPRISM'] ?? ''); ?>" style="width:80px;"></td></tr>
                        <tr style="background:#eef6ff;color:#333;font-weight:bold;"><td><b><?php echo xlt('Final OD'); ?></b></td><td id="ORFINAL_ODSPH_1"></td><td id="ORFINAL_ODCYL_1"></td><td id="ORFINAL_ODAXIS_1"></td><td id="ORFINAL_ODADD_1"></td><td id="ORFINAL_ODPRISM_1"></td></tr>
                        <tr style="background:#eef6ff;color:#333;font-weight:bold;"><td><b><?php echo xlt('Final OS'); ?></b></td><td id="ORFINAL_OSSPH_1"></td><td id="ORFINAL_OSCYL_1"></td><td id="ORFINAL_OSAXIS_1"></td><td id="ORFINAL_OSADD_1"></td><td id="ORFINAL_OSPRISM_1"></td></tr>
                        <tr><td colspan="6"><?php echo xlt('Comments'); ?>: <input type="text" name="ORCOMMENTS_1" id="ORCOMMENTS_1" value="<?php echo attr($wearValues[1]['ORCOMMENTS'] ?? ''); ?>" style="width:70%;"></td></tr>
                      </table>
                    </div>
                    <?php
                    for ($i = 2; $i < 6; $i++) { //limit to a max of 5 pairs
                        echo generate_specRx($i);
                    }
                    ?>
                  </div>

                    <?php (($MR ?? null) == 1) ? ($display_AR = "") : ($display_AR = "nodisplay");?>
                  <div id="LayerVision_MR" class="refraction manifest borderShadow <?php echo $display_AR; ?>">
                    <i onclick="top.restoreSession();  dispensed('<?php echo attr($pid); ?>');return false;"
                     title="<?php echo xla("List of previously dispensed Spectacle and Contact Lens Rxs"); ?>" class="closeButton_3 fa fa-list-ul"></i>
                    <span class="closeButton_2 fa fa-print" title="<?php echo xla('Dispense this Rx'); ?>" onclick="top.restoreSession();doscript('MR',<?php echo attr($pid); ?>,<?php echo attr($encounter); ?>);return false;"></span>
                    <span class="closeButton fa  fa-times" id="Close_MR" name="Close_MR" title="<?php echo xla('Close this panel and make this a Preference to stay closed'); ?>"></span>
                    <table id="dry_wet_refraction">
                      <th colspan="5"><?php echo xlt('Manifest (Dry) Refraction'); ?></th>
                      <th NOWRAP colspan="2">
                        <input type="checkbox" name="BALANCED" id="Balanced" value="on" <?php if ($BALANCED == 'on') {
                            echo "checked='checked'";
                                                                                        } ?> tabindex="10182">
                        <label for="Balanced" class="input-helper input-helper--checkbox"><?php echo xlt('Balanced'); ?></label>
                      </th>

                      <tr>
                        <td><i class="fa fa-gamepad" name="reverseme" title="<?php echo xla('Convert between plus and minus cylinder'); ?>" aria-hidden="true" id="MR" ></i></td>
                        <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                        <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                        <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                        <td><?php echo xlt('Acuity'); ?></td>
                        <td><?php echo xlt('ADD'); ?></td>
                        <td><?php echo xlt('Jaeger'); ?></td>
                        <td><?php echo xlt('Prisms'); ?></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="MRODSPH" name="MRODSPH" value="<?php echo attr($MRODSPH); ?>" tabindex="10170"></td>
                        <td><input type="text" id="MRODCYL" name="MRODCYL" value="<?php echo attr($MRODCYL); ?>" tabindex="10171"></td>
                        <td><input type="text" id="MRODAXIS"  name="MRODAXIS" value="<?php echo attr($MRODAXIS); ?>" tabindex="10172"></td>
                        <td><input type="text" id="MRODVA"  name="MRODVA" value="<?php echo attr($MRODVA); ?>" tabindex="10176"></td>
                        <td><input type="text" id="MRODADD"  name="MRODADD" value="<?php echo attr($MRODADD); ?>" tabindex="10178"></td>
                        <td><input class="jaeger" type="text" id="MRNEARODVA"  name="MRNEARODVA" value="<?php echo attr($MRNEARODVA); ?>" tabindex="10180"> </td>
                        <td><input type="text" class="prism-summary-input" id="MRODPRISM" name="MRODPRISM" value="<?php echo attr($MRODPRISM); ?>"></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input type="text" id="MROSSPH" name="MROSSPH" value="<?php echo attr($MROSSPH); ?>" tabindex="10173"></td>
                        <td><input type="text" id="MROSCYL" name="MROSCYL" value="<?php echo attr($MROSCYL); ?>" tabindex="10174"></td>
                        <td><input type="text" id="MROSAXIS"  name="MROSAXIS" value="<?php echo attr($MROSAXIS); ?>" tabindex="10175"></td>
                        <td><input type="text" id="MROSVA"  name="MROSVA" value="<?php echo attr($MROSVA); ?>" tabindex="10177"></td>
                        <td><input type="text" id="MROSADD"  name="MROSADD" value="<?php echo attr($MROSADD); ?>" tabindex="10179"></td>
                        <td><input class="jaeger" type="text" id="MRNEAROSVA"  name="MRNEAROSVA" value="<?php echo attr($MRNEAROSVA); ?>" tabindex="10181"></td>
                        <td><input type="text" class="prism-summary-input" id="MROSPRISM" name="MROSPRISM" value="<?php echo attr($MROSPRISM); ?>"></td>
                      </tr>
                    </table>

                    <table>
                      <th colspan="5" class="refraction-panel-title"><?php echo xlt('Cycloplegic (Wet) Refraction'); ?></th>
                      <th class="manifest-wet-method">
                        <select name="WETTYPE" id="WETTYPE" aria-label="<?php echo xla('Method'); ?>" title="<?php echo xla('Cycloplegic refraction method'); ?>">
                          <option value=""><?php echo xlt('Method'); ?></option>
                          <option value="Streak" <?php echo $WETTYPE === 'Streak' ? 'selected' : ''; ?>><?php echo xlt('Streak'); ?></option>
                          <option value="Auto" <?php echo $WETTYPE === 'Auto' ? 'selected' : ''; ?>><?php echo xlt('Auto{{autorefraction}}'); ?></option>
                          <option value="Manual" <?php echo $WETTYPE === 'Manual' ? 'selected' : ''; ?>><?php echo xlt('Manual'); ?></option>
                        </select>
                      </th>
                      <th><i title="<?php echo xla("Dispense Rx"); ?>" class="fa fa-print" onclick="top.restoreSession();doscript('CR',<?php echo attr($pid); ?>,<?php echo attr($encounter); ?>);return false;"></i></th>

                      <tr>
                        <td><i class="fa fa-gamepad" name="reverseme" title="<?php echo xla('Convert between plus and minus cylinder'); ?>" aria-hidden="true" id="CR" ></i></td>
                        <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                        <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                        <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                        <td><?php echo xlt('Acuity'); ?></td>
                        <td><?php echo xlt('Prisms'); ?></td>
                        <td></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="CRODSPH" name="CRODSPH" value="<?php echo attr($CRODSPH); ?>" tabindex="10183"></td>
                        <td><input type="text" id="CRODCYL" name="CRODCYL" value="<?php echo attr($CRODCYL); ?>" tabindex="10184"></td>
                        <td><input type="text" id="CRODAXIS" name="CRODAXIS" value="<?php echo attr($CRODAXIS); ?>" tabindex="10185"></td>
                        <td><input type="text" id="CRODVA" name="CRODVA"  value="<?php echo attr($CRODVA); ?>" tabindex="10189"></td>
                        <td><input type="text" class="prism-summary-input" id="CRODPRISM" name="CRODPRISM" value="<?php echo attr($CRODPRISM); ?>"></td>
                        <td class="manifest-pd-label"><label for="MRBPDD"><?php echo xlt('PD'); ?></label></td>
                        </tr>
                        <tr>
                          <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                          <td><input type="text" id="CROSSPH" name="CROSSPH" value="<?php echo attr($CROSSPH); ?>" tabindex="10186"></td>
                          <td><input type="text" id="CROSCYL" name="CROSCYL" value="<?php echo attr($CROSCYL); ?>" tabindex="10187"></td>
                          <td><input type="text" id="CROSAXIS" name="CROSAXIS" value="<?php echo attr($CROSAXIS); ?>" tabindex="10188"></td>
                          <td><input type="text" id="CROSVA" name="CROSVA" value="<?php echo attr($CROSVA); ?>" tabindex="10190"></td>
                          <td><input type="text" class="prism-summary-input" id="CROSPRISM" name="CROSPRISM" value="<?php echo attr($CROSPRISM); ?>"></td>
                          <td class="shared-pd-cell manifest-pd-input"><input type="text" id="MRBPDD" class="shared-clinical-pd" value="<?php echo attr($clinicalBPDD); ?>"></td>
                        </tr>
                    </table>
                  </div>

                    <?php (($CR ?? null) == 1)  ? ($display_Cyclo = "") : ($display_Cyclo = "nodisplay"); ?>
                  <div id="LayerVision_CR" class="refraction autoref borderShadow <?php echo $display_Cyclo; ?>">
                    <i title="<?php echo xla('Dispense this Rx'); ?>" class="closeButton_2 fa fa-print" onclick="top.restoreSession();doscript('AR',<?php echo attr($pid); ?>,<?php echo attr($encounter); ?>);return false;"></i>
                    <span title="<?php echo xla('Close this panel and make this a Preference to stay closed'); ?>" class="closeButton fa  fa-times" id="Close_CR" name="Close_CR"></span>
                    <table id="autorefraction">
                      <th colspan="9"><?php echo xlt('Auto Refraction'); ?></th>
                      <tr>
                        <td><i class="fa fa-gamepad" name="reverseme" title="<?php echo xla('Convert between plus and minus cylinder'); ?>" aria-hidden="true" id="AR" ></i></td>
                        <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                        <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                        <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                        <td><?php echo xlt('Acuity'); ?></td>
                        <td><?php echo xlt('ADD'); ?></td>
                        <td><?php echo xlt('Jaeger{{Near Acuity Type Jaeger}}'); ?></td>
                        <td><?php echo xlt('Prisms'); ?></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="ARODSPH" name="ARODSPH" value="<?php echo attr($ARODSPH); ?>" tabindex="10220"></td>
                        <td><input type="text" id="ARODCYL" name="ARODCYL" value="<?php echo attr($ARODCYL); ?>" tabindex="10221"></td>
                        <td><input type="text" id="ARODAXIS" name="ARODAXIS" value="<?php echo attr($ARODAXIS); ?>" tabindex="10222"></td>
                        <td><input type="text" id="ARODVA" name="ARODVA" value="<?php echo attr($ARODVA); ?>" tabindex="10228"></td>
                        <td><input type="text" id="ARODADD" name="ARODADD" value="<?php echo attr($ARODADD); ?>" tabindex="10226"></td>
                        <td><input class="jaeger" type="text" id="ARNEARODVA" name="ARNEARODVA" value="<?php echo attr($ARNEARODVA); ?>"></td>
                        <td><input type="text" class="prism-summary-input" id="ARODPRISM" name="ARODPRISM" value="<?php echo attr($ARODPRISM); ?>" tabindex="10230"></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input type="text" id="AROSSPH" name="AROSSPH" value="<?php echo attr($AROSSPH); ?>" tabindex="10223"></td>
                        <td><input type="text" id="AROSCYL" name="AROSCYL" value="<?php echo attr($AROSCYL); ?>" tabindex="10224"></td>
                        <td><input type="text" id="AROSAXIS" name="AROSAXIS" value="<?php echo attr($AROSAXIS); ?>" tabindex="10225"></td>
                        <td><input type="text" id="AROSVA" name="AROSVA" value="<?php echo attr($AROSVA); ?>" tabindex="10229"></td>
                        <td><input type="text" id="AROSADD" name="AROSADD" value="<?php echo attr($AROSADD); ?>" tabindex="10227"></td>
                        <td><input class="jaeger" type="text" id="ARNEAROSVA" name="ARNEAROSVA" value="<?php echo attr($ARNEAROSVA); ?>"></td>
                        <td><input type="text" class="prism-summary-input" id="AROSPRISM" name="AROSPRISM" value="<?php echo attr($AROSPRISM); ?>" tabindex="10231"></td>
                      </tr>
                      <tr class="autoref-comments-heading">
                        <th colspan="7" class="bold pad10"><br /><?php echo xlt('Refraction Comments'); ?>:
<?php
$refractionAdjusted = false;
$pdAdjusted = false;
try {
    $dispRows = QueryUtils::fetchRecords(
        "SELECT REFTYPE, ODSPH, ODCYL, ODAXIS, ODPRISM, OSPRISM, OSSPH, OSCYL, OSAXIS, ODADD, OSADD, ODMIDADD, OSMIDADD, BPDD, date FROM form_eye_mag_dispense WHERE pid=? AND encounter=? ORDER BY date DESC, id DESC",
        [EyeFormData::integer($pid), EyeFormData::integer($encounter)]
    );
    $seen = [];
    foreach ($dispRows as $dr) {
        $rt = (string)($dr['REFTYPE'] ?? '');
        if ($rt === '' || isset($seen[$rt])) { continue; }
        $seen[$rt] = true;
        $map = [
            'AR' => ['ODSPH'=>'ARODSPH','ODCYL'=>'ARODCYL','ODAXIS'=>'ARODAXIS','ODPRISM'=>'ARODPRISM','OSSPH'=>'AROSSPH','OSCYL'=>'AROSCYL','OSAXIS'=>'AROSAXIS','OSPRISM'=>'AROSPRISM','ODADD'=>'ARODADD','OSADD'=>'AROSADD'],
            'MR' => ['ODSPH'=>'MRODSPH','ODCYL'=>'MRODCYL','ODAXIS'=>'MRODAXIS','ODPRISM'=>'MRODPRISM','OSSPH'=>'MROSPH','OSCYL'=>'MROSCYL','OSAXIS'=>'MROSAXIS','OSPRISM'=>'MROSPRISM','ODADD'=>'MRODADD','OSADD'=>'MROSADD'],
            'CR' => ['ODSPH'=>'CRODSPH','ODCYL'=>'CRODCYL','ODAXIS'=>'CRODAXIS','ODPRISM'=>'CRODPRISM','OSSPH'=>'CROSPH','OSCYL'=>'CROSCYL','OSAXIS'=>'CROSAXIS','OSPRISM'=>'CROSPRISM'],
            'CTL'=> ['ODSPH'=>'CTLODSPH','ODCYL'=>'CTLODCYL','ODAXIS'=>'CTLODAXIS','ODPRISM'=>'CTLODPRISM','OSSPH'=>'CTLOSSPH','OSCYL'=>'CTLOSCYL','OSAXIS'=>'CTLOSAXIS','OSPRISM'=>'CTLOSPRISM'],
        ];
        if (!isset($map[$rt])) { continue; }
        foreach ($map[$rt] as $dk => $sk) {
            $dv = trim((string)($dr[$dk] ?? ''));
            $sv = trim((string)($$sk ?? ''));
            if ($dv !== $sv) { $refractionAdjusted = true; break; }
        }
        $pdField = $rt . 'BPDD';
        $pdSource = '';
        if (isset($$pdField) && trim((string)($$pdField)) !== '') {
            $pdSource = $$pdField;
        } elseif (isset($clinicalBPDD) && trim((string)$clinicalBPDD) !== '') {
            $pdSource = $clinicalBPDD;
        } elseif (isset($BPDD)) {
            $pdSource = $BPDD;
        }
        $dispPd = trim((string)($dr['BPDD'] ?? ''));
        $srcPd = trim((string)$pdSource);
        if ($dispPd !== $srcPd) { $pdAdjusted = true; }
    }
} catch (\Throwable $e) { /* ignore */ }
$adjustedLabel = '';
if ($refractionAdjusted && $pdAdjusted) {
    $adjustedLabel = xlt('Refraction and PD were adjusted');
} elseif ($pdAdjusted) {
    $adjustedLabel = xlt('PD was adjusted');
} elseif ($refractionAdjusted) {
    $adjustedLabel = xlt('Final refraction adjusted');
}
if ($adjustedLabel !== '') {
    echo ' <span style="color:red;font-weight:bold;">* ' . text($adjustedLabel) . '</span>';
}
?>
                        </th>
                        <th></th>
                      </tr>
                      <tr class="autoref-comments-row">
                        <td colspan="7" class="autoref-comments-cell"><textarea id="CRCOMMENTS" name="CRCOMMENTS"><?php echo attr($CRCOMMENTS); ?></textarea></td>
                        <td class="shared-pd-cell autoref-pd-cell">
                          <div class="autoref-pd-stack">
                            <label for="ARBPDD"><?php echo xlt('PD'); ?></label>
                            <input type="text" id="ARBPDD" class="shared-clinical-pd" value="<?php echo attr($clinicalBPDD); ?>">
                          </div>
                        </td>
                      </tr>
                    </table>
                  </div>

                    <?php (($CTL ?? null) == 1) ? ($display_CTL = "") : ($display_CTL = "nodisplay"); ?>
                  <div id="LayerVision_CTL" class="refraction CTL borderShadow <?php echo $display_CTL; ?>">
                      <i onclick="top.restoreSession();  dispensed('<?php echo attr($pid); ?>');return false;"
                         title="<?php echo xla("List of previously dispensed Spectacle and Contact Lens Rxs"); ?>" class="closeButton_3 fa fa-list-ul"></i>
                      <i title="<?php echo xla('Dispense this RX'); ?>" class="closeButton_2 fa fa-print" onclick="top.restoreSession();doscript('CTL',<?php echo attr($pid); ?>,<?php echo attr($encounter); ?>);return false;"></i>
                    <span title="<?php echo xla('Close this panel and make this a Preference to stay closed'); ?>" class="closeButton fa  fa-times" id="Close_CTL" name="Close_CTL"></span>
                    <table id="CTL">
                      <th colspan="9"><?php echo xlt('Contact Lens Refraction'); ?></th>
                      <tr>
                        <td class="center">
                          <div id="CTL_box">
                            <table>
                              <tr>
                                <td></td>
                                <td><a href="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/super/edit_list.php?list_id=CTLManufacturer" target="RTop"
                                  title="<?php echo xla('Click here to Edit the Manufacturer List'); ?>"
                                  name="CTL"><?php echo xlt('Manufacturer'); ?> <i class="fa fa-pencil-alt fa-fw"></i> </a>
                                </td>
                                <td><a href="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/super/edit_list.php?list_id=CTLSupplier" target="RTop"
                                  title="<?php echo xla('Click here to Edit the Supplier List'); ?>"
                                  name="CTL"><?php echo xlt('Supplier'); ?> <i class="fa fa-pencil-alt fa-fw"></i> </a>
                                </td>
                                <td><a href="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/super/edit_list.php?list_id=CTLBrand" target="RTop"
                                  title="<?php echo xla('Click here to Edit the Contact Lens Brand List'); ?>"
                                  name="CTL"><?php echo xlt('Brand'); ?> <i class="fa fa-pencil-alt fa-fw"></i> </a>
                                </td>
                              </tr>
                              <tr>
                                <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                                <td>
                                  <!--  Pull from CTL data from list_options which user populates the usual way -->
                                    <?php
                                                      //build manufacturer list from list_options::list_id::CTLManufacturer
                                    $query = "select * from list_options where list_id like 'CTLManufacturer' order by seq";
                                    $CTLMANUFACTURER_data = sqlStatement($query);
                                    while ($row = sqlFetchArray($CTLMANUFACTURER_data)) {
                                        if (!empty($CTLMANUFACTURER_list_OD)) {
                                            $CTLMANUFACTURER_list_OD .= '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLMANUFACTUREROD == $row['option_id']) {
                                                $CTLMANUFACTURER_list_OD .= "selected";
                                            }

                                            $CTLMANUFACTURER_list_OD .= '>' . text(substr((string) $row['title'], 0, 12)) . '</option>
                                        ' ;
                                        } else {
                                            $CTLMANUFACTURER_list_OD = '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLMANUFACTUREROD == $row['option_id']) {
                                                $CTLMANUFACTURER_list_OD = "selected";
                                            }

                                            $CTLMANUFACTURER_list_OD = '>' . text(substr((string) $row['title'], 0, 12)) . '</option>
                                        ' ;
                                        }

                                        if (!empty($CTLMANUFACTURER_list_OS)) {
                                            $CTLMANUFACTURER_list_OS .= '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLMANUFACTUREROS == $row['option_id']) {
                                                $CTLMANUFACTURER_list_OS .= "selected";
                                            }

                                            $CTLMANUFACTURER_list_OS .= '>' . text(substr((string) $row['title'], 0, 12)) . '</option>
                                        ' ;
                                        } else {
                                            $CTLMANUFACTURER_list_OS = '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLMANUFACTUREROS == $row['option_id']) {
                                                $CTLMANUFACTURER_list_OS = "selected";
                                            }

                                            $CTLMANUFACTURER_list_OS = '>' . text(substr((string) $row['title'], 0, 12)) . '</option>
                                        ' ;
                                        }
                                    }

                                                      //build supplier list from list_options::list_id::CTLSupplier
                                    $query = "select * from list_options where list_id like 'CTLSupplier' order by seq";
                                    $CTLSUPPLIER_data = sqlStatement($query);
                                    while ($row = sqlFetchArray($CTLSUPPLIER_data)) {
                                        if (!empty($CTLSUPPLIER_list_OD)) {
                                            $CTLSUPPLIER_list_OD .= '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLSUPPLIEROD == $row['option_id']) {
                                                $CTLSUPPLIER_list_OD .= "selected";
                                            }

                                            $CTLSUPPLIER_list_OD .= '>' . text(substr((string) $row['title'], 0, 10)) . '</option>
                                        ' ;
                                        } else {
                                            $CTLSUPPLIER_list_OD = '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLSUPPLIEROD == $row['option_id']) {
                                                $CTLSUPPLIER_list_OD = "selected";
                                            }

                                            $CTLSUPPLIER_list_OD = '>' . text(substr((string) $row['title'], 0, 10)) . '</option>
                                        ' ;
                                        }

                                        if (!empty($CTLSUPPLIER_list_OS)) {
                                            $CTLSUPPLIER_list_OS .= '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLSUPPLIEROS == $row['option_id']) {
                                                $CTLSUPPLIER_list_OS .= "selected";
                                            }

                                            $CTLSUPPLIER_list_OS .= '>' . text(substr((string) $row['title'], 0, 10)) . '</option>
                                        ' ;
                                        } else {
                                            $CTLSUPPLIER_list_OS = '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLSUPPLIEROS == $row['option_id']) {
                                                $CTLSUPPLIER_list_OS = "selected";
                                            }

                                            $CTLSUPPLIER_list_OS = '>' . text(substr((string) $row['title'], 0, 10)) . '</option>
                                        ' ;
                                        }
                                    }

                                                      //build manufacturer list from list_options::list_id::CTLManufacturer
                                    $query = "select * from list_options where list_id like 'CTLBrand' order by seq";
                                    $CTLBRAND_data = sqlStatement($query);
                                    while ($row = sqlFetchArray($CTLBRAND_data)) {
                                        if (!empty($CTLSBRAND_list_OD)) {
                                            $CTLBRAND_list_OD .= '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLBRANDOD == $row['option_id']) {
                                                $CTLBRAND_list_OD .= "selected";
                                            }

                                            $CTLBRAND_list_OD .= '>' . text(substr((string) $row['title'], 0, 15)) . '</option>
                                        ' ;
                                        } else {
                                            $CTLBRAND_list_OD = '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLBRANDOD == $row['option_id']) {
                                                $CTLBRAND_list_OD = "selected";
                                            }

                                            $CTLBRAND_list_OD = '>' . text(substr((string) $row['title'], 0, 15)) . '</option>
                                        ' ;
                                        }

                                        if (!empty($CTLSBRAN_list_OS)) {
                                            $CTLBRAND_list_OS .= '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLBRANDOS == $row['option_id']) {
                                                $CTLBRAND_list_OS .= "selected";
                                            }

                                            $CTLBRAND_list_OS .= '>' . text(substr((string) $row['title'], 0, 15)) . '</option>
                                        ' ;
                                        } else {
                                            $CTLBRAND_list_OS = '<option value="' . attr($row['option_id']) . '"';
                                            if ($CTLBRANDOS == $row['option_id']) {
                                                $CTLBRAND_list_OS = "selected";
                                            }

                                            $CTLBRAND_list_OS = '>' . text(substr((string) $row['title'], 0, 15)) . '</option>
                                        ' ;
                                        }
                                    }
                                    ?>
                                  <select id="CTLMANUFACTUREROD" name="CTLMANUFACTUREROD" tabindex="10230">
                                    <option></option>
                                    <?php echo $CTLMANUFACTURER_list_OD ?? ''; ?>
                                  </select>
                                </td>
                                <td>
                                  <select id="CTLSUPPLIEROD" name="CTLSUPPLIEROD" tabindex="10231">
                                    <option></option>
                                    <?php echo $CTLSUPPLIER_list_OD ?? ''; ?>
                                  </select>
                                </td>
                                <td>
                                  <select id="CTLBRANDOD" name="CTLBRANDOD" tabindex="10232">
                                    <option></option>
                                    <?php echo $CTLBRAND_list_OD ?? ''; ?>
                                  </select>
                                </td>
                              </tr>
                              <tr >
                                <td><b><?php echo xlt('OS'); ?>:</b></td>
                                <td>
                                  <select id="CTLMANUFACTUREROS" name="CTLMANUFACTUREROS" tabindex="10233">
                                    <option></option>
                                    <?php echo $CTLMANUFACTURER_list_OS ?? ''; ?>
                                  </select>
                                </td>
                                <td>
                                  <select id="CTLSUPPLIEROS" name="CTLSUPPLIEROS" tabindex="10234">
                                    <option></option>
                                    <?php echo $CTLSUPPLIER_list_OS ?? ''; ?>
                                  </select>
                                </td>
                                <td>
                                  <select id="CTLBRANDOS" name="CTLBRANDOS" tabindex="10235">
                                    <option></option>
                                    <?php echo $CTLBRAND_list_OS ?? ''; ?>
                                  </select>
                                </td>
                              </tr>
                            </table>
                          </div>
                        </td>
                      </tr>
                    </table>
                    <table>
                      <tr>
                        <td><i class="fa fa-gamepad" name="reverseme" title="<?php echo xla('Convert between plus and minus cylinder'); ?>" aria-hidden="true" id="CTL" ></i></td>
                        <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                        <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                        <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                        <td><?php echo xlt('BC{{Base Curve}}'); ?></td>
                        <td><?php echo xlt('Diam{{Diameter}}'); ?></td>
                        <td><?php echo xlt('ADD'); ?></td>
                        <td><?php echo xlt('Acuity'); ?></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="CTLODSPH" name="CTLODSPH" value="<?php echo attr($CTLODSPH); ?>" tabindex="10236"></td>
                        <td><input type="text" id="CTLODCYL" name="CTLODCYL" value="<?php echo attr($CTLODCYL); ?>" tabindex="10240"></td>
                        <td><input type="text" id="CTLODAXIS" name="CTLODAXIS" value="<?php echo attr($CTLODAXIS); ?>" tabindex="10241"></td>
                        <td><input type="text" id="CTLODBC" name="CTLODBC" value="<?php echo attr($CTLODBC); ?>" tabindex="10237"></td>
                        <td><input type="text" id="CTLODDIAM" name="CTLODDIAM" value="<?php echo attr($CTLODDIAM); ?>" tabindex="10238"></td>
                        <td><input type="text" id="CTLODADD" name="CTLODADD" value="<?php echo attr($CTLODADD); ?>" tabindex="10242"></td>
                        <td><input type="text" id="CTLODVA" name="CTLODVA" value="<?php echo attr($CTLODVA); ?>" tabindex="10239"></td>
                      </tr>
                      <tr >
                        <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input type="text" id="CTLOSSPH" name="CTLOSSPH" value="<?php echo attr($CTLOSSPH); ?>" tabindex="10243"></td>
                        <td><input type="text" id="CTLOSCYL" name="CTLOSCYL" value="<?php echo attr($CTLOSCYL); ?>" tabindex="10247"></td>
                        <td><input type="text" id="CTLOSAXIS" name="CTLOSAXIS" value="<?php echo attr($CTLOSAXIS); ?>" tabindex="10248"></td>
                        <td><input type="text" id="CTLOSBC" name="CTLOSBC" value="<?php echo attr($CTLOSBC); ?>" tabindex="10244"></td>
                        <td><input type="text" id="CTLOSDIAM" name="CTLOSDIAM" value="<?php echo attr($CTLOSDIAM); ?>" tabindex="10245"></td>
                        <td><input type="text" id="CTLOSADD" name="CTLOSADD" value="<?php echo attr($CTLOSADD); ?>" tabindex="10249"></td>
                        <td><input type="text" id="CTLOSVA" name="CTLOSVA" value="<?php echo attr($CTLOSVA); ?>" tabindex="10246"></td>
                      </tr>
                      <tr>
                        <td colspan="2" class="right bold">
                            <?php echo xlt('Comments'); ?>:
                        </td>
                        <td colspan="6">
                          <textarea name="CTL_COMMENTS" id="CTL_COMMENTS" tabindex="10250"><?php echo text($CTL_COMMENTS); ?></textarea>
                        </td>
                      </tr>
                    </table>
                  </div>

                    <?php (($ADDITIONAL ?? null) == 1) ? ($display_Add = "") : ($display_Add = "nodisplay"); ?>
                  <div id="LayerVision_ADDITIONAL" class="refraction borderShadow <?php echo $display_Add; ?>">
                    <span title="<?php echo xla('Close and make this a Preference to stay closed'); ?>" class="closeButton fa  fa-times" id="Close_ADDITIONAL" name="Close_ADDITIONAL"></span>

                    <table id="Additional">
                      <th colspan=9><?php echo xlt('Additional Data Points'); ?></th>
                      <tr><td></td>
                        <td title="<?php echo xla('Pinhole Vision'); ?>"><?php echo xlt('PH{{pinhole acuity}}'); ?></td>
                        <td title="<?php echo xla('Potential Acuity Meter'); ?>"><?php echo xlt('PAM{{Potential Acuity Meter}}'); ?></td>
                        <td title="<?php echo xla('Laser Interferometry Acuity'); ?>"><?php echo xlt('LI{{Laser Interferometry Acuity}}'); ?></td>
                        <td title="<?php echo xla('Brightness Acuity Testing'); ?>"><?php echo xlt('BAT{{Brightness Acuity Testing}}'); ?></td>
                        <td><?php echo xlt('K1{{Keratometry 1}}'); ?></td>
                        <td><?php echo xlt('K2{{Keratometry 2}}'); ?></td>
                        <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                      </tr>
                      <tr><td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="PHODVA" name="PHODVA" title="<?php echo xla('Pinhole Vision'); ?>" value="<?php echo attr($PHODVA); ?>" tabindex="10251"></td>
                        <td><input type="text" id="PAMODVA" name="PAMODVA" title="<?php echo xla('Potential Acuity Meter'); ?>" value="<?php echo attr($PAMODVA); ?>" tabindex="10253"></td>
                        <td><input type="text" id="LIODVA" name="LIODVA"  title="<?php echo xla('Laser Interferometry'); ?>" value="<?php echo attr($LIODVA); ?>" tabindex="10255"></td>
                        <td><input type="text" id="GLAREODVA" name="GLAREODVA" title="<?php echo xla('Brightness Acuity Testing'); ?>" value="<?php echo attr($GLAREODVA); ?>" tabindex="10257"></td>
                        <td><input type="text" id="ODK1" name="ODK1" value="<?php echo attr($ODK1); ?>" tabindex="10259"></td>
                        <td><input type="text" id="ODK2" name="ODK2" value="<?php echo attr($ODK2); ?>" tabindex="10260"></td>
                        <td><input type="text" id="ODK2AXIS" name="ODK2AXIS" value="<?php echo attr($ODK2AXIS); ?>" tabindex="10261"></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input type="text" id="PHOSVA" name="PHOSVA" title="<?php echo xla('Pinhole Vision'); ?>" value="<?php echo attr($PHOSVA); ?>" tabindex="10252"></td>
                        <td><input type="text" id="PAMOSVA" name="PAMOSVA" title="<?php echo xla('Potential Acuity Meter'); ?>" value="<?php echo attr($PAMOSVA); ?>" tabindex="10254"></td>
                        <td><input type="text" id="LIOSVA" name="LIOSVA" title="<?php echo xla('Laser Interferometry'); ?>" value="<?php echo attr($LIOSVA); ?>" tabindex="10256"></td>
                        <td><input type="text" id="GLAREOSVA" name="GLAREOSVA" title="<?php echo xla('Brightness Acuity Testing'); ?>" value="<?php echo attr($GLAREOSVA); ?>"  tabindex="10258"></td>
                        <td><input type="text" id="OSK1" name="OSK1" value="<?php echo attr($OSK1); ?>" tabindex="10262"></td>
                        <td><input type="text" id="OSK2" name="OSK2" value="<?php echo attr($OSK2); ?>" tabindex="10263"></td>
                        <td><input type="text" id="OSK2AXIS" name="OSK2AXIS" value="<?php echo attr($OSK2AXIS); ?>" tabindex="10264"></td>
                      </tr>
                      <tr><td>&nbsp;</td></tr>
                      <tr>
                        <td></td>
                        <td title="<?php echo xla('Axial Length'); ?>"><?php echo xlt('AxLength{{axial Length}}'); ?></td>
                        <td title="<?php echo xla('Anterior Chamber Depth'); ?>"><?php echo xlt('ACD{{anterior chamber depth}}'); ?></td>
                        <td title="<?php echo xla('Binocular pupillary distance'); ?>"><?php echo xlt('PD{{Binocular pupillary distance}}'); ?></td>
                        <td title="<?php echo xla('Lens Thickness'); ?>"><?php echo xlt('LT{{lens thickness}}'); ?></td>
                        <td title="<?php echo xla('White-to-white'); ?>"><?php echo xlt('W2W{{white-to-white}}'); ?></td>
                        <td title="<?php echo xla('Equivalent contact lens power at the corneal level'); ?>"><?php echo xlt('ECL{{equivalent contact lens power at the corneal level}}'); ?></td>
                        <td><?php echo xlt('VABiNoc{{Binocular Visual Acuity}}'); ?></td>
                      </tr>
                      <tr><td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="ODAXIALLENGTH" name="ODAXIALLENGTH"  value="<?php echo attr($ODAXIALLENGTH); ?>"  tabindex="10265"></td>
                        <td><input type="text" id="ODACD" name="ODACD"  value="<?php echo attr($ODACD); ?>" tabindex="10267"></td>
                        <td rowspan="2" class="shared-pd-cell additional-pd-cell">
                          <label class="sr-only" for="BPDD"><?php echo xlt('Binocular PD'); ?></label>
                          <input type="text" id="BPDD" name="BPDD" class="shared-clinical-pd" value="<?php echo attr($clinicalBPDD); ?>" tabindex="10269">
                          <input type="hidden" id="ODPDMeasured" name="ODPDMeasured" value="<?php echo attr($ODPDMeasured); ?>">
                          <input type="hidden" id="OSPDMeasured" name="OSPDMeasured" value="<?php echo attr($OSPDMeasured); ?>">
                        </td>
                        <td><input type="text" id="ODLT" name="ODLT"  value="<?php echo attr($ODLT); ?>" tabindex="10271"></td>
                        <td><input type="text" id="ODW2W" name="ODW2W"  value="<?php echo attr($ODW2W); ?>" tabindex="10273"></td>
                        <td><input type="text" id="ODECL" name="ODECL"  value="<?php echo attr($ODECL ?? ''); ?>" tabindex="10275"></td>
                        <td rowspan="2"><input type="text" id="BINOCVA" name="BINOCVA"  value="<?php echo attr($BINOCVA); ?>"></td>
                      </tr>
                      <tr>
                        <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input type="text" id="OSAXIALLENGTH" name="OSAXIALLENGTH" value="<?php echo attr($OSAXIALLENGTH); ?>" tabindex="10266"></td>
                        <td><input type="text" id="OSACD" name="OSACD" value="<?php echo attr($OSACD); ?>" tabindex="10268"></td>
                        <td><input type="text" id="OSLT" name="OSLT" value="<?php echo attr($OSLT); ?>" tabindex="10272"></td>
                        <td><input type="text" id="OSW2W" name="OSW2W" value="<?php echo attr($OSW2W); ?>" tabindex="10274"></td>
                        <td><input type="text" id="OSECL" name="OSECL" value="<?php echo attr($OSECL ?? ''); ?>" tabindex="10276"></td>
                        <!--  <td><input type="text" id="pend" name="pend" value="<?php echo attr($pend ?? ''); ?>"></td> -->
                      </tr>
                    </table>
                  </div>

                    <?php (($VAX ?? null) == 1) ? ($display_Add = "") : ($display_Add = "nodisplay"); ?>
                  <div id="LayerVision_VAX" class="refraction borderShadow <?php echo $display_Add; ?>">
                    <span title="<?php echo attr('Close this panel and make this a Preference to stay closed'); ?>" class="closeButton fa  fa-times" id="Close_VAX" name="Close_VAX"></span>
                    <table id="Additional_VA">
                      <tr>
                          <th colspan="9"><?php echo xlt('Visual Acuity'); ?></th>
                      </tr>
                      <tr><td></td>
                        <td title="<?php echo xla('Acuity without correction'); ?>"><?php echo xlt('SC{{Acuity without correction}}'); ?></td>
                        <td title="<?php echo xla('Acuity with correction'); ?>"><?php echo xlt('W Rx{{Acuity with correction}}'); ?></td>
                        <td title="<?php echo xla('Acuity with Autorefraction'); ?>"><?php echo xlt('AR{{Autorefraction Acuity}}'); ?></td>
                        <td title="<?php echo xla('Acuity with Manifest Refraction'); ?>"><?php echo xlt('MR{{Manifest Refraction}}'); ?></td>
                        <td title="<?php echo xla('Acuity with Cycloplegic Refraction'); ?>"><?php echo xlt('CR{{Cycloplegic Refraction}}'); ?></td>
                        <td title="<?php echo xla('Acuity with Pinhole'); ?>"><?php echo xlt('PH{{pinhole acuity}}'); ?></td>
                        <td title="<?php echo xla('Acuity with Contact Lenses'); ?>"><?php echo xlt('CTL{{Contact Lens}}'); ?></td>

                      </tr>
                      <tr><td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input type="text" id="SCODVA_copy_brd" name="SCODVA_copy_brd" value="<?php echo attr($SCODVA); ?>" tabindex="10300"></td>
                        <td><input type="text" id="ODVA_1_copy_brd" name="ODVA_1_copy_brd" value="<?php echo attr($wearValues[1]["ODVA"] ?? ''); ?>" tabindex="10302"></td>
                        <td><input type="text" id="ARODVA_copy_brd" name="ARODVA_copy_brd" value="<?php echo attr($ARODVA); ?>" tabindex="10304"></td>
                        <td><input type="text" id="MRODVA_copy_brd" name="MRODVA_copy_brd" value="<?php echo attr($MRODVA); ?>" tabindex="10306"></td>
                        <td><input type="text" id="CRODVA_copy_brd" name="CRODVA_copy_brd" value="<?php echo attr($CRODVA); ?>" tabindex="10308"></td>
                        <td><input type="text" id="PHODVA_copy_brd" name="PHODVA_copy_brd" value="<?php echo attr($PHODVA); ?>" tabindex="10310"></td>
                        <td><input type="text" id="CTLODVA_copy_brd" name="CTLODVA_copy_brd" value="<?php echo attr($CTLODVA); ?>" tabindex="10312"></td>
                      </tr>
                      <tr><td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input type="text" id="SCOSVA_copy"     name="SCOSVA_copy"     value="<?php echo attr($SCOSVA); ?>" tabindex="10301"></td>
                        <td><input type="text" id="OSVA_1_copy_brd" name="OSVA_1_copy_brd" value="<?php echo attr($wearValues[1]["OSVA"] ?? ''); ?>" tabindex="10303"></td>
                        <td><input type="text" id="AROSVA_copy_brd" name="AROSVA_copy_brd" value="<?php echo attr($AROSVA); ?>" tabindex="10305"></td>
                        <td><input type="text" id="MROSVA_copy_brd" name="MROSVA_copy_brd" value="<?php echo attr($MROSVA); ?>" tabindex="10307"></td>
                        <td><input type="text" id="CROSVA_copy_brd" name="CROSVA_copy_brd" value="<?php echo attr($CROSVA); ?>" tabindex="10309"></td>
                        <td><input type="text" id="PHOSVA_copy_brd" name="PHOSVA_copy_brd" value="<?php echo attr($PHOSVA); ?>" tabindex="10311"></td>
                        <td><input type="text" id="CTLOSVA_copy_brd" name="CTLOSVA_copy_brd" value="<?php echo attr($CTLOSVA); ?>" tabindex="10313"></td>
                      </tr>
                      <tr><td>&nbsp;</td></tr>
                      <tr>
                        <td></td>
                        <td title="<?php echo xla('Near Acuity without Correction'); ?>"><?php echo xlt('scNear{{without correction near}}'); ?></td>
                        <td title="<?php echo xla('Near Acuity with Correction'); ?>"><?php echo xlt('ccNear{{with correction at near}}'); ?></td>
                        <td title="<?php echo xla('Near Acuity with Autorefraction'); ?>"><?php echo xlt('ARNear{{autorefraction near}}'); ?></td>
                        <td title="<?php echo xla('Near Acuity with Manifest (Dry) refraction'); ?>"><?php echo xlt('MRNear{{manifest refraction near}}'); ?></td>
                        <td title="<?php echo xla('Potential Acuity'); ?>"><?php echo xlt('PAM{{Potential Acuity Meter}}'); ?></td>
                        <td title="<?php echo xla('Brightness Acuity Testing'); ?>"><?php echo xlt('BAT{{Brightness Acuity Testing}}'); ?></td>
                        <td title="<?php echo xla('Contrast Acuity'); ?>"><?php echo xlt('Contrast{{Contrast Visual Acuity}}'); ?></td>
                      </tr>
                      <tr><td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                        <td><input class="jaeger" type="text" id="SCNEARODVA" title="<?php echo xla('Near Acuity without Correction'); ?>" name="SCNEARODVA" value="<?php echo attr($SCNEARODVA); ?>" tabindex="10320"></td>
                        <td><input class="jaeger" type="text" id="ODNEARVA_1_copy_brd" title="<?php echo xla('Near Acuity with Correction'); ?>" name="ODNEARVA_1_copy_brd" value="<?php echo attr($wearValues[1]["ODNEARVA"] ?? ''); ?>" tabindex="10322"></td>
                        <td><input class="jaeger" type="text" id="ARNEARODVA_copy_brd" title="<?php echo xla('Near Acuity AutoRefraction'); ?>" name="ARNEARODVA_copy_brd" value="<?php echo attr($ARNEARODVA); ?>" tabindex="10324"></td>
                        <td><input class="jaeger" type="text" id="MRNEARODVA_copy_brd" title="<?php echo xla('Near Acuity Manifest Refraction'); ?>" name="MRNEARODVA_copy_brd" value="<?php echo attr($MRNEARODVA); ?>" tabindex="10326"></td>
                        <td><input type="text" id="PAMODVA_copy_brd" title="<?php echo xla('Potential Acuity Meter'); ?>" name="PAMODVA_copy_brd" value="<?php echo attr($PAMODVA); ?>" tabindex="10328"></td>
                        <td><input type="text" id="GLAREODVA_copy_brd" title="<?php echo xla('Brightness Acuity Testing'); ?>" name="GLAREODVA_copy_brd" value="<?php echo attr($GLAREODVA); ?>" tabindex="10330"></td>
                        <td><input type="text" id="CONTRASTODVA_copy_brd" title="<?php echo xla('Contrast Acuity Testing'); ?>" name="CONTRASTODVA_copy_brd" value="<?php echo attr($CONTRASTODVA ?? ''); ?>" tabindex="10332"></td>
                      </tr>
                      <tr><td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                        <td><input class="jaeger" type="text" id="SCNEAROSVA" title="<?php echo xla('Near Acuity without Correction'); ?>" name="SCNEAROSVA" value="<?php echo attr($SCNEAROSVA); ?>" tabindex="10321"></td>
                        <td><input class="jaeger" type="text" id="OSNEARVA_1_copy_brd" title="<?php echo xla('Near Acuity with Correction'); ?>" name="OSNEARVA_1_copy_brd" value="<?php echo attr($wearValues[1]["OSNEARVA"] ?? ''); ?>" tabindex="10323"></td>
                        <td><input class="jaeger" type="text" id="ARNEAROSVA_copy" title="<?php echo xla('Near Acuity AutoRefraction'); ?>" name="ARNEAROSVA_copy" value="<?php echo attr($ARNEAROSVA); ?>" tabindex="10325"></td>
                        <td><input class="jaeger" type="text" id="MRNEAROSVA_copy" title="<?php echo xla('Near Acuity Manifest Refraction'); ?>" name="MRNEAROSVA_copy" value="<?php echo attr($MRNEAROSVA); ?>" tabindex="10327"></td>
                        <td><input type="text" id="PAMOSVA_copy_brd" title="<?php echo xla('Potential Acuity Meter'); ?>" name="PAMOSVA_copy_brd" value="<?php echo attr($PAMOSVA); ?>" tabindex="10329"></td>
                        <td><input type="text" id="GLAREOSVA_copy_brd" title="<?php echo xla('Brightness Acuity Testing'); ?>" name="GLAREOSVA_copy_brd" value="<?php echo attr($GLAREOSVA); ?>" tabindex="10331"></td>
                        <td><input type="text" id="CONTRASTOSVA" title="<?php echo xla('Contrast Acuity Testing'); ?>" name="CONTRASTOSVA" value="<?php echo attr($CONTRASTOSVA ?? ''); ?>" tabindex="10333"></td>
                      </tr>
                    </table>
                  </div>
              </div>
              </div>
              <!-- end of the refraction box -->
              <!-- start of the exam selection/middle menu row -->
              <div class="sections" name="mid_menu" id="mid_menu">
                <span id="EXAM_defaults" name="EXAM_defaults" value="Defaults" class="btn btn-danger"><i class="fas fa-newspaper"></i>&nbsp;<b><?php echo xlt('Defaults'); ?></b></span>
                <span id="EXAM_TEXT" name="EXAM_TEXT" value="TEXT" class="btn btn-secondary"><i class="far fa-file-alt"></i>&nbsp;<b><?php echo xlt('Text'); ?></b></span>
                <span id="EXAM_DRAW" name="EXAM_DRAW" value="DRAW" class="btn btn-secondary">
                  <i class="fa fa-paint-brush fa-sm"> </i>&nbsp;<b><?php echo xlt('Draw'); ?></b></span>
                  <span id="EXAM_QP" name="EXAM_QP" title="<?php echo xla('Open the Quick Pick panels'); ?>" value="QP" class="btn btn-secondary">
                    <i class="fa fa-database fa-sm"> </i>&nbsp;<b><?php echo xlt('Quick Picks'); ?></b>
                  </span>
                    <?php
                  // output is defined above and if there are old visits, check for orders in eye_mag_functions:
                  // $output = priors_select("ALL",$id,$id,$pid);
                    $title = ($output_priors == '')
                        ? xla("There are no prior visits documented to display for this patient.")
                        : xla("Display old exam findings and copy forward if desired");?>
                  <span id="PRIORS_ALL_left_text" name="PRIORS_ALL_left_text"
                  class="btn btn-secondary"><i class="fa fa-paste" title="<?php echo $title; ?>"></i>
                    <?php
                    if ($output_priors != '') {
                        echo $output_priors;
                    } else {
                        echo "<b>" . xlt("First visit: No Old Records") . "</b>";
                    }
                    ?>&nbsp;
                </span>
                  <span id="DOTPHRASE_MID" name="DOTPHRASE_MID" class="mid_dp btn btn-secondary">
                    <input type="text" id="mid_dp_search" name="mid_dp_search" autocomplete="off"
                           aria-label="<?php echo xla('My Phrases'); ?>"
                           placeholder="<?php echo xla('My Multi-field Phrases'); ?>"
                           style="width:200px; vertical-align:middle;">
                    <i class="fa fa-dot-circle" id="BUTTON_mid_dp_builder" title="<?php echo xla('Open My Phrase Builder'); ?>" style="cursor:pointer;margin:0 3px 0 5px;vertical-align:middle;" aria-hidden="true"></i>
                  </span>
              </div>
              <!-- end of the exam selection row -->

              <!-- start of the Shorthand Entry Box -->
              <div id="EXAM_KB" name="EXAM_KB" class="kb borderShadow nodisplay">
                <span class="closeButton fa fa-times" id="CLOSE_kb" name="CLOSE_kb"></span>
                <span class="BAR2_kb" title="<?php echo xla('Click to display shorthand field names.'); ?>" class="ke"><b><?php echo xlt('Shorthand'); ?></b>
                </span>

                <a  target="_shorthand" href="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/eye_mag/help.php">
                <i title="<?php echo xla('Click for Shorthand Help.'); ?>" class="fa fa-info-circle fa-1"></i>
                </a><br />
                <textarea id="ALL_keyboard_left" name="ALL_keyboard_left" tabindex='1000'></textarea>
              </div>
              <!-- end of the Shorthand Entry Box -->

              <!-- end reporting div -->
              <span class="anchor" id="SELECTION_ROW_anchor"></span>

              <!-- Start of the exam sections -->
              <div class="loading" id="EXAM_sections_loading" name="EXAM_sections_loading">
                  <hr></hr>
                  <i class="fa fa-spinner fa-spin"></i>
              </div>

              <div class="nodisplay" id="DA_EXAM_sections" name="DA_EXAM_sections">
                  <!-- start External Exam -->
                  <div id="EXT_1" name="EXT_1" class="clear_both">
                      <span class="anchor" id="EXT_anchor"></span>
                      <div id="EXT_left" class="exam_section_left borderShadow" >
                        <div id="EXT_left_text" class="TEXT_class">
                          <i class="closeButton_2 fa fa-paint-brush" title="<?php echo xla('External Draw Panel'); ?>" id="BUTTON_DRAW_EXT" name="BUTTON_DRAW_EXT"></i>
                          <i class="closeButton_3 fa fa-database" title="<?php echo xla('Quick Picks'); ?>" id="BUTTON_QP_EXT" name="BUTTON_QP_EXT"></i>
                          <i class="closeButton_4 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and Codes"); ?>"></i>
                            <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Open/Close External Exam panels'); ?>" id="BUTTON_TAB_EXT" name="BUTTON_TAB_EXT"></i>
                            <b><?php echo xlt('External Exam'); ?>:</b><div class="kb kb_left" title="<?php echo xla("External Exam Default Values"); ?>"><?php echo text('DEXT'); ?>

                            </div><br />
                          <div id="EXT_left_1">
                            <table>
                                <?php
                                  [$imaging, $episode] = display($pid, $encounter, "EXT");
                                  echo $episode;
                                ?>
                            </table>
                            <table>
                                  <tr>
                                    <td></td><td><?php echo xlt('R'); ?></td><td><?php echo xlt('L{{left}}'); ?></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Levator Function'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('LF{{levator function}}'); ?></div><?php echo xlt('Lev Fn{{levator function}}'); ?></td>
                                      <td><input  type="text"  name="RLF" id="RLF" class="EXT" value="<?php echo attr($RLF); ?>"></td>
                                      <td><input  type="text"  name="LLF" id="LLF" class="EXT" value="<?php echo attr($LLF); ?>"></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Marginal Reflex Distance'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('MRD{{marginal reflex distance}}'); ?></div><?php echo xlt('MRD{{marginal reflex distance}}'); ?></td>
                                      <td><input type="text" size="1" name="RMRD" id="RMRD" class="EXT" value="<?php echo attr($RMRD); ?>"></td>
                                      <td><input type="text" size="1" name="LMRD" id="LMRD" class="EXT" value="<?php echo attr($LMRD); ?>"></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Vertical Fissure: central height between lid margins'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('VF{{vertical fissure}}'); ?></div><?php echo xlt('Vert Fissure{{vertical fissure}}'); ?></td>
                                      <td><input type="text" size="1" name="RVFISSURE" id="RVFISSURE" class="EXT" value="<?php echo attr($RVFISSURE); ?>"></td>
                                      <td><input type="text" size="1" name="LVFISSURE" id="LVFISSURE" class="EXT" value="<?php echo attr($LVFISSURE); ?>"></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Any carotid bruits appreciated?'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('CAR{{carotid arteries}}'); ?></div><?php echo xlt('Carotid{{carotid arteries}}'); ?></td>
                                      <td><input  type="text"  name="RCAROTID" id="RCAROTID" class="EXT" class="EXT" value="<?php echo attr($RCAROTID); ?>"></td>
                                      <td><input  type="text"  name="LCAROTID" id="LCAROTID" class="EXT" value="<?php echo attr($LCAROTID); ?>"></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Temporal Arteries'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('TA{{temporal arteries}}'); ?></div>
                                        <?php echo xlt('Temp. Art.{{temporal arteries}}'); ?></td>
                                      <td><input type="text" size="1" name="RTEMPART" id="RTEMPART" class="EXT" value="<?php echo attr($RTEMPART); ?>"></td>
                                      <td><input type="text" size="1" name="LTEMPART" id="LTEMPART" class="EXT" value="<?php echo attr($LTEMPART); ?>"></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Cranial Nerve 5: Trigeminal Nerve'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('CN5{{cranial nerve five}}'); ?></div><?php echo xlt('CN V{{cranial nerve five}}'); ?></td>
                                      <td><input type="text" size="1" name="RCNV" id="RCNV" class="EXT" value="<?php echo attr($RCNV); ?>"></td>
                                      <td><input type="text" size="1" name="LCNV" id="LCNV" class="EXT" value="<?php echo attr($LCNV); ?>"></td>
                                  </tr>
                                  <tr>
                                      <td class="right" title="<?php echo xla('Cranial Nerve 7: Facial Nerve'); ?>">
                                        <div class="kb kb_left"><?php echo xlt('CN7{{cranial nerve seven}}'); ?></div><?php echo xlt('CN VII{{cranial nerve seven}}'); ?></td>
                                      <td><input type="text" size="1" name="RCNVII" class="EXT" id="RCNVII" value="<?php echo attr($RCNVII); ?>"></td>
                                      <td><input type="text" size="1" name="LCNVII" class="EXT" id="LCNVII" value="<?php echo attr($LCNVII); ?>"></td>
                                  </tr>

                                  <tr><td colspan=3 class="underline"><?php echo xlt('Hertel Exophthalmometry'); ?></td></tr>
                                  <tr class="center">
                                      <td>
                                          <input type="text" size="1" id="ODHERTEL" name="ODHERTEL" class="EXT" value="<?php echo attr($ODHERTEL); ?>">
                                          <i class="fa fa-minus"></i>
                                      </td>
                                      <td>
                                          <input type="text" size=3  id="HERTELBASE" name="HERTELBASE" class="EXT" value="<?php echo attr($HERTELBASE); ?>">
                                          <i class="fa fa-minus"></i>
                                      </td>
                                      <td>
                                          <input type="text" size=1  id="OSHERTEL" name="OSHERTEL" class="EXT" value="<?php echo attr($OSHERTEL); ?>">
                                      </td>
                                  </tr>
                                  <tr>
                                    <td><div class="kb kb_center"><?php echo xlt('RH{{right hertel measurement}}'); ?></div></td>
                                    <td><div class="kb kb_center"><?php echo xlt('HERT{{Hertel exophthalmometry}}'); ?></div></td>
                                    <td><div class="kb kb_center"><?php echo xlt('LH{{left hertel measurement}}'); ?></div></td>
                                  </tr>
                            </table>
                          </div>

                            <?php (($EXT_VIEW ?? null) == 1) ? ($display_EXT_view = "wide_textarea") : ($display_EXT_view = "narrow_textarea");?>
                            <?php ($display_EXT_view == "wide_textarea") ? ($marker = "fa-minus-square") : ($marker = "fa-plus-square");?>
                          <div id="EXT_text_list" name="EXT_text_list" class="borderShadow  <?php echo attr($display_EXT_view); ?>">
                              <span class="top_right far <?php echo attr($marker); ?>" name="EXT_text_view" id="EXT_text_view"></span>
                              <table cellspacing="0" cellpadding="0">
                                  <tr>
                                      <th>
                                          <i class="float-left fas fa-times copier" id="clear_EXT_R" title="<?php echo xla('Clear Right side values'); ?>"></i>
                                          <i class="fas fa-angle-double-down copier" id="EXT_defaults_R" title="<?php echo xla('Enter defaults for Right side');?>"></i>
                                          <?php echo xlt('Right'); ?>
                                          <i class="float-right fas fa-arrow-right copier" id="EXT_R_L" title="<?php echo xla('Copy Right to Left');?>"></i>
                                      </th>
                                      <th></th>
                                      <th>
                                          <i class="float-left fas fa-arrow-left copier" id="EXT_L_R" title="<?php echo xla('Copy Left to Right');?>"></i>
                                          <i class="fas fa-angle-double-down copier" id="EXT_defaults_L" title="<?php echo xla('Enter defaults values for Left side');?>"></i>
                                          <?php echo xlt('Left'); ?>
                                          <i class="delButton_2 fas fa-times copier" id="clear_EXT_L" title="<?php echo xla('Clear Left side values'); ?>"></i>
                                      </th>
                                  </tr>
                                  <tr>
                                      <td><textarea name="RBROW" id="RBROW" class="right EXT"><?php echo text($RBROW); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_RBROW_LBROW"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_LBROW_RBROW"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Brow'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RB{{right brow}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LB{{left brow}}'); ?></div>
                                      </td>
                                      <td><textarea name="LBROW" id="LBROW" class="left EXT"><?php echo text($LBROW); ?></textarea>
                                      </td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="RUL" id="RUL" class="right EXT"><?php echo text($RUL); ?></textarea></td>
                                      <td><div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_RUL_LUL"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_LUL_RUL"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Upper Lids'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RUL{{right upper eyelid}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LUL{{left upper eyelid}}'); ?></div>
                                      </td>
                                      <td><textarea name="LUL" id="LUL" class="left EXT"><?php echo text($LUL); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="RLL" id="RLL" class="right EXT"><?php echo text($RLL); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_RLL_LLL"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_LLL_RLL"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Lower Lids'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RLL{{right lower eyelid}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LLL{{left lower eyelid}}'); ?></div></td>
                                      <td><textarea name="LLL" id="LLL" class="left EXT"><?php echo text($LLL); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="RMCT" id="RMCT" class="right EXT"><?php echo text($RMCT); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_RMCT_LMCT"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_LMCT_RMCT"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Medial Canthi'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RMC{{right medial canthus}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LMC{{left medial chathus}}'); ?></div></td>
                                      <td><textarea name="LMCT" id="LMCT" class="left EXT"><?php echo text($LMCT); ?></textarea></td>
                                  </tr>
                                   <tr>
                                      <td><textarea name="RADNEXA" id="RADNEXA" class="right EXT"><?php echo text($RADNEXA); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_RADNEXA_LADNEXA"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_LADNEXA_RADNEXA"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Adnexa'); ?></div>
                                            <div class="kb kb_left"><?php echo xlt('RAD{{right adnexa}}'); ?></div>
                                            <div class="kb kb_right"><?php echo xlt('LAD{{left adnexa}}'); ?></div></td>
                                      <td><textarea name="LADNEXA" id="LADNEXA" class="left EXT"><?php echo text($LADNEXA); ?></textarea></td>
                                  </tr>
                              </table>
                          </div>  <br />
                          <div id="EXT_COMMENTS_DIV" class="QP_lengthen" >
                            <b><?php echo xlt('Comments'); ?>:</b><div class="kb kb_left"><?php echo xlt('ECOM{{external comments abbreviation}}'); ?></div>
                            <br />
                            <textarea id="EXT_COMMENTS" name="EXT_COMMENTS" class="EXT"><?php echo text($EXT_COMMENTS); ?></textarea>
                          </div>
                        </div>
                      </div>
                      <div id="EXT_right" name="EXT_right" class="exam_section_right borderShadow text_clinical">
                        <?php display_draw_section("EXT", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                        <div id="PRIORS_EXT_left_text" name="PRIORS_EXT_left_text" class="PRIORS_class PRIORS">
                            <i class="fa fa-spinner fa-spin"></i>
                        </div>
                          <div id="QP_EXT" name="QP_EXT" class="QP_class">
                              <input type="hidden" id="EXT_prefix" name="EXT_prefix" value="<?php echo attr($EXT_prefix ?? ''); ?>">

                              <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_EXT" name="BUTTON_TEXTD_EXT" value="1"></span>
                              <div class="qp10">
                                  <span class="eye_button eye_button_selected" id="EXT_prefix_off" name="EXT_prefix_off" onclick="$('#EXT_prefix').val('').trigger('change');"><?php echo xlt('Off'); ?></span>
                                  <span class="eye_button" id="EXT_defaults" name="EXT_defaults"><?php echo xlt('Defaults'); ?></span>
                                  <span class="eye_button" id="EXT_prefix_no" name="EXT_prefix_no" onclick="$('#EXT_prefix').val('no').trigger('change');"> <?php echo xlt('no'); ?> </span>
                                  <span class="eye_button" id="EXT_prefix_trace" name="EXT_prefix_trace"  onclick="$('#EXT_prefix').val('trace').trigger('change');"> <?php echo xlt('tr'); ?> </span>
                                  <span class="eye_button" id="EXT_prefix_1" name="EXT_prefix_1"  onclick="$('#EXT_prefix').val('+1').trigger('change');"> <?php echo xlt('+1'); ?> </span>
                                  <span class="eye_button" id="EXT_prefix_2" name="EXT_prefix_2"  onclick="$('#EXT_prefix').val('+2').trigger('change');"> <?php echo xlt('+2'); ?> </span>
                                  <span class="eye_button" id="EXT_prefix_3" name="EXT_prefix_3"  onclick="$('#EXT_prefix').val('+3').trigger('change');"> <?php echo xlt('+3'); ?> </span>
                                    <?php echo $selector = priors_select("EXT", $id, $id, $pid); ?>
                              </div>
                              <div name="QP_11">
                                  <span class="eye_button" id="EXT_prefix_1mm" name="EXT_prefix_1mm"  onclick="$('#EXT_prefix').val('1mm').trigger('change');"> 1<?php echo xlt('mm{{millimeters}}'); ?> </span>  <br />
                                  <span class="eye_button" id="EXT_prefix_2mm" name="EXT_prefix_2mm"  onclick="$('#EXT_prefix').val('2mm').trigger('change');"> 2<?php echo xlt('mm{{millimeters}}'); ?> </span>  <br />
                                  <span class="eye_button" id="EXT_prefix_3mm" name="EXT_prefix_3mm"  onclick="$('#EXT_prefix').val('3mm').trigger('change');"> 3<?php echo xlt('mm{{millimeters}}'); ?> </span>  <br />
                                  <span class="eye_button" id="EXT_prefix_4mm" name="EXT_prefix_4mm"  onclick="$('#EXT_prefix').val('4mm').trigger('change');"> 4<?php echo xlt('mm{{millimeters}}'); ?> </span>  <br />
                                  <span class="eye_button" id="EXT_prefix_5mm" name="EXT_prefix_5mm"  onclick="$('#EXT_prefix').val('5mm').trigger('change');"> 5<?php echo xlt('mm{{millimeters}}'); ?> </span>  <br />
                                  <span class="eye_button" id="EXT_prefix_medial" name="EXT_prefix_medial"  onclick="$('#EXT_prefix').val('medial').trigger('change');"><?php echo xlt('med{{medial}}'); ?></span>
                                  <span class="eye_button" id="EXT_prefix_lateral" name="EXT_prefix_lateral"  onclick="$('#EXT_prefix').val('lateral').trigger('change');"><?php echo xlt('lat{{lateral}}'); ?></span>
                                  <span class="eye_button" id="EXT_prefix_superior" name="EXT_prefix_superior"  onclick="$('#EXT_prefix').val('superior').trigger('change');"><?php echo xlt('sup{{superior}}'); ?></span>
                                  <span class="eye_button" id="EXT_prefix_inferior" name="EXT_prefix_inferior"  onclick="$('#EXT_prefix').val('inferior').trigger('change');"><?php echo xlt('inf{{inferior}}'); ?></span>
                                  <span class="eye_button" id="EXT_prefix_anterior" name="EXT_prefix_anterior"  onclick="$('#EXT_prefix').val('anterior').trigger('change');"><?php echo xlt('ant{{anterior}}'); ?></span>  <br />
                                  <span class="eye_button" id="EXT_prefix_mid" name="EXT_prefix_mid"  onclick="$('#EXT_prefix').val('mid').trigger('change');"><?php echo xlt('mid{{middle}}'); ?></span>  <br />
                                  <span class="eye_button" id="EXT_prefix_posterior" name="EXT_prefix_posterior"  onclick="$('#EXT_prefix').val('posterior').trigger('change');"><?php echo xlt('post{{posterior}}'); ?></span>  <br />
                                  <span class="eye_button" id="EXT_prefix_deep" name="EXT_prefix_deep"  onclick="$('#EXT_prefix').val('deep').trigger('change');"><?php echo xlt('deep'); ?></span>
                                  <br />
                                  <br />
                                  <span class="eye_button" id="EXT_prefix_clear" name="EXT_prefix_clear"
                                  title="<?php echo xla('This will clear the data from all External Exam fields'); ?>"
                                  onclick="$('#EXT_prefix').val('clear').trigger('change');"><?php echo xlt('clear'); ?></span>
                              </div>

                              <div id="EXT_QP_block1" name="EXT_QP_block1" class="QP_block borderShadow text_clinical" >

                                <?php
                                echo $QP_ANTSEG = display_QP("EXT", $provider_id); ?>
                              </div>
                          </div>
                      </div>
                </div>
                <!-- end External Exam -->

                <!-- start Anterior Segment -->
                <div id="ANTSEG_1" class="clear_both">
                  <div id="ANTSEG_left" name="ANTSEG_left" class="exam_section_left borderShadow">
                    <span class="anchor" id="ANTSEG_anchor"></span>
                    <div class="TEXT_class" id="ANTSEG_left_text">
                      <span class="closeButton_2 fa fa-paint-brush" title="<?php echo xla('Open/Close the Anterior Segment drawing panel'); ?>" id="BUTTON_DRAW_ANTSEG" name="BUTTON_DRAW_ANTSEG"></span>
                      <i class="closeButton_3 fa fa-database"title="<?php echo xla('Open/Close the Anterior Segment Exam Quick Picks panel'); ?>" id="BUTTON_QP_ANTSEG" name="BUTTON_QP_ANTSEG"></i>
                      <i class="closeButton_4 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and display Shorthand Codes"); ?>"></i>
                        <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Open/Close Ant Seg panels'); ?>" id="BUTTON_TAB_ANTSEG" name="BUTTON_TAB_ANTSEG"></i>
                        <b><?php echo xlt('Anterior Segment'); ?>:</b><div class="kb kb_left" title="<?php echo xla("Anterior Segment Default Values"); ?>"><?php echo text('DAS'); ?></div><br />
                      <div id="ANTSEG_left_1" class="text_clinical">
                        <table>
                            <?php
                            [$imaging, $episode] = display($pid, $encounter, "ANTSEG");
                            echo $episode;
                            ?>
                        </table>
                        <table  cellspacing="0" cellpadding="0">
                          <tr>
                              <td></td><td><?php echo xlt('R{{right}}'); ?></td><td><?php echo xlt('L{{left}}'); ?></td>
                          </tr>
                          <tr>
                              <td class="right" title="<?php echo xla('Gonioscopy'); ?>">
                                <div class="kb kb_left"><?php echo 'G'; ?></div>
                                <?php echo xlt('Gonio{{Gonioscopy abbreviation}}'); ?>
                              </td>
                              <td><input type="text" name="ODGONIO" id="ODGONIO" value="<?php echo attr($ODGONIO); ?>"></td>
                              <td><input type="text" name="OSGONIO" id="OSGONIO" value="<?php echo attr($OSGONIO); ?>"></td>
                          </tr>
                          <tr>
                              <td class="right" title="<?php echo xla('Pachymetry: Central Corneal Thickness'); ?>">
                                <div class="kb kb_left"><?php echo 'PACH'; ?></div>
                                <?php echo xlt('Pachy{{Pachymetry}}'); ?>
                              </td>
                              <td><input type="text" name="ODKTHICKNESS" id="ODKTHICKNESS" value="<?php echo attr($ODKTHICKNESS); ?>">
                              </td>
                              <td><input type="text" name="OSKTHICKNESS" id="OSKTHICKNESS" value="<?php echo attr($OSKTHICKNESS); ?>">
                              </td>
                          </tr>
                          <tr>
                              <td class="right" title="<?php echo xla('Schirmers I (w/o anesthesia)'); ?>">
                                <div class="kb kb_left"><?php echo 'SCH1'; ?></div>
                                <?php echo xlt('Schirmers I'); ?> </td>
                              <td><input type="text" name="ODSCHIRMER1" id="ODSCHIRMER1" value="<?php echo attr($ODSCHIRMER1); ?>">
                                </td>
                              <td><input type="text" name="OSSCHIRMER1" id="OSSCHIRMER1" value="<?php echo attr($OSSCHIRMER1); ?>">
                                </td>
                          </tr>
                           <tr>
                              <td class="right" title="<?php echo xla('Schirmers II (w/ anesthesia)'); ?>">
                                <div class="kb kb_left"><?php echo 'SCH2'; ?></div>
                                <?php echo xlt('Schirmers II'); ?> </td>
                              <td><input type="text" name="ODSCHIRMER2" id="ODSCHIRMER2" value="<?php echo attr($ODSCHIRMER2); ?>">
                              </td>
                              <td><input type="text" name="OSSCHIRMER2" id="OSSCHIRMER2" value="<?php echo attr($OSSCHIRMER2); ?>">
                              </td>
                          </tr>
                          <tr>
                              <td class="right" title="<?php echo xla('Tear Break Up Time'); ?>">
                                <div class="kb kb_left"><?php echo 'TBUT'; ?></div>
                                <?php echo xlt('TBUT{{tear breakup time}}'); ?> </td>
                              <td><input type="text" name="ODTBUT" id="ODTBUT" value="<?php echo attr($ODTBUT); ?>"></td>
                              <td><input type="text" name="OSTBUT" id="OSTBUT" value="<?php echo attr($OSTBUT); ?>"></td>
                          </tr>
                          <tr>
                            <td colspan="3" rowspan="4" id="dil_box" nowrap="">
                              <span id="dil_listbox_title"><?php echo xlt('Dilation'); ?>:</span>
                              <a href="JavaScript:void(0);" class="dil-list-editor"
                                 title="<?php echo xla('Edit the practice dilation medication list'); ?>"
                                 onclick="return eyeMagOpenDilationEditor();">
                                  <i class="fa fa-pencil-alt fa-fw"></i>
                              </a>

                                <input type="text" class="float-right" title="<?php echo xla('Dilation Time'); ?>" id="DIL_MEDS" name="DIL_MEDS" value="<?php
                                if ($DIL_MEDS) {
                                    echo attr($DIL_MEDS); }
                                ?>" placeholder="Time"/>
                                <br />
                              <table id="dil_listbox">
                                <?php foreach (array_chunk(eye_mag_dilation_med_options(), 2) as $dilationRow) { ?>
                                <tr>
                                    <?php foreach ($dilationRow as $dilationOption) {
                                        $dilationField = $dilationOption['field'];
                                        $dilationCurrent = trim(EyeFormData::text(${$dilationField} ?? ''));
                                        $dilationChecked = !in_array($dilationCurrent, ['', '0', 'off'], true);
                                        $dilationTitle = $dilationOption['title'];
                                        $dilationValue = $dilationOption['stored_value'];
                                      // Preserve the strength recorded on historical exams when saving.
                                        if ($dilationField === 'TROPICAMIDE' && $dilationCurrent === 'Tropicamide 2.5%') {
                                            $dilationValue = $dilationCurrent;
                                            $dilationTitle = xl('Tropic 2.5%');
                                        }
                                        $dilationLabel = mb_strimwidth($dilationTitle, 0, 15, '…', 'UTF-8');
                                        $dilationId = 'DIL_' . $dilationField;
                                        ?>
                                  <td>
                                      <input type="checkbox" class="dil_drug" id="<?php echo attr($dilationId); ?>"
                                             name="<?php echo attr($dilationField); ?>"
                                             value="<?php echo attr($dilationValue); ?>"
                                             <?php echo $dilationChecked ? "checked='checked'" : ''; ?>>
                                      <label for="<?php echo attr($dilationId); ?>" class="input-helper input-helper--checkbox dil_drug_label"
                                             title="<?php echo attr($dilationTitle); ?>"><?php echo text($dilationLabel); ?></label>
                                  </td>
                                  <?php } ?>
                                    <?php if (count($dilationRow) === 1) {
                                        ?><td></td><?php } ?>
                                </tr>
                                <?php } ?>
                              </table>
                            </td>
                          </tr>
                        </table>
                      </div>

                        <?php (($ANTSEG_VIEW ?? null) == '1') ? ($display_ANTSEG_view = "wide_textarea") : ($display_ANTSEG_view = "narrow_textarea");?>
                        <?php ($display_ANTSEG_view == "wide_textarea") ? ($marker = "fa-minus-square") : ($marker = "fa-plus-square");?>
                      <div id="ANTSEG_text_list" name="ANTSEG_text_list" class="borderShadow <?php echo attr($display_ANTSEG_view); ?>" >
                              <span class="top_right far <?php echo attr($marker); ?>" name="ANTSEG_text_view" id="ANTSEG_text_view"></span>
                              <table cellspacing="0" cellpadding="0">
                                  <tr>
                                      <th>
                                          <i class="float-left fas fa-times copier" id="clear_ANTSEG_OD" title="<?php echo xla('Clear OD{{right eye}} values'); ?>"></i>
                                          <i class="fas fa-angle-double-down copier" id="ANTSEG_defaults_OD" title="<?php echo xla('Enter default values for OD{{right eye}}');?>"></i>
                                          <?php echo xlt('OD{{right eye}}'); ?>
                                          <i class="float-right fas fa-arrow-right copier" id="ANTSEG_OD_OS" title="<?php echo xla('Copy OD{{right eye}} values to') . " " . xla('OS{{left eye}}');?>"></i>
                                      </th>
                                      <th></th>
                                      <th>
                                          <i class="float-left fas fa-arrow-left copier" id="ANTSEG_OS_OD" title="<?php echo xla('Copy OS{{left eye}} values to') . " " . xla('OD{{right eye}}');?>"></i>
                                          <i class="fas fa-angle-double-down copier" id="ANTSEG_defaults_OS" title="<?php echo xla('Enter defaults values for OS{{left eye}}');?>"></i>
                                          <?php echo xlt('OS{{left eye}}'); ?>
                                          <i class="delButton_2 fas fa-times copier" id="clear_ANTSEG_OS" title="<?php echo xla('Delete OS{{left eye}} values'); ?>"></i>
                                      </th>
                                  </tr>
                                  <tr>
                                      <td>
                                        <textarea name="ODCONJ" id="ODCONJ" class="right ANTSEG"><?php echo text($ODCONJ); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODCONJ_OSCONJ"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSCONJ_ODCONJ"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Conj{{Conjunctiva}}'); ?> / <?php echo xlt('Sclera'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RC{{right conjunctiva}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LC{{left conjunctiva}}'); ?></div></td>
                                      <td><textarea name="OSCONJ" id="OSCONJ" class="left ANTSEG"><?php echo text($OSCONJ); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODCORNEA" id="ODCORNEA" class="right ANTSEG"><?php echo text($ODCORNEA); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODCORNEA_OSCORNEA"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSCORNEA_ODCORNEA"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Cornea'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RK{{right cornea}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LK{{left cornea}}'); ?></div>
                                      </td>
                                      <td><textarea name="OSCORNEA" id="OSCORNEA" class="left ANTSEG"><?php echo text($OSCORNEA); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODAC" id="ODAC" class="right ANTSEG"><?php echo text($ODAC); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODAC_OSAC"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSAC_ODAC"></i>
                                              </div>
                                          </div><div class="ident"><?php echo xlt('A/C{{anterior chamber}}'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RAC{{right anterior chamber}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LAC{{left anterior chamber}}'); ?></div>
                                      </td>
                                      <td><textarea name="OSAC" id="OSAC" class="left ANTSEG"><?php echo text($OSAC); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODLENS" id="ODLENS" class="right ANTSEG"><?php echo text($ODLENS); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODLENS_OSLENS"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSLENS_ODLENS"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Lens'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RL{{right lens}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LL{{left lens}}'); ?></div>
                                      </td>
                                      <td><textarea name="OSLENS" id="OSLENS" class="left ANTSEG"><?php echo text($OSLENS); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODIRIS" id="ODIRIS" class="right ANTSEG"><?php echo text($ODIRIS); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODIRIS_OSIRIS"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSIRIS_ODIRIS"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Iris'); ?></div>
                                            <div class="kb kb_left"><?php echo xlt('RI{{right iris}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LI{{left iris}}'); ?></div>
                                      </td>
                                      <td><textarea name="OSIRIS" id="OSIRIS" class="left ANTSEG"><?php echo text($OSIRIS); ?></textarea></td>
                                  </tr>
                              </table>
                      </div>  <br />
                      <div class="QP_lengthen" id="ANTSEG_COMMENTS_DIV">
                        <b><?php echo xlt('Comments'); ?>:</b><div class="kb kb_left"><?php echo xlt('ACOM{{Anterior Segment}}'); ?> </div><br />
                          <textarea id="ANTSEG_COMMENTS" name="ANTSEG_COMMENTS"><?php echo text($ANTSEG_COMMENTS); ?></textarea>
                      </div>
                    </div>
                  </div>
                  <div id="ANTSEG_right" name=="ANTSEG_right" class="exam_section_right borderShadow text_clinical ">
                      <div id="PRIORS_ANTSEG_left_text" name="PRIORS_ANTSEG_left_text" class="PRIORS_class PRIORS">
                                      <i class="fa fa-spinner fa-spin"></i>
                      </div>
                        <?php display_draw_section("ANTSEG", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                      <div id="QP_ANTSEG" name="QP_ANTSEG" class="QP_class">
                          <input type="hidden" id="ANTSEG_prefix" name="ANTSEG_prefix" value="">
                          <div class="qp10">
                              <span  class="eye_button eye_button_selected" id="ANTSEG_prefix_off" name="ANTSEG_prefix_off"  onclick="$('#ANTSEG_prefix').val('off').trigger('change');"><?php echo xlt('Off'); ?> </span>
                              <span  class="eye_button" id="ANTSEG_defaults" name="ANTSEG_defaults"><?php echo xlt('Defaults'); ?></span>
                              <span  class="eye_button" id="ANTSEG_prefix_no" name="ANTSEG_prefix_no" onclick="$('#ANTSEG_prefix').val('no').trigger('change');"> <?php echo xlt('no'); ?> </span>
                              <span  class="eye_button" id="ANTSEG_prefix_trace" name="ANTSEG_prefix_trace"  onclick="$('#ANTSEG_prefix').val('trace').trigger('change');"> <?php echo xlt('tr'); ?> </span>
                              <span  class="eye_button" id="ANTSEG_prefix_1" name="ANTSEG_prefix_1"  onclick="$('#ANTSEG_prefix').val('+1').trigger('change');"> <?php echo xlt('+1'); ?> </span>
                              <span  class="eye_button" id="ANTSEG_prefix_2" name="ANTSEG_prefix_2"  onclick="$('#ANTSEG_prefix').val('+2').trigger('change');"> <?php echo xlt('+2'); ?> </span>
                              <span  class="eye_button" id="ANTSEG_prefix_3" name="ANTSEG_prefix_3"  onclick="$('#ANTSEG_prefix').val('+3').trigger('change');"> <?php echo xlt('+3'); ?> </span>
                                <?php echo $selector = priors_select("ANTSEG", $id, $id, $pid); ?>
                          </div>
                          <div name="QP_11">
                              <span  class="eye_button" id="ANTSEG_prefix_1mm" name="ANTSEG_prefix_1mm"  onclick="$('#ANTSEG_prefix').val('1mm').trigger('change');"> <?php echo xlt('1mm'); ?> </span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_2mm" name="ANTSEG_prefix_2mm"  onclick="$('#ANTSEG_prefix').val('2mm').trigger('change');"> <?php echo xlt('2mm'); ?> </span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_3mm" name="ANTSEG_prefix_3mm"  onclick="$('#ANTSEG_prefix').val('3mm').trigger('change');"> <?php echo xlt('3mm'); ?> </span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_4mm" name="ANTSEG_prefix_4mm"  onclick="$('#ANTSEG_prefix').val('4mm').trigger('change');"> <?php echo xlt('4mm'); ?> </span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_5mm" name="ANTSEG_prefix_5mm"  onclick="$('#ANTSEG_prefix').val('5mm').trigger('change');"> <?php echo xlt('5mm'); ?> </span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_medial" name="ANTSEG_prefix_medial"  onclick="$('#ANTSEG_prefix').val('medial').trigger('change');"><?php echo xlt('med{{medial}}'); ?></span>
                              <span  class="eye_button" id="ANTSEG_prefix_lateral" name="ANTSEG_prefix_lateral"  onclick="$('#ANTSEG_prefix').val('lateral').trigger('change');"><?php echo xlt('lat{{lateral}}'); ?></span>
                              <span  class="eye_button" id="ANTSEG_prefix_superior" name="ANTSEG_prefix_superior"  onclick="$('#ANTSEG_prefix').val('superior').trigger('change');"><?php echo xlt('sup{{superior}}'); ?></span>
                              <span  class="eye_button" id="ANTSEG_prefix_inferior" name="ANTSEG_prefix_inferior"  onclick="$('#ANTSEG_prefix').val('inferior').trigger('change');"><?php echo xlt('inf{{inferior}}'); ?></span>
                              <span  class="eye_button" id="ANTSEG_prefix_anterior" name="ANTSEG_prefix_anterior"  onclick="$('#ANTSEG_prefix').val('anterior').trigger('change');"><?php echo xlt('ant{{anterior}}'); ?></span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_mid" name="ANTSEG_prefix_mid"  onclick="$('#ANTSEG_prefix').val('mid').trigger('change');"><?php echo xlt('mid'); ?></span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_posterior" name="ANTSEG_prefix_posterior"  onclick="$('#ANTSEG_prefix').val('posterior').trigger('change');"><?php echo xlt('post{{posterior}}'); ?></span>  <br />
                              <span  class="eye_button" id="ANTSEG_prefix_deep" name="ANTSEG_prefix_deep"  onclick="$('#ANTSEG_prefix').val('deep').trigger('change');"><?php echo xlt('deep'); ?></span>
                              <br />
                              <br />
                              <span class="eye_button" id="ANTSEG_prefix_clear" name="ANTSEG_prefix_clear" title="<?php echo xla('This will clear the data from all Anterior Segment Exam fields'); ?>" onclick="$('#ANTSEG_prefix').val('clear').trigger('change');"><?php echo xlt('clear'); ?></span>

                          </div>
                          <div class="QP_block borderShadow text_clinical " >
                            <?php echo $QP_ANTSEG = display_QP("ANTSEG", $provider_id); ?>
                          </div>
                          <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_ANTSEG" name="BUTTON_TEXTD_ANTSEG"></span>
                      </div>
                  </div>
                </div>
                <!-- end Ant Seg -->

                <!-- start RETINA -->
                <div id="RETINA_1" class="clear_both" >
                  <div id="RETINA_left" name="RETINA_left" class="exam_section_left borderShadow">
                    <span class="anchor" id="RETINA_anchor"></span>
                    <div class="TEXT_class" id="RETINA_left_text" name="RETINA_left_text">
                        <span class="closeButton_2 fa fa-paint-brush" title="<?php echo xla('Open/Close the Retina drawing panel'); ?>" id="BUTTON_DRAW_RETINA" name="BUTTON_DRAW_RETINA"></span>
                        <i class="closeButton_3 fa fa-database"title="<?php echo xla('Open/Close the Retinal Exam Quick Picks panel'); ?>" id="BUTTON_QP_RETINA" name="BUTTON_QP_RETINA"></i>
                        <i class="closeButton_4 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and display Shorthand Codes"); ?>"></i>
                        <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Open/Close Post Seg panels'); ?>" id="BUTTON_TAB_RETINA" name="BUTTON_TAB_RETINA"></i>
                        <span class="bold"><?php echo xlt('Retina'); ?>:</b>
                            <div class="kb kb_left" title="<?php echo xla("Retina Default Values"); ?>"><?php echo text('DRET'); ?></div>&nbsp;
                        </span>
                        <span class="TEXT_class">
                            <input type="checkbox" id="DIL_RISKS" name="DIL_RISKS" value="on" <?php
                            if ($DIL_RISKS == 'on') {
                                echo "checked='checked'";
                            } ?>>
                            <label for="DIL_RISKS" class="input-helper input-helper--checkbox"><?php echo xlt('Dilation orders/risks reviewed'); ?></label>
                        </span>

                        <br />
                        <div id="RETINA_left_1" class="text_clinical">
                            <table>
                                <?php
                                    [$imaging, $episode] = display($pid, $encounter, "POSTSEG");
                                    echo $episode;
                                ?>
                            </table>
                            <table>
                                <tr class="bold">
                                    <td></td>
                                    <td><?php echo xlt('OD{{right eye}}'); ?> </td><td><?php echo xlt('OS{{left eye}}'); ?> </td>
                                </tr>
                                <tr>

                                    <td class="bold right">
                                        <div class="kb kb_left"><?php echo 'CUP'; ?></div>
                                        <?php echo xlt('C/D Ratio{{cup to disc ration}}'); ?>:</td>
                                    <td>
                                        <input type="text" class="RETINA" name="ODCUP" size="4" id="ODCUP" value="<?php echo attr($ODCUP); ?>">
                                    </td>
                                    <td>
                                        <input type="text" class="RETINA" name="OSCUP" size="4" id="OSCUP" value="<?php echo attr($OSCUP); ?>">
                                    </td>
                                </tr>

                                <tr>
                                    <td class="bold right">
                                        <div class="kb kb_left"><?php echo 'CMT'; ?></div>
                                        <?php echo xlt('CMT{{Central Macular Thickness}}'); ?>:</td>
                                    <td>
                                        <input class="RETINA" type="text" name="ODCMT" size="4" id="ODCMT" value="<?php echo attr($ODCMT); ?>">
                                    </td>
                                    <td>
                                        <input class="RETINA" type="text" name="OSCMT" size="4" id="OSCMT" value="<?php echo attr($OSCMT); ?>">
                                    </td>
                                </tr>
                            </table>
                            <br />
                            <table>
                                <?php
                                    [$imaging, $episode] = display($pid, $encounter, "NEURO");
                                    echo $episode;
                                ?>
                            </table>
                            <table>
                                <tr>
                                    <td>
                                        <span class="ui-button ui-corner-all" id="BUTTON_DRAW_SDRETINA" name="BUTTON_DRAW_SDRETINA"><?php echo xlt('Large Drawing'); ?></span>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <?php (($RETINA_VIEW ?? null) == 1) ? ($display_RETINA_view = "wide_textarea") : ($display_RETINA_view = "narrow_textarea");?>
                        <?php ($display_RETINA_view == "wide_textarea") ? ($marker = "fa-minus-square") : ($marker = "fa-plus-square");?>
                      <div>
                        <div id="RETINA_text_list" name="RETINA_text_list" class="borderShadow  <?php echo attr($display_RETINA_view); ?>">
                              <span class="top_right far <?php echo attr($marker); ?>" name="RETINA_text_view" id="RETINA_text_view"></span>
                              <table cellspacing="0" cellpadding="0">
                                  <tr>
                                      <th>
                                          <i class="float-left fas fa-times copier" id="clear_RETINA_OD" title="<?php echo xla('Clear OD{{right eye}} values'); ?>"></i>
                                          <i class="fas fa-angle-double-down copier" id="RETINA_defaults_OD" title="<?php echo xla('Enter default values for OD{{right eye}}');?>"></i>
                                          <?php echo xlt('OD{{right eye}}'); ?>
                                          <i class="float-right fas fa-arrow-right copier" id="RETINA_OD_OS" title="<?php echo xla('Copy OD{{right eye}} values to') . " " . xla('OS{{left eye}}');?>"></i>
                                      </th>
                                      <th></th>
                                      <th>
                                          <i class="float-left fas fa-arrow-left copier" id="RETINA_OS_OD" title="<?php echo xla('Copy OS{{left eye}} values to') . " " . xla('OD{{right eye}}');?>"></i>
                                          <i class="fas fa-angle-double-down copier" id="RETINA_defaults_OS" title="<?php echo xla('Enter defaults values for OS{{left eye}}');?>"></i>
                                          <?php echo xlt('OS{{left eye}}'); ?>
                                          <i class="delButton_2 fas fa-times copier" id="clear_RETINA_OS" title="<?php echo xla('Delete OS{{left eye}} values'); ?>"></i>
                                      </th>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODDISC" id="ODDISC"  class="RETINA right"><?php echo text($ODDISC); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODDISC_OSDISC"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSDISC_ODDISC"></i>
                                              </div>
                                          </div>

                                          <div class="ident"><?php echo xlt('Disc'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RD{{right disc}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LD{{left disc}}'); ?></div></td>
                                      <td><textarea name="OSDISC" id="OSDISC" class="left RETINA"><?php echo text($OSDISC); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODMACULA" id="ODMACULA" class="RETINA right"><?php echo text($ODMACULA); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODMACULA_OSMACULA"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSMACULA_ODMACULA"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Macula'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RMAC{{right macula}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LMAC{{left macula}}'); ?></div>
                                      </td>
                                      <td><textarea name="OSMACULA" id="OSMACULA" class="left RETINA"><?php echo text($OSMACULA); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODVESSELS" id="ODVESSELS" class="RETINA right"><?php echo text($ODVESSELS); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODVESSELS_OSVESSELS"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSVESSELS_ODVESSELS"></i>
                                              </div>
                                          </div>

                                          <div class="ident"><?php echo xlt('Vessels'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RV{{right vessels}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LV{{left vessels}}'); ?></div></td>
                                      <td><textarea name="OSVESSELS" id="OSVESSELS" class="left RETINA"><?php echo text($OSVESSELS); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODVITREOUS" id="ODVITREOUS" class="RETINA right"><?php echo text($ODVITREOUS); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODVITREOUS_OSVITREOUS"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSVITREOUS_ODVITREOUS"></i>
                                              </div>
                                          </div>

                                          <div class="ident"><?php echo xlt('Vitreous'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RVIT{{right vitreous}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LVIT{{left vitreous}}'); ?></div></td>
                                      <td><textarea name="OSVITREOUS" id="OSVITREOUS" class="left RETINA"><?php echo text($OSVITREOUS); ?></textarea></td>
                                  </tr>
                                  <tr>
                                      <td><textarea name="ODPERIPH" id="ODPERIPH" class="RETINA right"><?php echo text($ODPERIPH); ?></textarea></td>
                                      <td>
                                          <div class="overlay">
                                              <div class="cpf_left copier"><i class="fa fa-arrow-left" id="cpf_ODPERIPH_OSPERIPH"></i>
                                              </div>
                                              <div class="cpf_right copier"><i class="fa fa-arrow-right" id="cpf_OSPERIPH_ODPERIPH"></i>
                                              </div>
                                          </div>
                                          <div class="ident"><?php echo xlt('Periph{{peripheral retina}}'); ?></div>
                                          <div class="kb kb_left"><?php echo xlt('RP{{right peripheral retina}}'); ?></div>
                                          <div class="kb kb_right"><?php echo xlt('LP{{left peripheral retina}}'); ?></div>
                                      </td>
                                      <td><textarea name="OSPERIPH" id="OSPERIPH" class="left RETINA"><?php echo text($OSPERIPH); ?></textarea></td>
                                  </tr>
                              </table>
                        </div>
                      </div>
                      <div class="QP_lengthen" id="RETINA_COMMENTS_DIV">
                          <b><?php echo xlt('Comments'); ?>:</b><div class="kb kb_left"><?php echo xlt('RCOM{{right comments}}'); ?></div><br />
                          <textarea id="RETINA_COMMENTS" class="RETINA" name="RETINA_COMMENTS"><?php echo text($RETINA_COMMENTS); ?></textarea>
                      </div>
                    </div>
                  </div>

                  <div id="RETINA_right" name="RETINA_right" class="exam_section_right borderShadow text_clinical">
                    <div id="PRIORS_RETINA_left_text"
                         name="PRIORS_RETINA_left_text"
                         class="PRIORS_class PRIORS"><i class="fa fa-spinner fa-spin"></i>
                    </div>
                    <?php display_draw_section("RETINA", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                    <div id="QP_RETINA" name="QP_RETINA" class="QP_class">
                      <input type="hidden" id="RETINA_prefix" name="RETINA_prefix" value="" />
                      <div class="qp10">
                           <span  class="eye_button  eye_button_selected" id="RETINA_prefix_off" name="RETINA_prefix_off"  onclick="$('#RETINA_prefix').val('').trigger('change');"><?php echo xlt('Off'); ?></span>
                           <span  class="eye_button" id="RETINA_defaults" name="RETINA_defaults"><?php echo xlt('Defaults'); ?></span>
                           <span  class="eye_button" id="RETINA_prefix_no" name="RETINA_prefix_no" onclick="$('#RETINA_prefix').val('no').trigger('change');"> <?php echo xlt('no'); ?> </span>
                           <span  class="eye_button" id="RETINA_prefix_trace" name="RETINA_prefix_trace"  onclick="$('#RETINA_prefix').val('trace').trigger('change');"> <?php echo xlt('tr'); ?> </span>
                           <span  class="eye_button" id="RETINA_prefix_1" name="RETINA_prefix_1"  onclick="$('#RETINA_prefix').val('+1').trigger('change');"> <?php echo xlt('+1'); ?> </span>
                           <span  class="eye_button" id="RETINA_prefix_2" name="RETINA_prefix_2"  onclick="$('#RETINA_prefix').val('+2').trigger('change');"> <?php echo xlt('+2'); ?> </span>
                           <span  class="eye_button" id="RETINA_prefix_3" name="RETINA_prefix_3"  onclick="$('#RETINA_prefix').val('+3').trigger('change');"> <?php echo xlt('+3'); ?> </span>
                            <?php echo $selector = priors_select("RETINA", $id, $id, $pid); ?>
                      </div>
                      <div name="QP_11">
                          <span  class="eye_button" id="RETINA_prefix_1mm" name="RETINA_prefix_1mm"  onclick="$('#RETINA_prefix').val('1mm').trigger('change');"> <?php echo xlt('1mm'); ?> </span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_2mm" name="RETINA_prefix_2mm"  onclick="$('#RETINA_prefix').val('2mm').trigger('change');"> <?php echo xlt('2mm'); ?> </span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_3mm" name="RETINA_prefix_3mm"  onclick="$('#RETINA_prefix').val('3mm').trigger('change');"> <?php echo xlt('3mm'); ?> </span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_4mm" name="RETINA_prefix_4mm"  onclick="$('#RETINA_prefix').val('4mm').trigger('change');"> <?php echo xlt('4mm'); ?> </span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_5mm" name="RETINA_prefix_5mm"  onclick="$('#RETINA_prefix').val('5mm').trigger('change');"> <?php echo xlt('5mm'); ?> </span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_nasal" name="RETINA_prefix_nasal"  onclick="$('#RETINA_prefix').val('nasal').trigger('change');"><?php echo xlt('nasal'); ?></span>
                          <span  class="eye_button" id="RETINA_prefix_temp" name="RETINA_prefix_temp"  onclick="$('#RETINA_prefix').val('temp').trigger('change');"><?php echo xlt('temp{{temporal}}'); ?></span>
                          <span  class="eye_button" id="RETINA_prefix_superior" name="RETINA_prefix_superior"  onclick="$('#RETINA_prefix').val('superior').trigger('change');"><?php echo xlt('sup{{superior}}'); ?></span>
                          <span  class="eye_button" id="RETINA_prefix_inferior" name="RETINA_prefix_inferior"  onclick="$('#RETINA_prefix').val('inferior').trigger('change');"><?php echo xlt('inf{{inferior}}'); ?></span>
                          <span  class="eye_button" id="RETINA_prefix_anterior" name="RETINA_prefix_anterior"  onclick="$('#RETINA_prefix').val('anterior').trigger('change');"><?php echo xlt('ant{{anterior}}'); ?></span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_mid" name="RETINA_prefix_mid"  onclick="$('#RETINA_prefix').val('mid').trigger('change');"><?php echo xlt('mid{{middle}}'); ?></span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_posterior" name="RETINA_prefix_posterior"  onclick="$('#RETINA_prefix').val('posterior').trigger('change');"><?php echo xlt('post{{posterior}}'); ?></span>  <br />
                          <span  class="eye_button" id="RETINA_prefix_deep" name="RETINA_prefix_deep"  onclick="$('#RETINA_prefix').val('deep').trigger('change');"><?php echo xlt('deep'); ?></span>
                          <br />
                          <br />
                          <span class="eye_button" id="RETINA_prefix_clear" name="RETINA_prefix_clear" title="<?php echo xla('This will clear the data from all Retina Exam fields'); ?>" onclick="$('#RETINA_prefix').val('clear').trigger('change');"><?php echo xlt('clear'); ?></span>
                      </div>
                      <div class="QP_block borderShadow text_clinical" >
                        <?php echo $QP_RETINA = display_QP("RETINA", $provider_id); ?>
                      </div>
                      <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_RETINA" name="BUTTON_TEXTD_RETINA" value="1"></span>
                    </div>
                  </div>
                </div>
                <div id="SDRETINA_1" name="SDRETINA_1" class="clear_both size50">
                    <span class="anchor" id="SDRETINA_anchor" name="SDRETINA_anchor"></span>
                    <div id="SDRETINA_right" name="SDRETINA_right" class="borderShadow text_clinical nodisplay">
                          <H2><?php echo xlt('Retinal Drawing'); ?></H2>

                          <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_SDRETINA" name="BUTTON_TEXTD_SDRETINA" value="1"></span>

                          <?php display_draw_section("SDRETINA", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                      </div>
                  </div>

                      <!-- end Retina -->

                <!-- start Neuro -->
                <div id="NEURO_1" class="clear_both">
                  <div id="NEURO_left" class="exam_section_left borderShadow">
                    <span class="anchor" id="NEURO_anchor"></span>
                    <div class="TEXT_class" id="NEURO_left_text" name="NEURO_left_text">
                      <span class="closeButton_2 fa fa-paint-brush" id="BUTTON_DRAW_NEURO" title="<?php echo xla('Open/Close the Neuro drawing panel'); ?>" name="BUTTON_DRAW_NEURO"></span>
                      <i class="closeButton_3 fa fa-database" title="<?php echo xla('Open/Close the Neuro Exam Quick Picks panel'); ?>" id="BUTTON_QP_NEURO" name="BUTTON_QP_NEURO"></i>
                      <i class="closeButton_4 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and display Shorthand Codes"); ?>"></i>
                        <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Open/Close Neuro panels'); ?>" id="BUTTON_TAB_NEURO" name="BUTTON_TAB_NEURO"></i>
                        <b><?php echo xlt('Neuro'); ?>:</b><div class="kb kb_left" title="<?php echo xla("Neuro/Phys Exam Default Values") . " " . xlt('including CVF{{Confrontational Visual Fields}} and Pupils'); ?>"><?php echo text('DNEURO'); ?></div><br />
                      <div id="NEURO_left_1" class="text_clinical">
                        <div id="NEURO_stereopsis" class="borderShadow">
                          <input type="hidden" name="STEREO_FLY" value="">
                          <div class="stereopsis-heading">
                            <span><?php echo xlt('Stereopsis'); ?>:</span>
                            <label class="stereopsis-unable-label" for="STEREO_UNABLE">
                              <?php echo xlt('Unable'); ?>
                              <input type="checkbox" class="neurosens" name="STEREO_FLY" id="STEREO_UNABLE" value="U/A"
                                  <?php echo (($STEREO_FLY ?? '') === 'U/A') ? 'checked' : ''; ?>>
                            </label>
                          </div>
                          <table>
                            <tr class="stereopsis-row">
                              <td class="right"><?php echo xlt('Fly'); ?>:</td>
                              <td class="stereopsis-toggle-cell">
                                <span class="stereopsis-segments">
                                  <input type="radio" class="neurosens" name="STEREO_FLY" id="STEREO_FLY_YES" value="Yes"
                                      <?php echo (($STEREO_FLY ?? '') === 'Yes') ? 'checked' : ''; ?>><label for="STEREO_FLY_YES"><?php echo xlt('Yes'); ?></label>
                                  <input type="radio" class="neurosens" name="STEREO_FLY" id="STEREO_FLY_NO" value="No"
                                      <?php echo (($STEREO_FLY ?? '') === 'No') ? 'checked' : ''; ?>><label for="STEREO_FLY_NO"><?php echo xlt('No'); ?></label>
                                </span>
                              </td>
                            </tr>
                            <tr class="stereopsis-row">
                              <td class="right"><label for="STEREO_ANIMALS"><?php echo xlt('Animals'); ?>:</label></td>
                              <td>
                                <span class="stereopsis-score"><input type="text" inputmode="numeric" maxlength="1"
                                    class="neurosens" name="STEREO_ANIMALS" id="STEREO_ANIMALS"
                                    value="<?php echo attr($STEREO_ANIMALS ?? ''); ?>"><span>/3</span></span>
                              </td>
                              <td class="stereopsis-default-cell"><span title="<?php echo xla('Insert normal value - 3/3'); ?>"
                                  class="fa fa-reply" id="NEURO_STEREO_ANIMALS" name="NEURO_STEREO_ANIMALS"></span></td>
                            </tr>
                            <tr class="stereopsis-row">
                              <td class="right"><label for="STEREO_CIRCLES"><?php echo xlt('Circles'); ?>:</label></td>
                              <td>
                                <span class="stereopsis-score"><input type="text" inputmode="numeric" maxlength="1"
                                    class="neurosens" name="STEREO_CIRCLES" id="STEREO_CIRCLES"
                                    value="<?php echo attr($STEREO_CIRCLES ?? ''); ?>"><span>/9</span></span>
                              </td>
                              <td class="stereopsis-default-cell"><span title="<?php echo xla('Insert normal value - 9/9 and OU fixation'); ?>"
                                  class="fa fa-reply" id="NEURO_STEREO_CIRCLES" name="NEURO_STEREO_CIRCLES"></span></td>
                            </tr>
                            <tr class="stereopsis-row fixation-pref-row">
                              <td colspan="3">
                                <span><?php echo xlt('Fixation Pref'); ?>:</span>
                                <input type="hidden" name="STEREO_FIXATION_PREF" value="">
                                <span class="fixation-pref-options stereopsis-segments">
                                  <?php foreach (['OD', 'OS', 'OU', 'Alt'] as $fixationPref) { ?>
                                    <input type="radio" class="neurosens" name="STEREO_FIXATION_PREF"
                                        id="STEREO_FIXATION_<?php echo attr(strtoupper($fixationPref)); ?>" value="<?php echo attr($fixationPref); ?>"
                                        <?php echo (($STEREO_FIXATION_PREF ?? '') === $fixationPref) ? 'checked' : ''; ?>><label
                                        for="STEREO_FIXATION_<?php echo attr(strtoupper($fixationPref)); ?>"><?php echo text($fixationPref); ?></label>
                                  <?php } ?>
                                </span>
                              </td>
                            </tr>
                            <?php if (trim(EyeFormData::text($STEREOPSIS ?? '')) !== '') { ?>
                            <tr class="stereopsis-legacy-row">
                              <td class="right"><label for="STEREOPSIS"><?php echo xlt('Previous/Other'); ?>:</label></td>
                              <td><input type="text" class="neurosens" name="STEREOPSIS" id="STEREOPSIS"
                                  value="<?php echo attr($STEREOPSIS); ?>"></td>
                            </tr>
                            <?php } else { ?>
                            <tr class="nodisplay">
                              <td colspan="2"><input type="hidden" name="STEREOPSIS" id="STEREOPSIS" value=""></td>
                            </tr>
                            <?php } ?>
                          </table>
                        </div>
                        <div class="borderShadow" id="NEURO_11">
                          <i class="fa fa-th fa-fw closeButton_2" id="Close_ACTMAIN" name="Close_ACTMAIN"></i>
                          <table class="ACT_top">
                            <tr>
                                <td >
                                    <span id="ACTTRIGGER" name="ACTTRIGGER"><?php echo xlt('Alternate Cover Test'); ?>:</span>
                                </td>
                                <td>
                                    <span id="ACTNORMAL_CHECK" name="ACTNORMAL_CHECK">
                                    <label for="ACT" class="input-helper input-helper--checkbox"><?php echo xlt('Ortho{{orthophoric}}'); ?></label>
                                    <input type="checkbox" name="ACT" id="ACT" <?php if ($ACT == 'on' or $ACT == '1') {
                                        echo "checked='checked'";
                                                                               } ?> /></span>
                                </td>
                            </tr>
                            <tr>
                                <td colspan="2">
                                    <div id="ACTMAIN" name="ACTMAIN" class="nodisplay ACT_TEXT">
                                      <table id="ACTTABLE">
                                            <tr>
                                                <td id="ACT_tab_SCDIST" name="ACT_tab_SCDIST" class="ACT_selected"> <?php echo xlt('scDist{{without correction distance}}'); ?> </td>
                                                <td id="ACT_tab_CCDIST" name="ACT_tab_CCDIST" class="ACT_deselected"> <?php echo xlt('ccDist{{with correction distance}}'); ?> </td>
                                                <td id="ACT_tab_SCNEAR" name="ACT_tab_SCNEAR" class="ACT_deselected"> <?php echo xlt('scNear{{without correction near}}'); ?> </td>
                                                <td id="ACT_tab_CCNEAR" name="ACT_tab_CCNEAR" class="ACT_deselected"> <?php echo xlt('ccNear{{with correction at near}}'); ?> </td>
                                            </tr>
                                            <tr>
                                                <td colspan="4"><div id="ACT_SCDIST" name="ACT_SCDIST" class="ACT_box">
                                                    <br />
                                                    <table>
                                                            <tr>
                                                                <td><?php echo xlt('R{{right}}'); ?></td>
                                                                <td style="border-right:1pt solid black;border-bottom:1pt solid black;">
                                                                <textarea id="ACT1SCDIST" name="ACT1SCDIST" class="ACT"><?php echo text($ACT1SCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-top:0pt;">
                                                                <textarea id="ACT2SCDIST"  name="ACT2SCDIST"class="ACT"><?php echo text($ACT2SCDIST); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-bottom:1pt solid black;">
                                                                <textarea id="ACT3SCDIST"  name="ACT3SCDIST" class="ACT"><?php echo text($ACT3SCDIST); ?></textarea></td>
                                                                <td><?php echo xlt('L{{left}}'); ?></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="text-align:middle;"><i class="fa fa-reply rotate-left"></i></td>
                                                                <td style="border:1pt solid black;border-left:0pt;">
                                                                <textarea id="ACT4SCDIST" name="ACT4SCDIST" class="ACT"><?php echo text($ACT4SCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;">
                                                                <textarea id="ACT5SCDIST"  class="neurosens2 ACT" name="ACT5SCDIST"><?php echo text($ACT5SCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-right:0pt;">
                                                                <textarea id="ACT6SCDIST" name="ACT6SCDIST" class="ACT"><?php echo text($ACT6SCDIST); ?></textarea></td>
                                                                <td><i class="fa fa-reply flip-left"></i></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="border:0; border-top:2pt solid black;border-right:2pt solid black;text-align:right;">
                                                                    <textarea id="ACT10SCDIST" name="ACT10SCDIST" class="ACT"><?php echo text($ACT10SCDIST); ?></textarea></td>
                                                                <td style="border-right:1pt solid black;border-top:1pt solid black;text-align:right;">
                                                                    <textarea id="ACT7SCDIST" name="ACT7SCDIST" class="ACT"><?php echo text($ACT7SCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-bottom:0pt;text-align:center;">
                                                                    <textarea id="ACT8SCDIST" name="ACT8SCDIST" class="ACT"><?php echo text($ACT8SCDIST); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-top:1pt solid black;text-align:left;">
                                                                    <textarea id="ACT9SCDIST" name="ACT9SCDIST" class="ACT"><?php echo text($ACT9SCDIST); ?></textarea></td>
                                                                <td style="border:0; border-top:2pt solid black;border-left:2pt solid black;text-align:left;vertical-align:middle;">
                                                                    <textarea id="ACT11SCDIST" name="ACT11SCDIST" class="ACT"><?php echo text($ACT11SCDIST); ?></textarea>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                        <br />
                                                    </div>
                                                    <div id="ACT_CCDIST" name="ACT_CCDIST" class="nodisplay ACT_box">
                                                        <br />
                                                        <table>
                                                           <tr>
                                                                <td style="text-align:center;"><?php echo xlt('R{{right}}'); ?></td>
                                                                <td style="border-right:1pt solid black;border-bottom:1pt solid black;text-align:right;">
                                                                <textarea id="ACT1CCDIST" name="ACT1CCDIST" class="ACT"><?php echo text($ACT1CCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-top:0pt;text-align:center;">
                                                                <textarea id="ACT2CCDIST"  name="ACT2CCDIST"class="ACT"><?php echo text($ACT2CCDIST); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-bottom:1pt solid black;text-align:left;">
                                                                <textarea id="ACT3CCDIST"  name="ACT3CCDIST" class="ACT"><?php echo text($ACT3CCDIST); ?></textarea></td>
                                                                <td style="text-align:center;"><?php echo xlt('L{{left}}'); ?></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="text-align:middle;"><i class="fa fa-reply rotate-left"></i></td>
                                                                <td style="border:1pt solid black;border-left:0pt;text-align:right;">
                                                                <textarea id="ACT4CCDIST" name="ACT4CCDIST" class="ACT"><?php echo text($ACT4CCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;text-align:center;">
                                                                <textarea id="ACT5CCDIST" name="ACT5CCDIST" class="neurosens2 ACT"><?php echo text($ACT5CCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-right:0pt;text-align:left;">
                                                                <textarea id="ACT6CCDIST" name="ACT6CCDIST" class="ACT"><?php echo text($ACT6CCDIST); ?></textarea></td>
                                                                <td><i class="fa fa-reply flip-left"></i></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="border:0; border-top:2pt solid black;border-right:2pt solid black;text-align:right;">
                                                                    <textarea id="ACT10CCDIST" name="ACT10CCDIST" class="ACT"><?php echo text($ACT10CCDIST); ?></textarea></td>
                                                                <td style="border-right:1pt solid black;border-top:1pt solid black;text-align:right;">
                                                                    <textarea id="ACT7CCDIST" name="ACT7CCDIST" class="ACT"><?php echo text($ACT7CCDIST); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-bottom:0pt;text-align:center;">
                                                                    <textarea id="ACT8CCDIST" name="ACT8CCDIST" class="ACT"><?php echo text($ACT8CCDIST); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-top:1pt solid black;text-align:left;">
                                                                    <textarea id="ACT9CCDIST" name="ACT9CCDIST" class="ACT"><?php echo text($ACT9CCDIST); ?></textarea></td>
                                                                <td style="border:0; border-top:2pt solid black;border-left:2pt solid black;text-align:left;vertical-align:middle;">
                                                                    <textarea id="ACT11CCDIST" name="ACT11CCDIST" class="ACT"><?php echo text($ACT11CCDIST); ?></textarea>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                        <br />
                                                    </div>
                                                    <div id="ACT_SCNEAR" name="ACT_SCNEAR" class="nodisplay ACT_box">
                                                        <br />
                                                        <table>
                                                            <tr>
                                                                <td style="text-align:center;"><?php echo xlt('R{{right}}'); ?></td>
                                                                <td style="border-right:1pt solid black;border-bottom:1pt solid black;text-align:right;">
                                                                <textarea id="ACT1SCNEAR" name="ACT1SCNEAR" class="ACT"><?php echo text($ACT1SCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-top:0pt;text-align:center;">
                                                                <textarea id="ACT2SCNEAR"  name="ACT2SCNEAR"class="ACT"><?php echo text($ACT2SCNEAR); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-bottom:1pt solid black;text-align:left;">
                                                                <textarea id="ACT3SCNEAR"  name="ACT3SCNEAR" class="ACT"><?php echo text($ACT3SCNEAR); ?></textarea></td>
                                                                <td style="text-align:center;"><?php echo xlt('L{{left}}'); ?></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="text-align:middle;"><i class="fa fa-reply rotate-left"></i></td>
                                                                <td style="border:1pt solid black;border-left:0pt;text-align:right;">
                                                                <textarea id="ACT4SCNEAR" name="ACT4SCNEAR" class="ACT"><?php echo text($ACT4SCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;text-align:center;">
                                                                <textarea id="ACT5SCNEAR" name="ACT5SCNEAR" class="neurosens2 ACT"><?php echo text($ACT5SCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-right:0pt;text-align:left;">
                                                                <textarea id="ACT6SCNEAR" name="ACT6SCNEAR" class="ACT"><?php echo text($ACT6SCNEAR); ?></textarea></td>
                                                                <td><i class="fa fa-reply flip-left"></i></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="border:0; border-top:2pt solid black;border-right:2pt solid black;text-align:right;">
                                                                    <textarea id="ACT10SCNEAR" name="ACT10SCNEAR" class="ACT"><?php echo text($ACT10SCNEAR); ?></textarea></td>
                                                                <td style="border-right:1pt solid black;border-top:1pt solid black;text-align:right;">
                                                                    <textarea id="ACT7SCNEAR" name="ACT7SCNEAR" class="ACT"><?php echo text($ACT7SCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-bottom:0pt;text-align:center;">
                                                                    <textarea id="ACT8SCNEAR" name="ACT8SCNEAR" class="ACT"><?php echo text($ACT8SCNEAR); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-top:1pt solid black;text-align:left;">
                                                                    <textarea id="ACT9SCNEAR" name="ACT9SCNEAR" class="ACT"><?php echo text($ACT9SCNEAR); ?></textarea></td>
                                                                <td style="border:0; border-top:2pt solid black;border-left:2pt solid black;text-align:left;vertical-align:middle;">
                                                                    <textarea id="ACT11SCNEAR" name="ACT11SCNEAR" class="ACT"><?php echo text($ACT11SCNEAR); ?></textarea>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                        <br />
                                                    </div>
                                                    <div id="ACT_CCNEAR" name="ACT_CCNEAR" class="nodisplay ACT_box">
                                                        <br />
                                                        <table>
                                                            <tr>
                                                                <td style="text-align:center;"><?php echo xlt('R{{right}}'); ?></td>
                                                                <td style="border-right:1pt solid black;border-bottom:1pt solid black;text-align:right;">
                                                                <textarea id="ACT1CCNEAR" name="ACT1CCNEAR" class="ACT"><?php echo text($ACT1CCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-top:0pt;text-align:center;">
                                                                <textarea id="ACT2CCNEAR"  name="ACT2CCNEAR"class="ACT"><?php echo text($ACT2CCNEAR); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-bottom:1pt solid black;text-align:left;">
                                                                <textarea id="ACT3CCNEAR"  name="ACT3CCNEAR" class="ACT"><?php echo text($ACT3CCNEAR); ?></textarea></td>
                                                                <td style="text-align:center;"><?php echo xlt('L{{left}}'); ?></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="text-align:middle;"><i class="fa fa-reply rotate-left"></i></td>
                                                                <td style="border:1pt solid black;border-left:0pt;text-align:right;">
                                                                <textarea id="ACT4CCNEAR" name="ACT4CCNEAR" class="ACT"><?php echo text($ACT4CCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;text-align:center;">
                                                                <textarea id="ACT5CCNEAR" name="ACT5CCNEAR" class="neurosens2 ACT"><?php echo text($ACT5CCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-right:0pt;text-align:left;">
                                                                <textarea id="ACT6CCNEAR" name="ACT6CCNEAR" class="ACT"><?php echo text($ACT6CCNEAR); ?></textarea></td>
                                                                <td><i class="fa fa-reply flip-left"></i></td>
                                                            </tr>
                                                            <tr>
                                                                <td style="border:0; border-top:2pt solid black;border-right:2pt solid black;text-align:right;">
                                                                    <textarea id="ACT10CCNEAR" name="ACT10CCNEAR" class="ACT"><?php echo text($ACT10CCNEAR); ?></textarea></td>
                                                                <td style="border-right:1pt solid black;border-top:1pt solid black;text-align:right;">
                                                                    <textarea id="ACT7CCNEAR" name="ACT7CCNEAR" class="ACT"><?php echo text($ACT7CCNEAR); ?></textarea></td>
                                                                <td style="border:1pt solid black;border-bottom:0pt;text-align:center;">
                                                                    <textarea id="ACT8CCNEAR" name="ACT8CCNEAR" class="ACT"><?php echo text($ACT8CCNEAR); ?></textarea></td>
                                                                <td style="border-left:1pt solid black;border-top:1pt solid black;text-align:left;">
                                                                    <textarea id="ACT9CCNEAR" name="ACT9CCNEAR" class="ACT"><?php echo text($ACT9CCNEAR); ?></textarea></td>
                                                                <td style="border:0; border-top:2pt solid black;border-left:2pt solid black;text-align:left;vertical-align:middle;">
                                                                    <textarea id="ACT11CCNEAR" name="ACT11CCNEAR" class="ACT"><?php echo text($ACT11CCNEAR); ?></textarea>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                       <br />
                                                    </div>
                                                </td>
                                            </tr>
                                        </table>
                                    </div>
                                </td>
                            </tr>
                          </table>
                          <div id="NPCNPA" name="NPCNPA">
                                <table style="position:relative;float:left;text-align:center;margin: 4 2;width:100%;font-size:1.0em;padding:4px;">
                                    <colgroup><col><col class="neuro-eye-col"><col class="neuro-eye-col"><col class="neuro-default-col"></colgroup>
                                    <tr style="font-weight:bold;"><td></td><td><?php echo xlt('OD{{right eye}}'); ?></td><td><?php echo xlt('OS{{left eye}}'); ?></td><td></td></tr>
                                    <tr>
                                        <td class="right"><?php echo xlt('Color'); ?>: </td>
                                        <td><input type="text" name="ODCOLOR" id="ODCOLOR" value="<?php echo attr($ODCOLOR ?: ''); ?>"></td>
                                        <td><input type="text" name="OSCOLOR" id="OSCOLOR" value="<?php echo attr($OSCOLOR ?: ''); ?>"></td>
                                        <td class="neuro-default-cell"><span title="<?php echo xlt('Insert normals'); ?> - 11/11" class="fa fa-reply" id="NEURO_COLOR" name="NEURO_COLOR"></span></td>
                                    </tr>
                                    <tr>
                                        <td class="right"><span title="<?php echo xla('Variation in red color discrimination between the eyes (eg. OD=100, OS=75)'); ?>"><?php echo xlt('Red Desat{{red desaturation}}'); ?>:</span></td>
                                        <td><input type="text" name="ODREDDESAT" id="ODREDDESAT" value="<?php echo attr($ODREDDESAT); ?>"></td>
                                        <td><input type="text" name="OSREDDESAT" id="OSREDDESAT" value="<?php echo attr($OSREDDESAT); ?>"></td>
                                        <td class="neuro-default-cell"><span title="<?php echo xlt('Insert normals - 100/100'); ?>" class="fa fa-reply" id="NEURO_REDDESAT" name="NEURO_REDDESAT"></span></td>
                                    </tr>
                                    <tr>
                                        <td class="right"><span title="<?php echo xla('Variation in white (muscle) light brightness discrimination between the eyes (eg. OD=$1.00, OS=$0.75)'); ?>"><?php echo xlt('Coins'); ?>:</span></td>
                                        <td><input type="text" name="ODCOINS" id="ODCOINS" value="<?php echo attr($ODCOINS); ?>"></td>
                                        <td><input type="text" name="OSCOINS" id="OSCOINS" value="<?php echo attr($OSCOINS); ?>"></td>
                                        <td class="neuro-default-cell"><span title="<?php echo xla('Insert normals'); ?> - 100/100" class="fa fa-reply" id="NEURO_COINS" name="NEURO_COINS"></span></td>
                                    </tr>
                                    <tr>
                                        <td class="right"><span title="<?php echo xla('Near Point of Accommodation'); ?>"><?php echo xlt('NPA{{near point of Accommodation}}'); ?>:</span></td>
                                        <td><input type="text" id="ODNPA" style="width:70%;" class="neurosens2" name="ODNPA" value="<?php echo attr($ODNPA); ?>"></td>
                                        <td><input type="text" id="OSNPA" style="width:70%;" class="neurosens2" name="OSNPA" value="<?php echo attr($OSNPA); ?>"></td>
                                        <td></td>
                                    </tr>
                                    <tr>
                                        <td class="right"><span title="<?php echo xla('Near Point of Convergence'); ?>"><?php echo xlt('NPC{{near point of convergence}}'); ?>:</span></td>
                                        <td colspan="2" ><input type="text" style="width:85%;" class="neurosens2" id="NPC" name="NPC" value="<?php echo attr($NPC); ?>">
                                        </td>
                                        <td></td>
                                    </tr>
                                    <tr class="neuro-amplitudes-spacer"><td colspan="4"></td></tr>
                                    <tr><td class="bold underline"><?php echo xlt('Amplitudes'); ?>:</td><td><?php echo xlt('Distance'); ?></td><td><?php echo xlt('Near'); ?></td><td></td></tr>
                                    <tr>
                                        <td style="text-align:right;"><?php echo xlt('Divergence'); ?>: </td>
                                        <td><input type="text" id="DACCDIST" class="neurosens2" name="DACCDIST" value="<?php echo attr($DACCDIST); ?>"></td>
                                        <td><input type="text" id="DACCNEAR" class="neurosens2" name="DACCNEAR" value="<?php echo attr($DACCNEAR); ?>"></td><td></td></tr>
                                    <tr>
                                        <td style="text-align:right;"><?php echo xlt('Convergence'); ?>: </td>
                                        <td><input type="text" id="CACCDIST" class="neurosens2" name="CACCDIST" value="<?php echo attr($CACCDIST); ?>"></td>
                                        <td><input type="text" id="CACCNEAR" class="neurosens2" name="CACCNEAR" value="<?php echo attr($CACCNEAR); ?>"></td><td></td></tr>
                                     <tr>
                                        <td class="right">
                                            <?php echo xlt('Vert. Fusional'); ?>:
                                        </td>
                                        <td colspan="2">
                                            <input type="text" style="width:90%;" class="neurosens2" name="VERTFUSAMPS" id="VERTFUSAMPS" value="<?php echo attr($VERTFUSAMPS); ?>">
                                            <br />
                                        </td>
                                        <td></td>
                                    </tr>
                                </table>
                          </div>
                        </div>
                        <div id="NEURO_MOTILITY" class="text_clinical borderShadow">
                          <table>
                            <tr>
                                <td class="left"><?php echo xlt('Motility'); ?>:
                                    <span class="motility-display-switch"
                                          data-display="<?php echo attr($motilityDisplay); ?>"
                                          data-save-url="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/eye_mag/motility_display.php'); ?>"
                                          data-csrf="<?php echo attr($motilityCsrfToken); ?>"
                                          aria-label="<?php echo xla('Motility chart style'); ?>">
                                        <button type="button" class="motility-display-button" data-motility-display="X"
                                                title="<?php echo xla('Show eight-position spoke charts'); ?>">X</button><button
                                                type="button" class="motility-display-button" data-motility-display="H"
                                                title="<?php echo xla('Show six cardinal-position H charts'); ?>">H</button>
                                    </span>
                                </td>
                                <td class="right">
                                    <label for="MOTILITYNORMAL" class="input-helper input-helper--checkbox"><?php echo xlt('Normal'); ?></label>
                                    <input id="MOTILITYNORMAL" name="MOTILITYNORMAL" type="checkbox" <?php if ($MOTILITYNORMAL == 'on') {
                                        echo "checked='checked'";
                                                                                                     } ?>>
                                </td>
                            </tr>
                            <tr>
                              <td colspan="2">
                                <div class="motility-eye-headings">
                                  <span><?php echo xlt('OD{{right eye}}'); ?></span>
                                  <span><?php echo xlt('OS{{left eye}}'); ?></span>
                                </div>
                              </td>
                            </tr>
                            <tr>
                              <td colspan="2" class="motility-chart-cell">
                                <input type="hidden" name="MOTILITY_RS"  id="MOTILITY_RS" value="<?php echo attr($MOTILITY_RS); ?>">
                                <input type="hidden" name="MOTILITY_RI"  id="MOTILITY_RI" value="<?php echo attr($MOTILITY_RI); ?>">
                                <input type="hidden" name="MOTILITY_RR"  id="MOTILITY_RR" value="<?php echo attr($MOTILITY_RR); ?>">
                                <input type="hidden" name="MOTILITY_RL"  id="MOTILITY_RL" value="<?php echo attr($MOTILITY_RL); ?>">
                                <input type="hidden" name="MOTILITY_LS"  id="MOTILITY_LS" value="<?php echo attr($MOTILITY_LS); ?>">
                                <input type="hidden" name="MOTILITY_LI"  id="MOTILITY_LI" value="<?php echo attr($MOTILITY_LI); ?>">
                                <input type="hidden" name="MOTILITY_LR"  id="MOTILITY_LR" value="<?php echo attr($MOTILITY_LR); ?>">
                                <input type="hidden" name="MOTILITY_LL"  id="MOTILITY_LL" value="<?php echo attr($MOTILITY_LL); ?>">

                                <input type="hidden" name="MOTILITY_RRSO" id="MOTILITY_RRSO" value="<?php echo attr($MOTILITY_RRSO); ?>">
                                <input type="hidden" name="MOTILITY_RRIO" id="MOTILITY_RRIO" value="<?php echo attr($MOTILITY_RRIO); ?>">
                                <input type="hidden" name="MOTILITY_RLSO" id="MOTILITY_RLSO" value="<?php echo attr($MOTILITY_RLSO); ?>">
                                <input type="hidden" name="MOTILITY_RLIO" id="MOTILITY_RLIO" value="<?php echo attr($MOTILITY_RLIO); ?>">

                                <input type="hidden" name="MOTILITY_LRSO" id="MOTILITY_LRSO" value="<?php echo attr($MOTILITY_LRSO); ?>">
                                <input type="hidden" name="MOTILITY_LRIO" id="MOTILITY_LRIO" value="<?php echo attr($MOTILITY_LRIO); ?>">
                                <input type="hidden" name="MOTILITY_LLSO" id="MOTILITY_LLSO" value="<?php echo attr($MOTILITY_LLSO); ?>">
                                <input type="hidden" name="MOTILITY_LLIO" id="MOTILITY_LLIO" value="<?php echo attr($MOTILITY_LLIO); ?>">

                                <?php $motilityRow = EyeFormData::row($encounter_data);
                                foreach (['RRSO', 'RLSO', 'RRIO', 'RLIO', 'LRSO', 'LLSO', 'LRIO', 'LLIO'] as $direction) {
                                    $overField = 'MOTILITY_' . $direction . '_OVER'; ?>
                                    <input type="hidden" name="<?php echo attr($overField); ?>" id="<?php echo attr($overField); ?>" value="<?php echo attr((string) max(0, min(4, EyeFormData::integer($motilityRow[$overField] ?? 0)))); ?>">
                                <?php } ?>

                                <div class="motility-h-charts nodisplay" aria-label="<?php echo xla('H-pattern motility charts'); ?>"></div>

                                <div class="divTable">
                                  <div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RRSO_4" id="MOTILITY_RRSO_4">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_4_2" id="MOTILITY_RRSO_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_3_2" id="MOTILITY_RRSO_3_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_4_3" id="MOTILITY_RS_4_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_4_1" id="MOTILITY_RS_4_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_4" id="MOTILITY_RS_4" value="<?php echo attr($MOTILITY_RS); ?>">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_4_2" id="MOTILITY_RS_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_4_4" id="MOTILITY_RS_4_4">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_3_1" id="MOTILITY_RLSO_3_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_4_1" id="MOTILITY_RLSO_4_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_4" id="MOTILITY_RLSO_4">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RRSO_4_1" id="MOTILITY_RRSO_4_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_3" id="MOTILITY_RRSO_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_2_2" id="MOTILITY_RRSO_2_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_3_1" id="MOTILITY_RS_3_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_3" id="MOTILITY_RS_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_3_2" id="MOTILITY_RS_3_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_2_1" id="MOTILITY_RLSO_2_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_3" id="MOTILITY_RLSO_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_4_2" id="MOTILITY_RLSO_4_2">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RRSO_3_1" id="MOTILITY_RRSO_3_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_2_1" id="MOTILITY_RRSO_2_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_2" id="MOTILITY_RRSO_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_2_1" id="MOTILITY_RS_2_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_2" id="MOTILITY_RS_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_2_2" id="MOTILITY_RS_2_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_2" id="MOTILITY_RLSO_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_2_2" id="MOTILITY_RLSO_2_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_232" id="MOTILITY_RLSO_3_2">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRSO_1" id="MOTILITY_RRSO_1">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_1_1" id="MOTILITY_RS_1_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_1" id="MOTILITY_RS_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_1_2" id="MOTILITY_RS_1_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLSO_1" id="MOTILITY_RLSO_1">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RR_4_3" id="MOTILITY_RR_4_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_4_1" id="MOTILITY_RR_4_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_3_1" id="MOTILITY_RR_3_1">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_0_1" id="MOTILITY_RS_0_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_0" id="MOTILITY_RS_0">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RS_0_2" id="MOTILITY_RS_0_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_3_1" id="MOTILITY_RL_3_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_4_1" id="MOTILITY_RL_4_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_4_3" id="MOTILITY_RL_4_3">&nbsp;</div>
                                  </div>
                                  <div class="divMiddleRow">
                                    <div class="divCell" name="MOTILITY_RR_4_4" id="MOTILITY_RR_4_4">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_4" id="MOTILITY_RR_4" value="<?php echo attr($MOTILITY_RR); ?>">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_3" id="MOTILITY_RR_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_2" id="MOTILITY_RR_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_1" id="MOTILITY_RR_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_0" id="MOTILITY_RR_0">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_R0" id="MOTILITY_R0">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_0" id="MOTILITY_RL_0">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_1" id="MOTILITY_RL_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_2" id="MOTILITY_RL_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_3" id="MOTILITY_RL_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_4" id="MOTILITY_RL_4" value="<?php echo attr($MOTILITY_RL); ?>">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_4_4" id="MOTILITY_RL_4_4">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RR_4_5" id="MOTILITY_RR_4_5">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_4_2" id="MOTILITY_RR_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RR_3_2" id="MOTILITY_RR_3_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_0_1" id="MOTILITY_RI_0_1">&nbsp;</div>
                                    <div class="divCell" id="MOTILITY_RI_0" name="MOTILITY_RI_0">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_0_2" id="MOTILITY_RI_0_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_3_2" id="MOTILITY_RL_3_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_4_2" id="MOTILITY_RL_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RL_4_5" id="MOTILITY_RL_4_5">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_1" id="MOTILITY_RRIO_1">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_1_1" id="MOTILITY_RI_1_1">&nbsp;</div>
                                    <div class="divCell" id="MOTILITY_RI_1" name="MOTILITY_RI_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_1_2" id="MOTILITY_RI_1_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_1" id="MOTILITY_RLIO_1">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RRIO_3_1" id="MOTILITY_RRIO_3_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_2_1" id="MOTILITY_RRIO_2_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_2"   id="MOTILITY_RRIO_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_2_1" id="MOTILITY_RI_2_1">&nbsp;</div>
                                    <div class="divCell" id="MOTILITY_RI_2" name="MOTILITY_RI_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_2_2" id="MOTILITY_RI_2_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_2" id="MOTILITY_RLIO_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_2_1" id="MOTILITY_RLIO_2_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_3_1" id="MOTILITY_RLIO_3_1">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RRIO_4_1" id="MOTILITY_RRIO_4_1">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_3" id="MOTILITY_RRIO_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_2_2" id="MOTILITY_RRIO_2_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_3_1" id="MOTILITY_RI_3_1">&nbsp;</div>
                                    <div class="divCell" id="MOTILITY_RI_3" name="MOTILITY_RI_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_3_2" id="MOTILITY_RI_3_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_2_2" id="MOTILITY_RLIO_2_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLI0_3" id="MOTILITY_RLIO_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_4_1" id="MOTILITY_RLIO_4_1">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell" name="MOTILITY_RRIO_4" id="MOTILITY_RRIO_4" value="<?php echo attr($MOTILITY_RRIO); ?>">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_4_2" id="MOTILITY_RRIO_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RRIO_3_2" id="MOTILITY_RRIO_3_2">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_4_3" id="MOTILITY_RI_4_3">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_4_1" id="MOTILITY_RI_4_1">&nbsp;</div>
                                    <div class="divCell" id="MOTILITY_RI_4" name="MOTILITY_RI_4" value="<?php echo attr($MOTILITY_RI); ?>">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_4_2" id="MOTILITY_RI_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RI_4_4" id="MOTILITY_RI_4_4">&nbsp;</div>
                                    <div class="divCell">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_3_2" id="MOTILITY_RLIO_3_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_4_2" id="MOTILITY_RLIO_4_2">&nbsp;</div>
                                    <div class="divCell" name="MOTILITY_RLIO_4" id="MOTILITY_RLIO_4" value="<?php echo attr($MOTILITY_RLIO); ?>">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                    <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                  </div>
                                </div>
                                <div class="divTable">
                                  <div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LRSO_4" id="MOTILITY_LRSO_4" value="<?php echo attr($MOTILITY_LRSO); ?>">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_4_2" id="MOTILITY_LRSO_4_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_3_3" id="MOTILITY_LRSO_3_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_4_3" id="MOTILITY_LS_4_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_4_1" id="MOTILITY_LS_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_4" id="MOTILITY_LS_4" value="<?php echo attr($MOTILITY_LS); ?>">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_4_2" id="MOTILITY_LS_4_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_4_4" id="MOTILITY_LS_4_4">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_3_1" id="MOTILITY_LLSO_3_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_4_1" id="MOTILITY_LLSO_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_4" id="MOTILITY_LLSO_4" value="<?php echo attr($MOTILITY_LLSO); ?>">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LRSO_4_1" id="MOTILITY_LRSO_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_3" id="MOTILITY_LRSO_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_2_2" id="MOTILITY_LRSO_2_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_3_1" id="MOTILITY_LS_3_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_3" id="MOTILITY_LS_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_3_2" id="MOTILITY_LS_3_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_2_1" id="MOTILITY_LLSO_2_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_3" id="MOTILITY_LLSO_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_4_2" id="MOTILITY_LLSO_4_2">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LRSO_3_1" id="MOTILITY_LRSO_3_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_2_1" id="MOTILITY_LRSO_2_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_2" id="MOTILITY_LRSO_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_2_1" id="MOTILITY_LS_2_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_2" id="MOTILITY_LS_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_2_2" id="MOTILITY_LS_2_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_2" id="MOTILITY_LLSO_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_2_2" id="MOTILITY_LLSO_2_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_3_2" id="MOTILITY_LLSO_3_2">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRSO_1" id="MOTILITY_LRSO_1">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_1_1" id="MOTILITY_LS_1_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_1" id="MOTILITY_LS_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_1_2" id="MOTILITY_LS_1_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLSO_1" id="MOTILITY_LLSO_1">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LR_4_3" id="MOTILITY_LR_4_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_4_1" id="MOTILITY_LR_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_3_1" id="MOTILITY_LR_3_1">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_0_1" id="MOTILITY_LS_0_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_0" id="MOTILITY_LS_0">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LS_0_1" id="MOTILITY_LS_0_1">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_3_1" id="MOTILITY_LL_3_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_4_1" id="MOTILITY_LL_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_4_3" id="MOTILITY_LL_4_3">&nbsp;</div>
                                  </div>
                                  <div class="divMiddleRow">
                                      <div class="divCell" name="MOTILITY_LR_4_4" id="MOTILITY_LR_4_4">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_4" id="MOTILITY_LR_4" value="<?php echo attr($MOTILITY_LR); ?>">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_3" id="MOTILITY_LR_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_2" id="MOTILITY_LR_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_1" id="MOTILITY_LR_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_0" id="MOTILITY_LR_0">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_L0" id="MOTILITY_L0">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_0" id="MOTILITY_LL_0">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_1" id="MOTILITY_LL_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_2" id="MOTILITY_LL_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_3" id="MOTILITY_LL_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_4" id="MOTILITY_LL_4" value="<?php echo attr($MOTILITY_LL); ?>">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_4_4" id="MOTILITY_LL_4_4">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LR_4_5" id="MOTILITY_LR_4_5">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_4_2" id="MOTILITY_LR_4_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LR_3_3" id="MOTILITY_LR_3_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_0_1" id="MOTILITY_LI_0_1">&nbsp;</div>
                                      <div class="divCell" id="MOTILITY_LI_0" name="MOTILITY_LI_0">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_0_2" id="MOTILITY_LI_0_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_3_2" id="MOTILITY_LL_3_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_4_2" id="MOTILITY_LL_4_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LL_5_2" id="MOTILITY_LL_5_2">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_1" id="MOTILITY_LRIO_1">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_1_1" id="MOTILITY_LI_1_1">&nbsp;</div>
                                      <div class="divCell" id="MOTILITY_LI_1" name="MOTILITY_LI_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_1_2" id="MOTILITY_LI_1_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_1" id="MOTILITY_LLIO_1">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LRIO_3_1" id="MOTILITY_LRIO_3_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_2_1" id="MOTILITY_LRIO_2_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_2"   id="MOTILITY_LRIO_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_2_1" id="MOTILITY_LI_2_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_2"   id="MOTILITY_LI_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_2_2" id="MOTILITY_LI_2_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_2"   id="MOTILITY_LLIO_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_2_1" id="MOTILITY_LLIO_2_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_3_1" id="MOTILITY_LLIO_3_1">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LRIO_4_1" id="MOTILITY_LRIO_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_3"   id="MOTILITY_LRIO_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_2_2" id="MOTILITY_LRIO_2_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_3_1" id="MOTILITY_LI_3_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_3"   id="MOTILITY_LI_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_3_2" id="MOTILITY_LI_3_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_2_2" id="MOTILITY_LLIO_2_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_3"   id="MOTILITY_LLIO_3">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_4_1" id="MOTILITY_LLIO_4_1">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell" name="MOTILITY_LRIO_4"   id="MOTILITY_LRIO_4" value="<?php echo attr($MOTILITY_LRIO); ?>">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_4_2" id="MOTILITY_LRIO_4_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LRIO_3_2" id="MOTILITY_LRIO_3_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_4_1" id="MOTILITY_LI_4_1">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_4"   id="MOTILITY_LI_4" value="<?php echo attr($MOTILITY_LI); ?>">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LI_4_2" id="MOTILITY_LI_4_2">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_3_2" id="MOTILITY_LLIO_3_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_4_2" id="MOTILITY_LLIO_4_2">&nbsp;</div>
                                      <div class="divCell" name="MOTILITY_LLIO_4"   id="MOTILITY_LLIO_4" value="<?php echo attr($MOTILITY_LLIO); ?>">&nbsp;</div>
                                  </div>
                                  <div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                  </div><div class="divRow">
                                      <div class="divCell">&nbsp;</div>
                                  </div>
                                </div>
                              </td>
                            </tr>
                          </table>
                        </div>
                      </div>
                      <br />
                      <div class="QP_lengthen" id="NEURO_COMMENTS_DIV">
                          <b><?php echo xlt('Comments'); ?>:</b><div class="kb kb_left"><?php echo xlt('NCOM{{Neuro comments}}'); ?></div><br />
                          <textarea id="NEURO_COMMENTS" name="NEURO_COMMENTS"><?php echo text($NEURO_COMMENTS); ?></textarea>
                      </div>
                    </div>
                  </div>
                  <div id="NEURO_right" class="exam_section_right borderShadow text_clinical">
                    <div id="PRIORS_NEURO_left_text" name="PRIORS_NEURO_left_text" class="PRIORS_class PRIORS"><i class="fa fa-spinner fa-spin"></i>
                    </div>
                    <?php display_draw_section("NEURO", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>
                    <div id="QP_NEURO" name="QP_NEURO" class="QP_class">
                      <input type="hidden" id="NEURO_ACT_zone" name="NEURO_ACT_zone" value="<?php echo $ACT_SHOW ?? ''; ?>">
                      <input type="hidden" id="NEURO_ACT_strab" name="NEURO_ACT_strab" value="">
                      <input type="hidden" id="NEURO_field" name="NEURO_field" value="5">
                      <input type="hidden" id="NEURO_value" name="NEURO_value" value="ortho">
                      <input type="hidden" id="NEURO_side" name="NEURO_side" value="">

                      <div id="NEURO_P_1">
                        <?php echo $selector = priors_select("NEURO", $id, $id, $pid); ?>
                      </div>
                      <div id="NEURO_P_2"><br />
                        <div class="borderShadow NEURO_P_21" id="NEURO_LATERALITY"><span class="underline"><?php echo xlt('Laterality'); ?></span><br />
                          <span class="eye_button" id="NEURO_side_R" name="NEURO_side" style="padding-left:0.06in;padding-right:0.06in;"  onclick="$('#NEURO_side').val('R').trigger('change');"><?php echo xlt('Right'); ?></span>
                          <span class="eye_button" id="NEURO_side_L" name="NEURO_side" style="padding-left:0.06in;padding-right:0.06in;"  onclick="$('#NEURO_side').val('L').trigger('change');"><?php echo xlt('Left'); ?></span>
                          <span class="eye_button eye_button_selected" id="NEURO_side_None" name="NEURO_side"  onclick="$('#NEURO_side').val('').trigger('change');"><?php echo xlt('None{{Side}}'); ?></span> <br />
                        </div>
                        <div class="borderShadow NEURO_P_21" id="NEURO_DEVIATION"><span class="underline"><?php echo xlt('Deviation'); ?></span><br />
                          <span class="eye_button" id="NEURO_ACT_strab_E" name="NEURO_ACT_strab" title="<?php echo xla('Esophoria'); ?>" onclick="$('#NEURO_ACT_strab').val('E').trigger('change');"><?php echo xlt('E{{esophoria}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_ET_int" name="NEURO_ACT_strab" title="<?php echo xla('Intermittent Esotropia'); ?>" onclick="$('#NEURO_ACT_strab').val('E\(T\)').trigger('change');"><?php echo xlt('E(T){{intermittent esotropia}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_ET" name="NEURO_ACT_strab" title="<?php echo xla('Esotropia'); ?>" onclick="$('#NEURO_ACT_strab').val('ET').trigger('change');"><?php echo xlt('ET{{esotropia}}'); ?></span>
                         <br />
                          <span class="eye_button" id="NEURO_ACT_strab_X" name="NEURO_ACT_strab" title="<?php echo xla('Exophoria'); ?>" onclick="$('#NEURO_ACT_strab').val('X').trigger('change');"><?php echo xlt('X{{exophoria}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_XT_int" name="NEURO_ACT_strab" title="<?php echo xla('Intermittent Exotropia'); ?>" onclick="$('#NEURO_ACT_strab').val('X\(T\)').trigger('change');"><?php echo xlt('X(T){{intermittent exophoria}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_XT" name="NEURO_ACT_strab" title="<?php echo xla('Exotropia'); ?>" onclick="$('#NEURO_ACT_strab').val('XT').trigger('change');"><?php echo xlt('XT{{exotropia}}'); ?></span>

                          <br />
                          <span class="eye_button" id="NEURO_ACT_strab_H" name="NEURO_ACT_strab" title="<?php echo xla('Hyperphoria'); ?>" onclick="$('#NEURO_ACT_strab').val('HT').trigger('change');"><?php echo xlt('HT{{hyperphoria}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_HT_int" name="NEURO_ACT_strab" title="<?php echo xla('intermittent hyperphoria'); ?>" onclick="$('#NEURO_ACT_strab').val('H\(T\)').trigger('change');"><?php echo xlt('H(T){{intermittent hypertropia}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_hypoT" name="NEURO_ACT_strab" title="<?php echo xla('Hypotropia'); ?>" onclick="$('#NEURO_ACT_strab').val('hypoT').trigger('change');"><?php echo xlt('hypoT{{hypotropia}}'); ?></span>
                          <span class="eye_button" id="NEURO_ACT_strab_hypoT_int" name="NEURO_ACT_strab" title="<?php echo xla('Intermittent hypotropia'); ?>" onclick="$('#NEURO_ACT_strab').val('hypo\(T\)').trigger('change');"><?php echo xlt('hypo(T){{intermittent hypotropia}}'); ?></span>
                          <br />
                        </div>  <br /><br />
                       <div id="NEURO_RECORD_WRAP">
                          <button id="NEURO_RECORD" name="NEURO_RECORD"> <?php echo xlt('RECORD'); ?> </button>
                        </div>
                      </div>
                      <div id="NEURO_P_3">
                        &nbsp;
                        <div class="borderShadow ACT_boxed" id="NEURO_RX_DISTANCE"><span class="underline"><?php echo xlt('Rx/Distance'); ?></span><br />
                          <span class="eye_button <?php if (($ACT_SHOW ?? null) == 'SCDIST') {
                                echo "eye_button_selected";
                                                  } ?>" id="NEURO_ACT_zone_SCDIST" name="NEURO_ACT_zone" onclick="$('#NEURO_ACT_zone').val('SCDIST').trigger('change');"> <?php echo xlt('scDist{{without correction distance}}'); ?> </span>
                          <span class="eye_button <?php if (($ACT_SHOW ?? null) == 'CCDIST') {
                                echo "eye_button_selected";
                                                  } ?>" id="NEURO_ACT_zone_CCDIST" name="NEURO_ACT_zone" onclick="$('#NEURO_ACT_zone').val('CCDIST').trigger('change');"> <?php echo xlt('ccDist{{with correction distance}}'); ?> </span>
                          <span class="eye_button <?php if (($ACT_SHOW ?? null) == 'SCNEAR') {
                                echo "eye_button_selected";
                                                  } ?>" id="NEURO_ACT_zone_SCNEAR" name="NEURO_ACT_zone" onclick="$('#NEURO_ACT_zone').val('SCNEAR').trigger('change');"> <?php echo xlt('scNear{{without correction near}}'); ?> </span>
                          <span class="eye_button <?php if (($ACT_SHOW ?? null) == 'CCNEAR') {
                                echo "eye_button_selected";
                                                  } ?>" id="NEURO_ACT_zone_CCNEAR" name="NEURO_ACT_zone" onclick="$('#NEURO_ACT_zone').val('CCNEAR').trigger('change');"> <?php echo xlt('ccNear{{with correction at near}}'); ?> </span>
                        </div>
                        <div class="borderShadow ACT_boxed" id="NEURO_POSITION_GAZE"><span class="underline"><?php echo xlt('Position of Gaze'); ?></span><br />
                          <span class="eye_button_blank"> <?php echo xlt('R{{right}}'); ?> </span>
                          <span class="eye_button" id="NEURO_field_1" name="NEURO_field"  onclick="$('#NEURO_field').val('1').trigger('change');"> 1 </span>
                          <span class="eye_button" id="NEURO_field_2" name="NEURO_field"  onclick="$('#NEURO_field').val('2').trigger('change');"> 2 </span>
                          <span class="eye_button" id="NEURO_field_3" name="NEURO_field"  onclick="$('#NEURO_field').val('3').trigger('change');"> 3 </span>
                          <span class="eye_button_blank"> <?php echo xlt('L{{left}}'); ?> </span>

                          <span class="eye_button_blank"><i class="fa fa-1 fa-reply rotate-left"></i></span>
                          <span class="eye_button" id="NEURO_field_4" name="NEURO_field"  onclick="$('#NEURO_field').val('4').trigger('change');"> 4 </span>
                          <span class="eye_button eye_button_selected" id="NEURO_field_5" name="NEURO_field" onclick="$('#NEURO_field').val('5').trigger('change');"> 5 </span>
                          <span class="eye_button" id="NEURO_field_6" name="NEURO_field"  onclick="$('#NEURO_field').val('6').trigger('change');">6</span>
                          <span class="eye_button_blank"><i class="fa fa-1 fa-reply flip-left"></i></span>

                          <span class="eye_button" id="NEURO_field_10" name="NEURO_field"  onclick="$('#NEURO_field').val('10').trigger('change');">10</span>
                          <span class="eye_button" id="NEURO_field_7" name="NEURO_field"  onclick="$('#NEURO_field').val('7').trigger('change');">7</span>
                          <span class="eye_button" id="NEURO_field_8" name="NEURO_field"  onclick="$('#NEURO_field').val('8').trigger('change');">8</span>
                          <span class="eye_button" id="NEURO_field_9" name="NEURO_field"  onclick="$('#NEURO_field').val('9').trigger('change');">9</span>
                          <span class="eye_button" id="NEURO_field_11" name="NEURO_field"  onclick="$('#NEURO_field').val('11').trigger('change');">11</span>
                        </div>

                        <div class="borderShadow ACT_boxed" id="NEURO_PRISM_DIOPTERS"><span class="underline"><?php echo xlt('Prism Diopters'); ?></span><br />
                          <span class="eye_button" id="NEURO_value_ortho" name="NEURO_value"  onclick="$('#NEURO_value').val('ortho').trigger('change');"><?php echo xlt('Ortho{{orthophoric}}'); ?></span>
                          <span class="eye_button" id="NEURO_value_1" name="NEURO_value"  onclick="$('#NEURO_value').val('1').trigger('change');">1</span>
                          <span class="eye_button" id="NEURO_value_2" name="NEURO_value"  onclick="$('#NEURO_value').val('2').trigger('change');">2</span>
                          <span class="eye_button" id="NEURO_value_3" name="NEURO_value"  onclick="$('#NEURO_value').val('3').trigger('change');">3</span>
                          <span class="eye_button" id="NEURO_value_4" name="NEURO_value"  onclick="$('#NEURO_value').val('4').trigger('change');">4</span>
                          <span class="eye_button" id="NEURO_value_5" name="NEURO_value"  onclick="$('#NEURO_value').val('5').trigger('change');">5</span>
                          <span class="eye_button" id="NEURO_value_6" name="NEURO_value"  onclick="$('#NEURO_value').val('6').trigger('change');">6</span>
                          <span class="eye_button" id="NEURO_value_8" name="NEURO_value"  onclick="$('#NEURO_value').val('8').trigger('change');">8</span>
                          <span class="eye_button" id="NEURO_value_10" name="NEURO_value"  onclick="$('#NEURO_value').val('10').trigger('change');">10</span>
                          <span class="eye_button" id="NEURO_value_12" name="NEURO_value"  onclick="$('#NEURO_value').val('12').trigger('change');">12</span>
                          <span class="eye_button" id="NEURO_value_14" name="NEURO_value"  onclick="$('#NEURO_value').val('14').trigger('change');">14</span>
                          <span class="eye_button" id="NEURO_value_16" name="NEURO_value"  onclick="$('#NEURO_value').val('16').trigger('change');">16</span>
                          <span class="eye_button" id="NEURO_value_18" name="NEURO_value"  onclick="$('#NEURO_value').val('18').trigger('change');">18</span>
                          <span class="eye_button" id="NEURO_value_20" name="NEURO_value"  onclick="$('#NEURO_value').val('20').trigger('change');">20</span>
                          <span class="eye_button" id="NEURO_value_25" name="NEURO_value"  onclick="$('#NEURO_value').val('25').trigger('change');">25</span>
                          <span class="eye_button" id="NEURO_value_30" name="NEURO_value"  onclick="$('#NEURO_value').val('30').trigger('change');">30</span>
                          <span class="eye_button" id="NEURO_value_35" name="NEURO_value"  onclick="$('#NEURO_value').val('35').trigger('change');">35</span>
                          <span class="eye_button" id="NEURO_value_40" name="NEURO_value"  onclick="$('#NEURO_value').val('40').trigger('change');">40</span>
                        </div>
                      </div>
                      <div id="NEURO_SPCT_CARD" class="borderShadow">
                        <span class="underline" title="<?php echo xla('Simultaneous Prism and Cover Test; primary position'); ?>"><?php echo xlt('SPCT – Primary'); ?></span>
                        <div class="neuro-spct-grid">
                          <label for="SPCT_SCDIST"><?php echo xlt('sc Dist'); ?></label>
                          <input type="text" id="SPCT_SCDIST" name="SPCT_SCDIST" value="<?php echo attr($SPCT_SCDIST ?? ''); ?>" placeholder="<?php echo xla('e.g. 15 XT'); ?>">
                          <label for="SPCT_CCDIST"><?php echo xlt('cc Dist'); ?></label>
                          <input type="text" id="SPCT_CCDIST" name="SPCT_CCDIST" value="<?php echo attr($SPCT_CCDIST ?? ''); ?>" placeholder="<?php echo xla('e.g. 10 ET'); ?>">
                          <label for="SPCT_SCNEAR"><?php echo xlt('sc Near'); ?></label>
                          <input type="text" id="SPCT_SCNEAR" name="SPCT_SCNEAR" value="<?php echo attr($SPCT_SCNEAR ?? ''); ?>" placeholder="<?php echo xla('e.g. 8 X(T)'); ?>">
                          <label for="SPCT_CCNEAR"><?php echo xlt('cc Near'); ?></label>
                          <input type="text" id="SPCT_CCNEAR" name="SPCT_CCNEAR" value="<?php echo attr($SPCT_CCNEAR ?? ''); ?>" placeholder="<?php echo xla('e.g. Ortho'); ?>">
                        </div>
                      </div>
                      <div id="NEURO_PATTERN_ANALYSIS" class="borderShadow" aria-live="polite">
                        <span class="underline"><?php echo xlt('Pattern Guidance'); ?></span>
                        <div class="neuro-pattern-guidance"></div>
                      </div>
                      <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_NEURO" name="BUTTON_TEXTD_NEURO" value="1"></span>
                    </div>
                  </div>
                </div>
                <!-- end Neuro -->
<br />
                <!-- start IMP/PLAN -->
                <div class="size50 clear_both" id="IMPPLAN_1">
                  <div id="IMPPLAN_left" name="IMPPLAN_left" class="clear_both exam_section_left borderShadow">
                      <span class="anchor" id="IMPPLAN_anchor"></span>
                      <a class="closeButton_5 far fa-file-pdf"
                         title="<?php echo xla('Once completed, view and store this encounter as a PDF file'); ?>"
                         onclick="openNewForm('<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/patient_file/report/custom_report.php?printable=1&pdf=1&<?php echo attr_url($form_folder) . "_" . attr_url($form_id) . "=" . attr_url($encounter); ?>&', 'Eye Report');"
                         href="JavaScript:void(0);">

                      </a>
                      <span class="closeButton_2 fa fa-paint-brush" id="BUTTON_DRAW_IMPPLAN" title="<?php echo xla('Open/Close the Imp/Plan drawing panel'); ?>"  name="BUTTON_DRAW_IMPPLAN"></span>
                      <i class="closeButton_3 fa fa-database" title="<?php echo xla('Show the Impression/Plan Builder panel'); ?>" id="BUTTON_QP_IMPPLAN" name="BUTTON_QP_IMPPLAN"></i>
                      <i class="closeButton_4 fa fa-user-md" name="Shorthand_kb" title="<?php echo xla("Open/Close the Shorthand Window and display Shorthand Codes"); ?>"></i>
                      <i class="closeButton fa fa-minus-circle" title="<?php echo xla('Open/Close Imp/Plan panels'); ?>" id="BUTTON_TAB_IMPPLAN" name="BUTTON_TAB_IMPPLAN"></i>
                      <div id="IMPPLAN_left_text" name="IMPPLAN_left_text">
                          <b><?php echo xlt('Impression/Plan'); ?>:</b><div class="kb kb_left"><?php echo xlt('IMP{{impression}}'); ?></div>
                          <div id="IMPPLAN_blank" name="IMPPLAN_blank" class="HPI_text">
                              <br />
                              <table class="IMPPLAN">
                                  <tr>
                                      <td class="right bold" style="width:75px;padding-right:10px;vertical-align:top;"><?php echo  xlt('New Dx{{new diagnosis}}'); ?>: </td>
                                      <td><textarea name="IMP" id="IMP"><?php echo text($IMP); ?></textarea></td>
                                  </tr>
                              </table>
                          </div>
                          <div id="IMPPLAN_text" name="IMPPLAN_text">
                                <?php
                                  echo '<br /><br /><span class="bold">';
                                  echo xlt('How-to Build the Impression/Plan') . ':';
                                  echo '</span><ol>';
                                  echo '<li>' . xlt('Manually type into the New DX box above.') . '<br />' . xlt('The *Tab* key creates each entry.') . '</li>';
                                  echo '<span class"bold" style="margin-left:-5px;">' . xlt('or utilize the Impression/Plan Builder') . '</span>';
                                  echo '<li>' . xlt('Drag a DX over by its handle') . ':&nbsp;<i class="fas fa-arrows-alt"></i></li>';
                                  echo '<li>' . xlt('Double click on a DX\'s handle') . ':&nbsp;<i class="fas fa-arrows-alt"></i></li>';
                                  echo '<li>' . xlt('Multi-select desired DX(s) and click the') . ' <i class="fa fa-reply"></i> ' . xlt('icon') . '</li>';
                                  echo '</ol>';
                                ?>
                          </div>
                          <div id="IMPPLAN_zone" name="IMPPLAN_zone" class="nodisplay">
                          </div>

                          <input type="hidden" name="IMPPLAN_count" id="IMPPLAN_count" value="<?php echo $IMPPLAN_count ?? ''; ?>">
                      </div>
                  </div>

                    <?php
                      /* There are at least 4 ways to build IMP/PLAN
                       *  1. Freehand - textarea
                       *  2. Copy Forward (prior_select)
                       *  3. Build automatically through workflows. (build_PMSFH)
                       *  4. Draw it in (display_draw_section)
                       */
                    ?>
                  <div class="size50">
                  <div id="IMPPLAN_right" class="exam_section_right borderShadow text_clinical clear_both ">
                        <?php display_draw_section("IMPPLAN", $encounter, $pid, 'OU', '', $id, $NEURO_DRAWING_JSON ?? ''); ?>

                      <div id="PRIORS_IMPPLAN_left_text" name="PRIORS_IMPPLAN_left_text" class="PRIORS_class PRIORS"><i class="fa fa-spinner fa-spin"></i>
                      </div>
                      <div id="QP_IMPPLAN" name="QP_IMPPLAN" class="QP_class2">
                          <span id="iPLAN_BUILD" name="iPLAN_BUILD" class="bold"><?php echo xlt('Impression/Plan'); ?></span>
                          <div id="IP_P_1">
                                <?php echo $selector = priors_select("IMPPLAN", $id, $id, EyeFormData::text($pid)); ?>
                          </div>
                          <span class="closeButton fa fa-times float-right z100" id="BUTTON_TEXTD_IMPPLAN" name="BUTTON_TEXTD_IMPPLAN" value="1"></span>
                          <br />
                            <?php
                              /*
                               *  Let's discuss 3. Build automatically through workflows - The Impression/Plan Builder
                               *  Since POH is our area of concern, use $PMSFH[0]['POH'] & $PMSFH[0]['POS'] first then
                               *  $PMSFH[0]['medical_problem'] then
                               *  system to extrapolate DXs from user-entered clinical findings (PE)
                               *  to build the IMP/PLAN options list
                               *    a. Diagnoses are sortable via dragging, to build an order.
                               *    b. Diagnoses are selectable and deselectable
                               *        then click the BUILD icon to append the selected DXs to the bottom of the IMP/Plan list.
                               *    c. Drag a DX across onto the IMP.textarea appends this data to the current IMP.textarea data
                               *    d. Drag a DX across onto the IMP/Plan area appends this DX to the bottom of the IMP/Plan list
                               *    e. double-click a DX appends this DX to the bottom of the IMP/Plan list
                               */

                              $total_DX = '0';
                            if ((($PMSFH[0]['POH'][0] ?? null) > '') && ($PMSFH[0]['PMH'][0] > '')) {
                                $total_DX = '1';
                            }

                            ?>


                          <br />
                          <dl class="building_blocks" id="building_blocks" name="building_blocks">
                              <dt class="borderShadow"><i title="<?php echo xla('Drag the arrow for each diagnosis to sort the list.');
                                      echo "\n";
                                      echo xla('Select the diagnoses to include in the Impression/Plan.') . "\n";
                                      echo xla('Press this icon to build your Impression/Plan.'); ?>" class="fa fa-reply" id="make_new_IMP" name="make_new_IMP"></i>
                                  <span id="IMP_start" name="IMP_start"><?php echo xlt('Impression/Plan Builder'); ?></span>
                                  <div id="IMP_start2">
                                      <input type="checkbox" id="inc_PE" name="inc_PE" checked="checked"><label for='inc_PE' class='input-helper input-helper--checkbox'><?php echo xlt('Exam{{Physical Exam}}'); ?></label>&nbsp;
                                      <input type="checkbox" id="inc_POH" name="inc_POH" checked="checked"><label for='inc_POH' class='input-helper input-helper--checkbox'><?php echo xlt('POH{{Past Ocular History}}'); ?></label>&nbsp;
                                      <input type="checkbox" id="inc_PMH" name="inc_PMH"><label for='inc_PMH' class='input-helper input-helper--checkbox'><?php echo xlt('PMH{{Past Medical History}}') ?></label>&nbsp;
                                  </div>
                              </dt>
                              <dd id="IMP_start_acc" name="IMP_start_acc">
                                  <ol id="build_DX_list" name="build_DX_list">
                                        <?php
                                          $i = 0;
                                        if ($total_DX == '1') {
                                            foreach ($PMSFH[0]['POH'] as $k => $v) {
                                                $insert_code = '';
                                                if ($v['diagnosis'] > '') {
                                                    $insert_code = "<code class='float-right diagnosis'>" . text($v['diagnosis']) . "</code>";
                                                }

                                                $k = attr(is_int($k) || is_string($k) ? (string) $k : '');
                                                $title = text(is_string($v['title'] ?? null) ? $v['title'] : '');
                                                echo "<li class='ui-widget-content'> <span id='DX_POH_" . $k . "' name='DX_POH_" . $k . "'>" . $title . "</span> " . $insert_code . "</li>";
                                            }

                                            foreach ($PMSFH[0]['POS'] as $k => $v) {
                                                $insert_code = '';
                                                if ($v['diagnosis'] > '') {
                                                    $insert_code = "<code class='float-right diagnosis'>" . text($v['diagnosis']) . "</code>";
                                                }

                                                $k = attr(is_int($k) || is_string($k) ? (string) $k : '');
                                                $title = text(is_string($v['title'] ?? null) ? $v['title'] : '');
                                                echo "<li class='ui-widget-content'> <span id='DX_POS_" . $k . "' name='DX_POS_" . $k . "'>" . $title . "</span> " . $insert_code . "</li>";
                                            }

                                            if (!empty($PMSFH[0]['PMH'])) {
                                                foreach ($PMSFH[0]['PMH'] as $k => $v) {
                                                    $insert_code = '';
                                                    if ($v['diagnosis'] > '') {
                                                        $insert_code = "<code class='float-right diagnosis'>" . text($v['diagnosis']) . "</code>";
                                                    }

                                                    $k = attr(is_int($k) || is_string($k) ? (string) $k : '');
                                                    $title = text(is_string($v['title'] ?? null) ? $v['title'] : '');
                                                    echo "<li class='ui-widget-content'> <span id='DX_PMH_" . $k . "' name='DX_PMH_" . $k . "'>" . $title . "</span> " . $insert_code . "</li>";
                                                }
                                            }
                                        } else {
                                            echo "<br /><span class='bold'>";
                                            echo xlt("The Past Ocular History (POH) and Past Medical History (PMH) are negative.");
                                            echo xlt('and') . ' ' . xlt('no diagnosis was auto-generated from the clinical findings.');
                                            echo "</span><br /><br />";
                                            echo xlt("Update the chart to activate the Builder.") . "<br />";
                                        }
                                        ?>
                                  </ol>
                              </dd>

                                <?php
                                  /*
                                   *  The goal here is to auto-code the encounter and link it directly to the billing module.
                                   *  Select Visit Type from dropdown (CPT4) built from practice's fee_sheet_options table.
                                   *  Active coding system = $GLOBALS['default_search_code_type'];
                                   *  We present the active coding system codes found in the Imp/Plan.
                                   *  Perhaps a minor procedure/test was performed?
                                   *  Select options drawn from Eye_todo_done_".$provider_id list with a CODE
                                   *  Finally we have the "Prior Visit" functionality of the form.
                                   *  We can carry forward past codes.
                                   */
                                ?>
                              <script>
                                  var default_search_type = '<?php echo text(OEGlobalsBag::getInstance()->getString('default_search_code_type')); ?>';
                              </script>

                              <dt class="borderShadow"><span><?php echo xlt('Coding Engine'); ?></span></dt>
                              <dd>
                                  <div style="padding:5px 10px 5px 10px;">
                                      <table style="width:100%;">
                                          <tr>
                                              <td colspan="3"><b><u><?php echo xlt('Diagnostic') . " " . xlt('Codes'); ?>:</u></b>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td colspan="3" style="padding-top:5px;padding-left:15px;"><span id="Coding_DX_Codes"><br /></span>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td style="padding-top:10px;width:60%;"><b><u><?php echo xlt('Visit');
                                                              echo " " . xlt('Codes'); ?>:</u></b>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td class="indent20">
                                <span class="CODE_LOW indent20" title="<?php echo xla('Documentation for a Detailed HPI requires') . ":\n " . xla('> 3 HPI elements') . "\n " .
                                    xla('OR{{as in AND/OR, ie. not an abbreviation}}') . "\n " .
                                    xla('the status of three chronic/inactive problems'); ?>">
                                  <i class="fa fa-check"></i> <?php
                                        echo xlt('Limited HPI');
                                    ?> </span><span class="CODE_HIGH nodisplay"><i class="fa fa-check"></i> <?php
                                                          echo xlt('Detailed HPI'); ?></span><span class="EXAM_LOW">, <?php echo xlt('Limited Exam'); ?></span>
                                                  <span class="DIL_RISKS nodisplay"><i class="fa fa-check"></i> <?php echo xlt('Detailed exam'); ?></span>
                                              </td>
                                              <td class="text-center">
                                                  <span style="text-decoration:underline;"><?php echo xlt('Modifiers'); ?></span>
                                              </td>
                                              <td class="text-center">
                                                  <span id="Coding_Visit_Codes" style="text-decoration:underline;"><?php echo xlt('Justify'); ?></span>
                                                  <span style="font-size:1.2em;">&#x21b4;</span>
                                              </td>
                                          </tr>
                                          <tr class="ui-widget-content">
                                              <td>
                                                  <div >
                                                      <select id="visit_codes">
                                                            <?php
                                                              $i = 0;
                                                              $last_category = '';

                                                              // Create drop-lists based on the fee_sheet_options table.
                                                              $res = sqlStatement("SELECT * FROM fee_sheet_options " .
                                                                  "ORDER BY fs_category, fs_option");
                                                              while ($row = sqlFetchArray($res)) {
                                                                  $fs_category = $row['fs_category'];
                                                                  $fs_option   = $row['fs_option'];
                                                                  $fs_codes    = $row['fs_codes'];
                                                                  if (($fs_codes ?? []) !== []) {
                                                                      [$code_type_here, $code] = explode("|", (string) $fs_codes);
                                                                  }
                                                                  if ($fs_category !== $last_category) {
                                                                      $last_category = $fs_category;
                                                                      echo "    <option value=''> " . text(substr((string) $fs_category, 1)) . "</option>\n";
                                                                  }
                                                                    $code_text = (strlen(substr((string) $fs_option, 1)) > 26) ? substr(substr((string) $fs_option, 1), 0, 24) . '...' : substr((string) $fs_option, 1);
                                                                    echo "    <option value='" . attr($fs_codes) . "'>" . text($code ?? '') . " " . text(substr((string) $fs_category, 1)) . ": " . text($code_text) . "</option>\n";
                                                              }

                                                              // Create drop-lists based on categories defined within the codes.
                                                                $pres = sqlStatement("SELECT option_id, title FROM list_options " .
                                                                  "WHERE list_id = 'superbill' ORDER BY seq");
                                                                while ($prow = sqlFetchArray($pres)) {
                                                                    global $code_types;
                                                                    echo "    <option value=''> " . text($prow['title']) . "\n";
                                                                    $res = sqlStatement("SELECT code_type, code, code_text,modifier FROM codes " .
                                                                      "WHERE superbill = ? AND active = 1 " .
                                                                      "ORDER BY code_text", [$prow['option_id']]);
                                                                    while ($row = sqlFetchArray($res)) {
                                                                        $ctkey = $fs->alphaCodeType($row['code_type']);
                                                                        if ($code_types[$ctkey]['nofs']) {
                                                                            continue;
                                                                        }

                                                                        $code_text = (strlen((string) $row['code_text']) > 15) ? substr((string) $row['code_text'], 0, 13) . '...' : $row['code_text'];
                                                                        echo "    <option value='" . attr($ctkey) . "|" .
                                                                          attr($row['code']) . ':' . attr($row['modifier']) . "|'>" . text($code_text) . "</option>\n";
                                                                    }
                                                                }
                                                                ?>
                                                      </select>
                                                  </div>
                                              </td>
                                              <td class="text-center">
                                                  <span class="modifier" name="visit_modifier" id="visit_mod_22" value="22" title="<?php echo xla('Modifier 22: Increased Procedural Services: When the work required to provide a service is substantially greater than typically required, it may be identified by adding modifier 22 to the usual procedure code.') ?>">22</span>
                                                  <span class="modifier" name="visit_modifier" id="visit_mod_24" value="24" title="<?php echo xla('Modifier 24: Unrelated Evaluation and Management Service by the Same Physician During a Postoperative Period') ?>">24</span>
                                                  <span class="modifier" name="visit_modifier" id="visit_mod_25" value="25" title="<?php echo xla('Modifier 25: Significant, separately identifiable evaluation and management (E/M) service by the same physician on the day of a procedure or other service') ?>">25</span>
                                                  <span class="modifier" name="visit_modifier" id="visit_mod_57" value="57" title="<?php echo xla('Modifier 57: Indicates an Evaluation and Management (E/M) service resulted in the initial decision to perform surgery either the day before a major surgery (90 day global) or the day of a major surgery.'); ?>">57</span>
                                              </td>
                                              <td>
                                                  <span id="visit_justification" class="float-right text-center" style="padding:7px 2px;"></span>
                                              </td>
                                          </tr>

                                          <tr id="neurosens_code" name="neurosens_code" class="nodisplay">
                                              <td colspan="3" style="padding-top:5px;padding-left:15px;">
                                                  <label for="CPT_92060_SELECTED" class="input-helper input-helper--checkbox">
                                                      <input type="checkbox" id="CPT_92060_SELECTED"
                                                          data-choice="<?php echo attr(EyeFormData::text($encounter_data['CPT_92060_SELECTED'] ?? '')); ?>"
                                                          data-csrf="<?php echo attr($motilityCsrfToken); ?>">
                                                      <?php echo xlt('92060 Sensorimotor Exam - no modifier required.'); ?>
                                                  </label>
                                              </td>
                                          </tr>

                                          <tr>
                                              <td style="padding-top:10px;" colspan="3">
                                                  <b><u><?php echo xlt('Tests Performed'); ?>:</u></b>&nbsp;
                                                  <a href="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/super/edit_list.php?list_id=Eye_todo_done_<?php echo attr($provider_id); ?>" target="RTop"
                                                     title="<?php echo xla('Click here to Edit this Doctor\'s Plan options') . ". \n" . xlt('Only entries with a Code are billable') . ". "; ?>"
                                                     name="provider_testing_codes" style="color:black;font-weight:600;"><i class="fa fa-pencil-alt fa-fw"></i> </a>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td colspan="3">
                                                  <table style="width:100%;">
                                                      <tr>
                                                            <?php

                                                              $counter = '0';
                                                              $count = '0';
                                                              $arrTESTS = explode("|", $Resource ?? ''); //form_eye_mag:Resource = billable things (not visit code) performed today
                                                              $query = "select * from list_options where list_id=? and activity='1' order by seq";
                                                              $TODO_data = sqlStatement($query, ["Eye_todo_done_" . $provider_id]);
                                                            while ($row = sqlFetchArray($TODO_data)) {
                                                                if ($row['codes'] === '') {
                                                                    continue;
                                                                }
                                                                [$code_type_here, $code] = explode(":", (string) $row['codes']);
                                                                $codedesc = lookup_code_descriptions($row['codes']);
                                                                $order   = ["\r\n", "\n","\r"];
                                                                $codedesc = str_replace($order, '', $codedesc);
                                                                if ($codedesc == '') {
                                                                    $codedesc = $row['title'];
                                                                }
                                                                $codetext = $codedesc . " (" . $row['codes'] . ")";
                                                                $checked = '';
                                                                if (in_array($row['codes'], $arrTESTS)) {
                                                                    $checked = "checked='yes'";
                                                                    $class1 = "lights_on";
                                                                    $class2 = "";
                                                                } else {
                                                                    $class1 = "lights_off";
                                                                    $class2 = 'nodisplay';
                                                                }
                                                                /**
                                                                   *  This will link to a report generator for billable procedures/tests.
                                                                   *  They items need to be read/interpreted/dictated/documented to be billable.
                                                                   *  The reading may already be documented within the scanned item itself.
                                                                   *  Thus this will be optional.
                                                                   *  If needed, these reports should be categoriezed and filed ala the document engine.
                                                                   *  If a procedure/test has a document category and there is a document uploaded for today's encounter
                                                                   *  an icon should be displayed linked to the test/interpretation.
                                                                   *  Procedures/surgeries performed will need an op-note like format.
                                                                   *  This will be another series of forms then.
                                                                   *  echo "<i class='far fa-file-word'></i>";
                                                                   */
                                                                echo '<td class="' . $class1 . ' ">';
                                                                echo "<input type='checkbox' class='TESTS indent20' id='TEST_$counter' data-codetext='" . attr($codetext) . "' data-title='" . attr($codetext) . "' name='TEST[]' $checked value='" . attr($row['codes']) . "'> ";
                                                                $label = text(substr((string) $row['title'], 0, 30));
                                                                echo "<label for='TEST_$counter' class='input-helper input-helper--checkbox'>";
                                                                echo $label . "</label>";
                                                                echo '<div id="TEST_' . $counter . '_justmods" class="' . $class2 . ' indent20" style="margin-bottom: 5px;">' . xlt('Modifier(s)') . ': <input type="text" style="width:100px;" id="TEST_' . $counter . '_modifier" value="' . attr($row['modifier'] ?? '') . '">';
                                                                /*
                                                                OK we are going to attach this test to a specific ICD10 code listed above.
                                                                The codes are listed by number.
                                                                The user will add in the number here

                                                                */

                                                                echo '<br />' . xlt('Justify Dx') . ':

                                      <span class="TESTS_justify indent20" id="TEST_' . $counter . '_justify"></span>
                                      </div>
                                     ';

                                                                $count++;
                                                                $counter++;
                                                                if ($count == "3") {
                                                                    echo '</td><tr>';
                                                                    $count = '0';
                                                                } else {
                                                                    echo "</td>";
                                                                }
                                                            }

                                                            ?>
                                                          </td>
                                                      </tr>
                                                  </table>
                                                  <br />
                                              </td>
                                          </tr>
                                      </table>
                                      <table style="width:100%;padding-top:10px;vertical-align:top;">
                                          <tr>
                                              <td style="width:40%;">
                                                  <b><u><?php echo xlt('Appt{{Abbreviation for appointment}}') . " " . xlt('Status') . " / " . xlt('Flow Board'); ?>:</u></b><br />
                                                  <div class="indent20">
                                                      <input type="radio" name="visit_status" id="checked_out" value=">" /><label for="checked_out"> <b>></b> <?php echo xlt('Checked Out'); ?></label>
                                                      <br />
                                                      <input type="radio" name="visit_status" id="coded" value="$" /><label for="coded"> <b>$</b>&nbsp;<?php echo xlt('Coding complete'); ?></label>
                                                      <br />
                                                      <input type="radio" name="visit_status" id="send_notes" value="}" /><label for="send_notes"> <b>}</b> <?php echo xlt('Send Notes'); ?></label>
                                                  </div>
                                              </td>
                                              <td style="padding-left:15px;vertical-align:text-top;text-left">
                                                  <div class="widget text-center">
                                                      <b><u><?php echo xlt('Process');
                                                                  echo " " . xlt('Billing'); ?>:</b></u><br />
                                                      <button id="code_me_now" ><?php echo xlt('Populate Fee Sheet'); ?></button>
                                                      <button id="open_fee_sheet"
                                                              onclick="openNewForm('<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/patient_file/encounter/load_form.php?formname=fee_sheet', 'Fee Sheet');" href="JavaScript:void(0);"
                                                              tabindex="-1"><?php echo xlt('Open Fee Sheet'); ?>
                                                      </button>
                                                  </div>
                                              </td>
                                          </tr>
                                      </table>
                                  </div>
                              </dd>

                                <?php
                                  /*
                                  *  This a provider-specific ORDER list of items that the user can define.
                                  *  Pencil icon links to 'list_options' in DB which opens in the RTop frame.
                                  *  If the provider-specific list does not exist, create it and populate it
                                  *  with generic starter items from list_options list "Eye_todo_done_defaults".
                                  *  This list is used to create the plan for the next visit.  Anything with a CODE
                                  *  is also listed as a billable item/TEST in the CODING ENGINE.
                                  */
                                  $query = "select * from list_options where list_id=? and activity='1' order by seq";
                                  $TODO_data = sqlStatement($query, ["Eye_todo_done_" . $provider_id]);
                                if (sqlNumRows($TODO_data) < '1') {
                                    // Provider list is not created yet, or was deleted.
                                    // Create it from defaults...
                                    $query = "INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `mapping`, `notes`, `codes`, `activity`) VALUES ('lists', ?, ?, '0', '1', '0', '', '', '', '0')";
                                    sqlStatement($query, ['Eye_todo_done_' . $provider_id,'Eye Orders ' . $prov_data['lname']]);
                                    $SQL_INSERT = "INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `mapping`, `notes`, `codes`, `activity`, `subtype`) VALUES ";
                                    $number_rows = 0;
                                    $query = "SELECT * FROM list_options where list_id =? ORDER BY seq";
                                    $TODO_data = sqlStatement($query, ["Eye_todo_done_defaults"]);
                                    while ($TODO = sqlFetchArray($TODO_data)) {
                                        if ($number_rows > 0) {
                                            $SQL_INSERT .= ",
                                            ";
                                        }
                                        $SQL_INSERT .= "('Eye_todo_done_" . add_escape_custom($provider_id) . "','" . add_escape_custom($TODO['option_id']) . "','" . add_escape_custom($TODO['title']) . "','" . add_escape_custom($TODO['seq']) . "','" . add_escape_custom($TODO['mapping']) . "','" . add_escape_custom($TODO['notes']) . "','" . add_escape_custom($TODO['codes']) . "','" . add_escape_custom($TODO['activity']) . "','" . add_escape_custom($TODO['subtype']) . "')";
                                        $number_rows++;
                                    }
                                    sqlStatement($SQL_INSERT . ";");
                                }
                                ?>
                              <dt class="borderShadow">
                                  <span><?php echo xlt('Next Visit Orders'); ?></span>
                                  <a href="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/super/edit_list.php?list_id=Eye_todo_done_<?php echo attr($provider_id); ?>" target="RTop"
                                     title="<?php echo xla('Click here to Edit this Doctor\'s Plan options'); ?>"
                                     name="provider_todo" style="color:black;font-weight:600;"><i class="fa fa-pencil-alt fa-fw"></i> </a>
                              </dt>
                              <dd>
                                  <table>
                                      <tr class="" style="vertical-align:bottom;margin: 10px;;">
                                          <td></td>
                                      </tr>
                                      <tr>
                                          <td style="padding-right:20px;padding-left:20px;">
                                                <?php
                                                  // Iterate through this "provider's" orders and compare to list of options.
                                                  $count = 0;
                                                  $counter = 0;
                                                  $query = "SELECT * FROM form_eye_mag_orders where form_id=? and pid=? ORDER BY id ASC";
                                                  $PLAN_results = sqlStatement($query, [$form_id, $pid ]);
                                                while ($plan_row = sqlFetchArray($PLAN_results)) {
                                                    $PLAN_arr[] = $plan_row;
                                                }
                                                $found = 0;
                                                while ($row = sqlFetchArray($TODO_data)) {
                                                    $arrPLAN[$counter]['option_id'] = $row['option_id'];
                                                    $arrPLAN[$counter]['title'] = $row['title'];
                                                    $arrPLAN[$counter]['option_value'] = $row['option_value'];
                                                    $arrPLAN[$counter]['mapping'] = $row['mapping'];
                                                    $arrPLAN[$counter]['notes'] = $row['notes'];
                                                    $arrPLAN[$counter]['codes'] = $row['codes'];
                                                    $arrPLAN[$counter]['subtype'] = $row['subtype'];
                                                    $checked = '';
                                                    $title = $row['title'];
                                                    if ($here = in_array_r($title, ($PLAN_arr ?? ''))) {
                                                        $checked = "checked='yes'";
                                                        $found++;
                                                    }
                                                    // <!-- <i title="Build your plan." class="fa fa-mail-forward fa-flip-horizontal" id="make_blank_PLAN" name="make_blank_PLAN"></i>-->
                                                    echo "<input type='checkbox' id='PLAN$counter' name='PLAN[]' $checked value='" . attr($row['title']) . "'> ";
                                                    $label = text(substr((string) $row['title'], 0, 30));
                                                    echo "<label for='PLAN$counter' class='input-helper input-helper--checkbox' title='" . attr($row['notes']) . "'>";
                                                    echo $label . "</label><br />";
                                                    $count++;
                                                    $counter++;
                                                    if ($count == "3") {
                                                        echo '</td><tr><td style="padding-right:20px;padding-left:20px;">';
                                                        $count = '0';
                                                    } else {
                                                        echo "</td><td>";
                                                    }
                                                }
                                                ?>
                                              <script>
                                                  var PLANoptions = <?php echo json_encode($arrPLAN ?? ''); ?>;
                                              </script>
                                          </td>
                                      </tr>
                                      <tr>
                                          <td colspan="3" style="padding-left:20px;padding-top:4px;">
                                <textarea id="Plan<?php echo $counter; ?>" name="PLAN[]" style="width: 440px;height: 44px;"><?php if (($found ?? null) < (is_array($PLAN_arr ?? null) ? count($PLAN_arr) : 0)) {
                                    $orderDetails = $PLAN_arr[count($PLAN_arr) - 1]['ORDER_DETAILS'] ?? null;
                                    echo text(is_string($orderDetails) ? $orderDetails : '');
                                                  } ?></textarea>
                                          </td>
                                      </tr>
                                  </table>
                              </dd>


                              <dt class="borderShadow" id="COMMUNICATION_ENGINE"><span><?php echo xlt('Communication Engine'); ?></span></dt>
                              <dd>
                                  <div style="padding:5px 20px 5px 20px;">
                                      <table style="width:100%;">
                                          <tr>
                                              <td class="bold underline" style="min-width:50px;"></td>
                                              <td class="bold underline" style="min-width:100px;">PCP</td>
                                              <td class="bold underline" style="min-width:100px;">Referrer</td>
                                          </tr>
                                          <tr>
                                              <td></td>
                                              <td>
                                                    <?php
                                                      $ures = sqlStatement("SELECT id, fname, lname, specialty FROM users " .
                                                          "WHERE active = 1 AND ( info IS NULL OR info NOT LIKE '%Inactive%' ) " .
                                                          "AND ( authorized = 1 OR ( username = '' AND npi != '' ) ) " .
                                                          "ORDER BY lname, fname");
                                                      echo "<select name='form_PCP' id='form_PCP' title='" . xla('Primary Care Provider') . "'>";
                                                      echo "<option value=''>" . xlt('Unassigned') . "</option>";
                                                      $got_selected = false;
                                                      while ($urow = sqlFetchArray($ures)) {
                                                          $uname = text($urow['lname'] . ' ' . $urow['fname']);
                                                          $optionId = attr($urow['id']);
                                                          echo "<option value='$optionId'";
                                                          if ($urow['id'] == $pat_data['providerID']) {
                                                              echo " selected";
                                                              $got_selected = true;
                                                          }

                                                          echo ">$uname</option>";
                                                      }

                                                      if (!$got_selected && ($currvalue ?? null)) {
                                                          echo "<option value='" . attr($currvalue) . "' selected>* " . text($currvalue) . " *</option>";
                                                          echo "</select>";
                                                          echo "<span class='danger' title='" . xla('Please choose a valid selection from the list.') . "'>" . xlt('Fix this') . "!</span>";
                                                      } else {
                                                          echo "</select>";
                                                      }
                                                        ?>
                                              </td>
                                              <td>
                                                <?php
                                                  $ures = sqlStatement("SELECT id, fname, lname, specialty FROM users " .
                                                      "WHERE active = 1 AND ( info IS NULL OR info NOT LIKE '%Inactive%' ) " .
                                                      "AND ( authorized = 1 OR ( username = '') ) " .
                                                      "ORDER BY lname, fname");
                                                  echo "<select name='form_rDOC' id='form_rDOC' title='" . xla('Every name in the address book appears here, not only physicians.') . "'>";
                                                  echo "<option value=''>" . xlt('Unassigned') . "</option>";
                                                  $got_selected = false;
                                                  while ($urow = sqlFetchArray($ures)) {
                                                      $uname = text($urow['lname'] . ' ' . $urow['fname']);
                                                      $optionId = attr($urow['id']);
                                                      echo "<option value='$optionId'";
                                                      if ($urow['id'] == $pat_data['ref_providerID']) {
                                                          echo " selected";
                                                          $got_selected = true;
                                                      }

                                                      echo ">$uname</option>";
                                                  }

                                                  if (!$got_selected && ($currvalue ?? '')) {
                                                      echo "<option value='" . attr($currvalue) . "' selected>* " . text($currvalue) . " *</option>";
                                                      echo "</select>";
                                                      echo " <span class='danger' title='" . xla('Please choose a valid selection from the list.') . "'>" . xlt('Fix this') . "!</span>";
                                                  } else {
                                                      echo "</select>";
                                                  }
                                                    ?>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td class="bold top"><?php echo xlt('Phone'); ?>:</td>
                                              <td>
                                                  <span id="pcp_phone"><?php echo text($pcp_data['phonew1'] ?? ''); ?></span>
                                                  <span id="pcp_phonew2"><?php if ($pcp_data['phonew2'] ?? '') {
                                                        echo "<br />" . text($pcp_data['phonew2']);} ?>
                                                  </span>
                                              </td>
                                              <td>
                                                  <span id="ref_phone"><?php echo text($ref_data['phonew1'] ?? ''); ?></span>
                                                  <span id="ref_phonew2"><?php if ($pcp_data['phonew2'] ?? null) {
                                                        echo "<br />" . text($pcp_data['phonew2']);} ?>
                                                  </span>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td class="bold top"><?php echo xlt('Fax'); ?>:</td>
                                              <td class="bold">
                                                    <?php
                                                    if (($pcp_data['fax'] ?? null) > '') {
                                                        // does the fax already exist?
                                                        $query    = "SELECT * FROM form_taskman WHERE TO_ID=? and PATIENT_ID=? and ENC_ID=?";
                                                        $FAX_PCP  =  sqlQuery($query, [$pat_data['providerID'],$pid,$encounter]);
                                                        if ($FAX_PCP['ID'] ?? '') { //it is here already, make them print and manually fax it.  Show icon
                                                            ?>
                                                            <span id='pcp_fax'><?php echo text($pcp_data['fax']); ?></span>
                                                            <span id='pcp_fax_info'>
                                                                 <a onclick="openNewForm('<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/controller.php?document&view&patient_id=<?php echo attr($pid); ?>&doc_id=<?php echo attr($FAX_PCP['DOC_ID']); ?>', 'PCP: Fax Report');"
                                                                    href='JavaScript:void(0);'
                                                                    title='<?php echo xla('View the Summary Report sent via Fax Server on') . "\t " . attr($FAX_PCP['COMPLETED_DATE']); ?>'>
                                                                  <i class='far fa-file-pdf fa-fw'></i></a>
                                                                  <i class='fas fa-redo fa-fw'
                                                                     title='<?php echo xla("Click to Re-Send this fax"); ?>'
                                                                     onclick="top.restoreSession(); create_task('<?php echo attr($pat_data['providerID']); ?>','Fax-resend','pcp'); return false;"></i>
                                                            </span> <?php
                                                        } else { ?>
                                                            <span id='pcp_fax'>
                                                                <a href="JavaScript:void(0);"
                                                                   onclick="top.restoreSession(); create_task('<?php echo attr($pat_data['providerID']); ?>','Fax','pcp'); return false;">
                                                                    <?php echo text($pcp_data['fax']); ?>
                                                                    <span id="status_Fax_pcp"><i class="fas fa-fax fa-fw"></i></span>
                                                                </a>&nbsp;&nbsp;
                                                            </span>
                                                            <span id='pcp_fax_info'></span>
                                                            <?php
                                                        }
                                                    } else { ?>
                                                        <span id="pcp_fax"></span>
                                                        <span id="pcp_fax_info"></span>
                                                    <?php } ?>
                                              </td>
                                              <td class="bold">
                                                  <?php if (($ref_data['fax'] ?? null) > '') {
                                                      // does the fax already exist?
                                                        $query    = "SELECT * FROM form_taskman WHERE TO_ID=? and PATIENT_ID=? and ENC_ID=?";
                                                        $FAX_REF  =  sqlQuery($query, [$pat_data['ref_providerID'],$pid,$encounter]);
                                                        if ($FAX_REF['ID'] ?? '') { //it is here already, make them print and manually fax it.  Show icon ?>
                                                             <span id='ref_fax'><?php echo text($ref_data['fax']); ?></span>
                                                             <span id='ref_fax_info'>
                                                                 <a onclick="openNewForm('<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/controller.php?document&view&patient_id=<?php echo attr($pid); ?>&doc_id=<?php echo attr($FAX_REF['DOC_ID']); ?>', 'Refer: Fax Report');"
                                                                    href='JavaScript:void(0);'
                                                                    title='<?php echo xla('View the Summary Report sent via Fax Server on') . "\t " . attr($FAX_REF['COMPLETED_DATE']); ?>'>
                                                                  <i class='far fa-file-pdf fa-fw'></i></a>
                                                                  <i class='fas fa-redo fa-fw'
                                                                     title='<?php echo xla("Click to Re-Send this fax"); ?>'
                                                                     onclick="top.restoreSession(); create_task('<?php echo attr($pat_data['ref_providerID']); ?>','Fax-resend','ref'); return false;"></i>
                                                              </span> <?php
                                                        } else { ?>
                                                             <span id='ref_fax'>
                                                                 <a href="JavaScript:void(0);" onclick="top.restoreSession(); create_task('<?php echo attr($pat_data['ref_providerID']); ?>','Fax','ref'); return false;">
                                                                    <?php echo text($ref_data['fax']); ?>
                                                                    <span id="status_Fax_ref"><i class="fas fa-fax fa-fw"></i></span>
                                                                </a>&nbsp;&nbsp;
                                                            </span>
                                                            <span id='ref_fax_info'></span>
                                                              <?php
                                                        }
                                                  } else { ?>
                                                      <span id="ref_fax"></span>
                                                      <span id="ref_fax_info"></span>
                                                  <?php } ?>
                                              </td>
                                          </tr>
                                          <tr>
                                              <td class="top bold"><?php echo xlt('Address'); ?>:</td>
                                              <td class="top">
                                                  <span id="pcp_address">
                                                        <?php
                                                        if (($pcp_data['organization'] ?? '') > '') {
                                                            echo text($pcp_data['organization']) . "<br />";
                                                        }
                                                        if (($pcp_data['street'] ?? '') > '') {
                                                            echo text($pcp_data['street']) . "<br />";
                                                        }
                                                        if (($pcp_data['streetb'] ?? '') > '') {
                                                            echo text($pcp_data['streetb']) . "<br />";
                                                        }
                                                        if (($pcp_data['city'] ?? '') > '') {
                                                            echo text($pcp_data['city']) . ", ";
                                                        }
                                                        if (($pcp_data['state'] ?? '') > '') {
                                                            echo text($pcp_data['state']) . " ";
                                                        }
                                                        if (($pcp_data['zip'] ?? '') > '') {
                                                            echo text($pcp_data['zip']) . "<br />";
                                                        }

                                                        if (($pcp_data['street2'] ?? '') > '') {
                                                            echo "<br />" . text($pcp_data['street2']) . "<br />";
                                                        }
                                                        if (($pcp_data['streetb2'] ?? '') > '') {
                                                            echo text($pcp_data['streetb2']) . "<br />";
                                                        }
                                                        if (($pcp_data['city2'] ?? '') > '') {
                                                            echo text($pcp_data['city2']) . ", ";
                                                        }
                                                        if (($pcp_data['state2'] ?? '') > '') {
                                                            echo text($pcp_data['state2']) . " ";
                                                        }
                                                        if (($pcp_data['zip2'] ?? '') > '') {
                                                            echo text($pcp_data['zip2']) . "<br />";
                                                        }
                                                        ?>
                                                  </span>
                                              </td>
                                              <td class="top">
                                                <span id="ref_address">
                                                    <?php
                                                    if (($ref_data['organization'] ?? null) > '') {
                                                        echo text($ref_data['organization']) . "<br />";
                                                    }
                                                    if (($ref_data['street'] ?? null) > '') {
                                                        echo text($ref_data['street']) . "<br />";
                                                    }
                                                    if (($ref_data['streetb'] ?? null) > '') {
                                                        echo text($ref_data['streetb']) . "<br />";
                                                    }
                                                    if (($ref_data['city'] ?? null) > '') {
                                                        echo text($ref_data['city']) . ", ";
                                                    }
                                                    if (($ref_data['state'] ?? null) > '') {
                                                        echo text($ref_data['state']) . " ";
                                                    }
                                                    if (($ref_data['zip'] ?? null) > '') {
                                                        echo text($ref_data['zip']) . "<br />";
                                                    }

                                                    if (($ref_data['street2'] ?? null) > '') {
                                                        echo "<br />" . text($ref_data['street2']) . "<br />";
                                                    }
                                                    if (($ref_data['streetb2'] ?? null) > '') {
                                                        echo text($ref_data['streetb2']) . "<br />";
                                                    }
                                                    if (($ref_data['city2'] ?? null) > '') {
                                                        echo text($ref_data['city2']) . ", ";
                                                    }
                                                    if (($ref_data['state2'] ?? null) > '') {
                                                        echo text($ref_data['state2']) . " ";
                                                    }
                                                    if (($ref_data['zip2'] ?? null) > '') {
                                                        echo text($ref_data['zip2']) . "<br />";
                                                    }
                                                    ?>
                                                </span>
                                              </td>
                                          </tr>
                                          <tr><td>&nbsp;</td></tr>
                                          <tr><td class="top bold"><?php echo xlt('Insurance'); ?>:</td><td><?php echo text($ins_coA); ?></td></tr>
                                            <?php if ((EyeFormData::text($ins_coB ?? '') !== '')) { ?>
                                          <tr><td class="top bold"><?php echo xlt('Secondary'); ?>:</td><td><?php echo text($ins_coB); ?></td></tr>
                                            <?php } ?>
                                          <tr><td class="top bold"><?php echo xlt('Pharmacy'); ?>:</td>
                                                <?php
                                                  $frow['data_type']    = "12";
                                                  $frow['form_id']      = 'EYE';
                                                  $frow['field_id']     = 'pharmacy_id';
                                                  $frow['list_id']      = 'pharmacy_id';
                                                  $frow['description']  = "Pharmacy";
                                                  echo "<td  colspan='2'>";
                                                  ob_start();
                                                  generate_form_field($frow, $pat_data['pharmacy_id']);
                                                  $select_pharm = ob_get_clean();
                                                  echo str_replace("form-control", "", $select_pharm);
                                                ?>
                                              </td><td class="top">
                                                  <button onclick="editScripts('<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/controller.php?prescription&list&pid=<?php echo attr($pat_data['pid']); ?>');"><?php echo xlt('eRx'); ?></button>
                                              </td></tr>
                                      </table>

                                      <div id="MATERIALS_TO_PRINT_wrap" class="mt-3">
                                          <div class="d-flex align-items-center justify-content-between mb-1">
                                              <label class="bold mb-0" for="MATERIALS_TO_PRINT"><?php echo xlt('Materials to Print'); ?>:</label>
                                              <button type="button" id="PRINT_MATERIALS" class="btn btn-secondary btn-sm">
                                                  <i class="fa fa-print"></i> <?php echo xlt('Print Text'); ?>
                                              </button>
                                          </div>
                                          <textarea name="MATERIALS_TO_PRINT" id="MATERIALS_TO_PRINT"
                                              class="form-control form-control-sm" rows="3"
                                              placeholder="<?php echo xla('Enter text or use a Phrase to populate'); ?>"
                                              style="box-sizing:border-box;width:100%;"><?php echo text($materialsToPrint); ?></textarea>
                                          <input type="hidden" name="MATERIALS_TEXT_INCLUDED" id="MATERIALS_TEXT_INCLUDED" value="<?php echo $materialsTextIncluded ? '1' : '0'; ?>">
                                          <div class="d-flex align-items-center justify-content-between mt-2 mb-1">
                                              <label class="bold mb-0" for="MATERIALS_HANDOUT_PICKER"><?php echo xlt('PDF Handouts'); ?>:</label>
                                              <?php if ($materialsHandoutCategoryId > 0) { ?>
                                                  <button type="button" id="ADD_MATERIALS_HANDOUT" class="btn btn-secondary btn-sm"
                                                      data-upload-url="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/controller.php?document&upload&patient_id=00&parent_id=' . $materialsHandoutCategoryId . '&'); ?>">
                                                      <i class="fa fa-plus"></i> <?php echo xlt('Add Practice PDF'); ?>
                                                  </button>
                                              <?php } ?>
                                          </div>
                                          <div class="input-group input-group-sm">
                                              <select id="MATERIALS_HANDOUT_PICKER" class="form-control">
                                                  <option value=""><?php echo xlt('Select a PDF handout'); ?></option>
                                                  <?php foreach ($materialsHandouts as $materialsHandout) {
                                                        $handoutName = trim(EyeFormData::text($materialsHandout['name'] ?? ''));
                                                        if ($handoutName === '') {
                                                            $handoutName = basename(EyeFormData::text($materialsHandout['url'] ?? ''));
                                                        }
                                                        ?>
                                                      <option value="<?php echo attr($materialsHandout['id']); ?>"
                                                          data-patient-id="<?php echo attr($materialsHandout['foreign_id']); ?>"><?php echo text($handoutName); ?></option>
                                                  <?php } ?>
                                              </select>
                                              <div class="input-group-append">
                                                  <button type="button" id="OPEN_MATERIALS_HANDOUT" class="btn btn-secondary">
                                                      <i class="far fa-file-pdf"></i> <?php echo xlt('Add PDF'); ?>
                                                  </button>
                                              </div>
                                          </div>
                                          <input type="hidden" name="MATERIALS_HANDOUT_IDS" id="MATERIALS_HANDOUT_IDS" value="<?php echo attr(json_encode($materialsHandoutIds, JSON_THROW_ON_ERROR)); ?>">
                                          <?php
                                            $materialsTextSummary = trim(EyeFormData::text(preg_replace('/\s+/', ' ', EyeFormData::text($materialsToPrint))));
                                            if (strlen($materialsTextSummary) > 90) {
                                                $materialsTextSummary = substr($materialsTextSummary, 0, 87) . '...';
                                            }
                                            ?>
                                          <div id="MATERIALS_ADDED_LIST" class="mt-2">
                                              <div class="bold mb-1"><?php echo xlt('Added to Report'); ?>:</div>
                                              <div id="MATERIALS_ADDED_TEXT" class="align-items-center justify-content-between border rounded px-2 py-1 mb-1"
                                                  style="display:<?php echo $materialsTextIncluded ? 'flex' : 'none'; ?>;">
                                                  <span><i class="fa fa-file-alt fa-fw"></i> <b><?php echo xlt('Text'); ?>:</b>
                                                      <span id="MATERIALS_ADDED_TEXT_SUMMARY"><?php echo text($materialsTextSummary); ?></span></span>
                                                  <button type="button" id="REMOVE_MATERIALS_TEXT" class="btn btn-link btn-sm text-danger p-0"
                                                      title="<?php echo xla('Remove text from the report'); ?>"><i class="fa fa-times"></i></button>
                                              </div>
                                              <div id="MATERIALS_ADDED_PDFS"></div>
                                              <template id="MATERIALS_PDF_ROW">
                                              <div class="d-flex align-items-center justify-content-between border rounded px-2 py-1 mb-1">
                                                  <span><i class="far fa-file-pdf fa-fw"></i> <b><?php echo xlt('PDF'); ?>:</b>
                                                      <span class="materials-pdf-name"></span></span>
                                                  <span class="text-nowrap ml-2">
                                                      <button type="button" data-action="open" class="btn btn-link btn-sm p-0 mr-2"
                                                          title="<?php echo xla('Open the added PDF'); ?>" aria-label="<?php echo xla('Open the added PDF'); ?>"><i class="fa fa-external-link-alt"></i></button>
                                                      <button type="button" data-action="print" class="btn btn-link btn-sm p-0 mr-2"
                                                          title="<?php echo xla('Print the added PDF'); ?>" aria-label="<?php echo xla('Print the added PDF'); ?>"><i class="fa fa-print" aria-hidden="true"></i></button>
                                                      <button type="button" data-action="remove" class="btn btn-link btn-sm text-danger p-0"
                                                          title="<?php echo xla('Remove PDF from the report'); ?>" aria-label="<?php echo xla('Remove PDF from the report'); ?>"><i class="fa fa-times"></i></button>
                                                  </span>
                                              </div>
                                              </template>
                                          </div>
                                          <div class="mt-3" id="MATERIALS_REPORT_DOCUMENTS">
                                              <div class="bold mb-1"><?php echo xlt('Encounter documents'); ?></div>
                                              <small class="text-muted d-block mb-1"><?php echo xlt('PDFs and images tagged to this encounter are included automatically in the report.'); ?></small>
                                              <?php foreach ($materialsReportDocuments as $document) {
                                                    if (EyeFormData::integer($document['encounter_id'] ?? 0) !== $encounter) {
                                                        continue; } ?>
                                                  <div><?php echo text($document['name'] ?? ''); ?></div>
                                              <?php } ?>
                                          </div>
                                          <?php if (($materialsHandouts === [])) { ?>
                                              <small class="text-muted"><?php echo xlt('No practice PDFs have been added yet. Use Add Practice PDF above; new uploads appear the next time the Eye Form is opened.'); ?></small>
                                          <?php } else { ?>
                                              <small class="text-muted"><?php echo xlt('Practice PDFs are stored in Documents under Patient Education / Handouts. New uploads appear the next time the Eye Form is opened.'); ?></small>
                                          <?php } ?>
                                      </div>
                                  </div>
                              </dd>
                          </dl>
                      </div>
                  </div>
                  </div>
                </div>
              </div>
              <!-- END IMP/PLAN -->
            <!-- end form_container for the main body of the form -->
          </div>
          <!-- end Layer1 -->

        </form>
        <!-- end form -->
      </div>    <!-- end Layer3 -->
    </div>     <!-- end page wrapper -->
    <?php
    if ($display != "fullscreen") {
        // trial fullscreen will lead to tablet versions and bootstrap menu overhaul
        // this function is in php/eye_mag_functions.php
        menu_overhaul_bottom($pid, $encounter);
    }
    ?>
  <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/jquery-panelslider/jquery.panelslider.min.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
  <script>
        /**
         * Dilation medication names are practice-wide and drawn server-side, so the editor runs
         * in a modal and the labels here (current visit and PRIORS) are rewritten in place:
         * on save via BroadcastChannel, and again whenever the modal closes (X, Close, Esc).
         */
        var eyeMagDilationUrl = <?php echo js_escape(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/eye_mag/dilation_meds.php'); ?>;
        /** Update current-visit and prior-visit dilation labels from the practice medication titles. */
        function eyeMagApplyDilationTitles(titles) {
            Object.keys(titles || {}).forEach(function (field) {
                var title = String(titles[field]);
                var chars = Array.from(title);
                // Same width as the server's mb_strimwidth($title, 0, 15, '…').
                var label = chars.length > 15 ? chars.slice(0, 14).join('') + '…' : title;
                ['DIL_', 'PRIORS_DIL_'].forEach(function (prefix) {
                    document.querySelectorAll('label[for="' + prefix + field + '"]').forEach(function (el) {
                        el.textContent = label;
                        el.title = title;
                    });
                });
            });
        }
        /** Fetch the latest practice dilation titles after the medication editor closes. */
        function eyeMagRefreshDilationTitles() {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') top.restoreSession();
            fetch(eyeMagDilationUrl + '?format=json', {credentials: 'same-origin'})
                .then(function (response) { return response.ok ? response.json() : null; })
                .then(function (result) { if (result) eyeMagApplyDilationTitles(result.titles); })
                .catch(function () {});
        }
        /** Open the practice dilation-medication editor and refresh its labels when it closes. */
        function eyeMagOpenDilationEditor() {
            dlgopen(eyeMagDilationUrl, 'eye_dilation_meds', 'modal-md', 520, '', <?php echo xlj('Dilation Medications'); ?>, {
                type: 'iframe',
                sizeHeight: 'auto',
                allowDrag: true,
                onClosed: 'eyeMagRefreshDilationTitles'
            });
            return false;
        }
        if ('BroadcastChannel' in window) {
            /** Apply practice dilation-title updates broadcast by the medication editor. */
            new BroadcastChannel('eye_mag_dilation_meds').onmessage = function (event) {
                eyeMagApplyDilationTitles(event.data);
            };
        }

        function openNewForm(sel, label) {
            top.restoreSession();
            FormNameValueArray = sel.split('formname=');
            if(FormNameValueArray[1] == 'newpatient' )
            {
                parent.frames[0].location.href = sel;
            }
            else
            {
                parent.twAddFrameTab('enctabs', label, sel);
            }
        }
        /**
         * Function to add a CODE to an IMPRESSION/PLAN item
         * This is for callback by the find-code popup in IMPPLAN area.
         * Appends to or erases the current list of diagnoses.
         */
        var impPlanCodeSearchSignature = '';
        /** Identify the diagnosis while a code-search dialog is open. */
        function impPlanCodeSignature(item) {
            return JSON.stringify([item.title || '', item.plan || '', item.PMSFH_link || '', item.code || '']);
        }
        function set_related(codetype, code, selector, codedesc) {
            //target is the index of IMPRESSION[index].code we are searching for.
            if (!obj.IMPPLAN_items || !obj.IMPPLAN_items[IMP_target]
                || impPlanCodeSignature(obj.IMPPLAN_items[IMP_target]) !== impPlanCodeSearchSignature) {
                return <?php echo xlj('This diagnosis is no longer available. Open the code search again.'); ?>;
            }
            code = String(code || '').trim();
            var span = document.getElementById('CODE_'+IMP_target);
            if (span && 'textContent' in span) {
                span.textContent = code;
            } else if (span) {
                span.innerText = code;
            }
            $('#CODE_'+IMP_target).attr('title',codetype + ':' + code + ' ('+codedesc+')');

            obj.IMPPLAN_items[IMP_target].code = code;
            obj.IMPPLAN_items[IMP_target].codetype = codetype;
            obj.IMPPLAN_items[IMP_target].codedesc = codedesc;
            obj.IMPPLAN_items[IMP_target].codetext = codetype + ':' + code + ' ('+codedesc+')';
            // This lists the text for the CODE at the top of the PLAN_
            // It is already there on mouseover the code itself and is printed in reports//faxes, so it was removed here
            //  obj.IMPPLAN_items[IMP_target].plan = codedesc+"\r"+obj.IMPPLAN_items[IMP_target].plan;

            if (obj.IMPPLAN_items[IMP_target].PMSFH_link > '') {
                var data = obj.IMPPLAN_items[IMP_target].PMSFH_link.match(/(.*)_(.*)/);
                if (data && ((data[1] == "POH")||(data[1] == "PMH")) && obj.PMSFH && obj.PMSFH[data[1]] && obj.PMSFH[data[1]][data[2]]) {
                    obj.PMSFH[data[1]][data[2]].code= code;
                    obj.PMSFH[data[1]][data[2]].codetype = codetype;
                    obj.PMSFH[data[1]][data[2]].codedesc = codedesc;
                    obj.PMSFH[data[1]][data[2]].description = codedesc;
                    obj.PMSFH[data[1]][data[2]].diagnosis = codetype + ':' + code;
                    obj.PMSFH[data[1]][data[2]].codetext = codetype + ':' + code + ' ('+codedesc+')';
                    build_DX_list(obj);
                    update_PMSFH_code(obj.PMSFH[data[1]][data[2]].issue,codetype + ':' +code);
                }
            }
            store_IMPPLAN(obj.IMPPLAN_items,'1');
        }
        <?php require_once(OEGlobalsBag::getInstance()->getSrcDir() . "/restoreSession.php");
        ?>
        // AI-generated code start (GitHub Copilot) - Refactored to use URLSearchParams
        function dopclick(id) {
            <?php if (($thisauth ?? '') != 'write') : ?>
            const params = new URLSearchParams({
                thistype: id,
                issue: '0'
            });
            dlgopen('../../patient_file/summary/a_issue.php?' + params.toString(), '_blank', 550, 400,  '', <?php echo xlj('Issues'); ?> );
            <?php else : ?>
            alert(<?php echo xlj('You are not authorized to add/edit issues'); ?>);
            <?php endif; ?>
        }
        /** Open the dispense-prescription dialog for the selected refraction and current lens type. */
        function doscript(type,id,encounter,rx_number) {
            let selectedRxType = document.querySelector('input[name="RX_TYPE_1"]:checked');
            let rxType = selectedRxType ? selectedRxType.value : undefined;
            const params = new URLSearchParams({
                encounter: encounter,
                form_id: <?php echo js_escape($form_id); ?>,
                id: id,
                REFTYPE: type,
                rx_number: rx_number,
                rx_type: rxType
            });
            dlgopen('../../forms/eye_mag/SpectacleRx.php?' + params.toString(), '_blank', 860, 700,'', <?php echo xlj('Dispense Rx'); ?>);
        }

        function dispensed(pid) {
            const params = new URLSearchParams({
                pid: pid,
                dispensed: '1'
            });
            dlgopen('../../forms/eye_mag/SpectacleRx.php?' + params.toString(), '_blank', 560, 590, '', <?php echo xlj('Rx History'); ?>);
                    }
        // AI-generated code end
                    // This invokes the find-code popup.
                    function sel_diagnosis(target,term) {
                        if (target =='') {
                            target = "0";
                        }
                        IMP_target = target;
                        if (!obj.IMPPLAN_items || !obj.IMPPLAN_items[target]) return;
                        impPlanCodeSearchSignature = impPlanCodeSignature(obj.IMPPLAN_items[target]);
                        <?php
                        if (($irow['type'] ?? null) == 'PMH') { //or POH
                            ?>
            // AI-generated code (GitHub Copilot) - Refactored to use URLSearchParams
            const searchParams = new URLSearchParams({
                search_term: term,
                codetype: <?php echo js_escape(collect_codetypes("medical_problem", "csv")); ?>,
                default: 'ICD10'
            });
            dlgopen('<?php echo OEGlobalsBag::getInstance()->get('rootdir') ?>/patient_file/encounter/find_code_popup.php?' + searchParams.toString(), '_blank', 600, 400,'', <?php echo xlj('Code Search'); ?>);
                            <?php
                        } else {
                            ?>
                        // AI-generated code (GitHub Copilot) - Refactored to use URLSearchParams
                        const searchParams = new URLSearchParams({
                            search_term: term,
                            codetype: <?php echo js_escape(collect_codetypes("diagnosis", "csv")); ?>,
                            default: 'ICD10'
                        });
                        dlgopen('<?php echo OEGlobalsBag::getInstance()->get('rootdir') ?>/patient_file/encounter/find_code_popup.php?' + searchParams.toString(), '_blank', 600, 400, '', <?php echo xlj('Code Search'); ?>);
                            <?php
                        }
                        ?>
        }

        var obj =[];
        <?php
        //also add in any obj.Clinical data if the form was already opened
        $codes_found = start_your_engines(EyeFormData::row($encounter_data));
        if ($codes_found) { ?>
        obj.Clinical = [<?php echo json_encode($codes_found[0] ?? ''); ?>];
            <?php
        } ?>

        var base = '<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>';
    </script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/shorthand_eye.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <script>
    // Translations for the My Phrases Builder (dotphrases.js).  Keys are
    // read by dpT() with English fallbacks; %KEY%/%N% are placeholders.
    window.eyeMagDpT = {
        builder_title: <?php echo xlj('My Phrases Builder'); ?>,
        close: <?php echo xlj('Close'); ?>,
        cancel: <?php echo xlj('Cancel'); ?>,
        confirm: <?php echo xlj('Confirm'); ?>,
        create: <?php echo xlj('Create'); ?>,
        create_new: <?php echo xlj('Create new'); ?>,
        import: <?php echo xlj('Import'); ?>,
        search_placeholder: <?php echo xlj('Search name, phrase, field, or creator'); ?>,
        col_name: <?php echo xlj('Name'); ?>,
        col_my_phrase: <?php echo xlj('My Phrase'); ?>,
        col_zones: <?php echo xlj('Zones'); ?>,
        col_fields: <?php echo xlj('Input fields'); ?>,
        col_contents: <?php echo xlj('Contents'); ?>,
        col_creator: <?php echo xlj('Creator'); ?>,
        col_actions: <?php echo xlj('Actions'); ?>,
        no_matches: <?php echo xlj('No phrases match your search.'); ?>,
        deploy: <?php echo xlj('Deploy'); ?>,
        deploy_title: <?php echo xlj('Copy the values of this phrase into the chart'); ?>,
        import_title: <?php echo xlj('Copy as a private phrase'); ?>,
        edit: <?php echo xlj('Edit'); ?>,
        edit_title: <?php echo xlj('Edit this phrase'); ?>,
        share: <?php echo xlj('Share'); ?>,
        unshare: <?php echo xlj('Unshare'); ?>,
        share_title: <?php echo xlj('Make this phrase available to all users'); ?>,
        unshare_title: <?php echo xlj('Make this copy private again'); ?>,
        delete: <?php echo xlj('Delete'); ?>,
        delete_title: <?php echo xlj('Delete this phrase'); ?>,
        delete_confirm: <?php echo xlj('Delete phrase %KEY%? This cannot be undone.'); ?>,
        action_failed: <?php echo xlj('Action failed.'); ?>,
        request_failed: <?php echo xlj('The request could not be completed.'); ?>,
        delete_failed: <?php echo xlj('Delete failed.'); ?>,
        save_failed: <?php echo xlj('Save failed.'); ?>,
        back_title: <?php echo xlj('Back to all phrases'); ?>,
        all_phrases: <?php echo xlj('All phrases'); ?>,
        name: <?php echo xlj('Name:'); ?>,
        my_phrase: <?php echo xlj('My Phrase:'); ?>,
        toggle_fields: <?php echo xlj('Toggle Fields:'); ?>,
        single: <?php echo xlj('Single'); ?>,
        multiple: <?php echo xlj('Multiple'); ?>,
        sections: <?php echo xlj('Sections'); ?>,
        complete_fields: <?php echo xlj('Complete the fields to save'); ?>,
        no_sections: <?php echo xlj('Turn on a section to capture its fields.'); ?>,
        save_changes: <?php echo xlj('Save changes'); ?>,
        create_phrase: <?php echo xlj('Create phrase'); ?>,
        enter_key: <?php echo xlj('Enter a phrase key.'); ?>,
        need_value: <?php echo xlj('Include at least one field with a value.'); ?>,
        enter_text: <?php echo xlj('Enter expansion text.'); ?>,
        import_intro: <?php echo xlj('Shared phrases from other users. Import copies them as your own private phrase you can then edit and improve.'); ?>,
        no_shared: <?php echo xlj('No shared phrases from other users.'); ?>,
        import_failed: <?php echo xlj('Import failed.'); ?>,
        shared: <?php echo xlj('Shared'); ?>,
        by_user: <?php echo xlj('by user'); ?>,
        built_in: <?php echo xlj('Built-in'); ?>,
        single_text: <?php echo xlj('Single text field'); ?>,
        empty_fields: <?php echo xlj('No fields'); ?>,
        variables_help: <?php echo xlj('Variables - drag or double-click to insert'); ?>,
        var_patient_name: <?php echo xlj('Patient name'); ?>,
        var_first_name: <?php echo xlj('First name'); ?>,
        var_last_name: <?php echo xlj('Last name'); ?>,
        var_dob: <?php echo xlj('Date of birth'); ?>,
        var_age: <?php echo xlj('Age'); ?>,
        var_pronoun: <?php echo xlj('Pronoun'); ?>,
        var_provider: <?php echo xlj('Provider'); ?>,
        var_visit_date: <?php echo xlj('Visit date'); ?>,
        no_fields: <?php echo xlj('The phrase %KEY% has no fields to deploy.'); ?>,
        deployed: <?php echo xlj('Deployed %KEY% - %N% field(s) written to chart.'); ?>
    };
    </script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/dotphrases.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/shortcut.js-2-01-B/shortcut.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <script>
      if (window.jQuery && typeof window.jQuery.fn.draggable !== 'function') {
          document.write('<script src="' + <?php echo json_encode(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/' . $form_folder . '/js/jquery-ui-1-11-4/jquery-ui.min.js?v=' . OEGlobalsBag::getInstance()->getString('v_js_includes')); ?> + '"><\/script>');
      }
    </script>
    <?php require __DIR__ . '/php/neuro_pattern_strings.php'; ?>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/neuro_patterns.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;overaction=1"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/eye_base.php?enc=<?php echo attr($encounter); ?>&providerID=<?php echo attr($provider_id); ?>&v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;feedback=16"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/visual_acuity_history.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <script>
      window.eyeMagDocumentNotesStrings = {
        enterPatientMaterial: <?php echo xlj('Enter patient material text before adding it.'); ?>,
        materialsSaveFailed: <?php echo xlj('The report selection could not be saved. Please try again.'); ?>,
        allowPopups: <?php echo xlj('Allow pop-ups to print the PDF handout.'); ?>,
        selectHandout: <?php echo xlj('Select a PDF handout first.'); ?>,
        unavailableHandout: <?php echo xlj('Unavailable PDF'); ?>,
        noPdfs: <?php echo xlj('No PDFs are available in Patient Education / Handouts.'); ?>,
        uploadDocument: <?php echo xlj('Upload a document before adding notes.'); ?>,
        done: <?php echo xlj('Done'); ?>,
        materialsToPrint: <?php echo xlj('Materials to Print'); ?>,
        addPracticeHandout: <?php echo xlj('Add Practice PDF Handout'); ?>,
        patientEducationHandout: <?php echo xlj('Patient Education Handout'); ?>,
        printPdfHandout: <?php echo xlj('Print PDF Handout'); ?>,
        pdfPrintHelp: <?php echo xlj('If the print dialog does not open, use the PDF viewer’s Print button.'); ?>,
        pdfHandoutToPrint: <?php echo xlj('PDF handout to print'); ?>
      };
    </script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/document_notes.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;report-documents=5"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/canvasdraw.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;touch=5"></script>
    <script>
      window.eyeMagDrawingStrings = {
        libraryTitle: <?php echo xlj('Draw Library: {zone}'); ?>,
        zoneHpi: <?php echo xlj('HPI'); ?>,
        zonePmh: <?php echo xlj('PMH'); ?>,
        zoneExternal: <?php echo xlj('External'); ?>,
        zoneAnterior: <?php echo xlj('Anterior Segment'); ?>,
        zoneRetina: <?php echo xlj('Retina'); ?>,
        zoneLargeRetina: <?php echo xlj('Large Retina'); ?>,
        zoneNeuro: <?php echo xlj('Neuro'); ?>,
        zoneImpressionPlan: <?php echo xlj('Impression/Plan'); ?>,
        saveAsTitle: <?php echo xlj('Save As · {zone}'); ?>,
        deleteOverlayConfirm: <?php echo xlj('Delete “{name}” from Saved overlays?'); ?>,
        deleteNamedOverlay: <?php echo xlj('Delete {name}'); ?>,
        renameNamedOverlay: <?php echo xlj('Rename {name}'); ?>,
        includeBackground: <?php echo xlj('Include background'); ?>,
        selectedAnnotationOnly: <?php echo xlj('Selected annotation only'); ?>,
        drawingUnavailable: <?php echo xlj('This drawing is unavailable.'); ?>,
        imageSaveFailed: <?php echo xlj('The image could not be saved.'); ?>,
        close: <?php echo xlj('Close'); ?>,
        drawingLoading: <?php echo xlj('Please wait for this drawing to finish loading.'); ?>,
        replaceDrawingConfirm: <?php echo xlj('Replace the current drawing and annotations with this background?'); ?>,
        imageUnavailable: <?php echo xlj('This image is no longer available.'); ?>,
        savedOverlays: <?php echo xlj('Saved overlays'); ?>,
        backgrounds: <?php echo xlj('Backgrounds'); ?>,
        insertOverlay: <?php echo xlj('Insert overlay'); ?>,
        useBackground: <?php echo xlj('Use as background'); ?>,
        setDefault: <?php echo xlj('Set my default'); ?>,
        shareCopy: <?php echo xlj('Share a copy'); ?>,
        shareSelected: <?php echo xlj('Share with selected users'); ?>,
        shareImageWith: <?php echo xlj('Share a copy of “{name}” with:'); ?>,
        noShareUsers: <?php echo xlj('No other active users are available.'); ?>,
        searchLibrary: <?php echo xlj('Search images'); ?>,
        noLibraryMatches: <?php echo xlj('No images match your search.'); ?>,
        chooseShareUser: <?php echo xlj('Select at least one user.'); ?>,
        copiesShared: <?php echo xlj('Copies shared: {count}.'); ?>,
        shareFailed: <?php echo xlj('Could not share with: {users}.'); ?>,
        renameOverlay: <?php echo xlj('Rename saved overlay'); ?>,
        saveName: <?php echo xlj('Save name'); ?>,
        cancel: <?php echo xlj('Cancel'); ?>,
        enterOverlayName: <?php echo xlj('Enter a name for this overlay.'); ?>,
        overlayRenamed: <?php echo xlj('Overlay renamed.'); ?>,
        overlayDeleted: <?php echo xlj('Overlay deleted.'); ?>,
        addImage: <?php echo xlj('Add an image'); ?>,
        imageFileHint: <?php echo xlj('JPEG or PNG image, up to 2 MB'); ?>,
        imageName: <?php echo xlj('Image name'); ?>,
        saveImage: <?php echo xlj('Save image'); ?>,
        myDefault: <?php echo xlj('My default'); ?>,
        deleteOverlay: <?php echo xlj('Delete saved overlay'); ?>,
        rename: <?php echo xlj('Rename'); ?>,
        emptyOverlays: <?php echo xlj('Use Save As below the canvas to save an overlay here.'); ?>,
        annotationsUnavailable: <?php echo xlj('Image annotations are unavailable.'); ?>,
        defaultSaved: <?php echo xlj('Your default is saved for future drawings in this zone.'); ?>,
        chooseImageAndName: <?php echo xlj('Choose an image and enter its name.'); ?>,
        imageSaved: <?php echo xlj('Image saved.'); ?>,
        loading: <?php echo xlj('Loading…'); ?>,
        imagePrepareFailed: <?php echo xlj('The image could not be prepared.'); ?>,
        imageToSave: <?php echo xlj('Image to save'); ?>,
        cropKeyboardHint: <?php echo xlj('Crop preview. Arrow keys move the selection; Shift and arrow keys resize it; Enter applies; Escape cancels.'); ?>,
        crop: <?php echo xlj('Crop'); ?>,
        resetCrop: <?php echo xlj('Reset crop'); ?>,
        cropHint: <?php echo xlj('Drag to select an area, then Apply crop.'); ?>,
        name: <?php echo xlj('Name'); ?>,
        saveAs: <?php echo xlj('Save As'); ?>,
        applyCrop: <?php echo xlj('Apply crop'); ?>,
        flattenedBackground: <?php echo xlj('This saved canvas includes its background. Select an annotation to save it separately.'); ?>,
        previewPrepareFailed: <?php echo xlj('The preview could not be prepared.'); ?>,
        enterImageName: <?php echo xlj('Enter a name for this image.'); ?>,
        invalidSavedImageUrl: <?php echo xlj('The saved image URL is invalid.'); ?>,
        chooseSavedImage: <?php echo xlj('Choose an image from the saved drawing library.'); ?>,
        savedImageOpenFailed: <?php echo xlj('The saved drawing image could not be opened.'); ?>,
        text: <?php echo xlj('Text'); ?>,
        editImageText: <?php echo xlj('Edit image text'); ?>,
        selectObjectToSave: <?php echo xlj('Select an object to save.'); ?>
      };
    </script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/public/assets/konva/konva.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/konva_overlay.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;overaction=3&amp;pencil=3"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/drawing_library.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;dialog=6"></script>
    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo $form_folder; ?>/js/drawing_fullscreen.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;fullscreen=5"></script>
    <div id="right-panel" name="right-panel" class="panel_side" >
      <div class="text-center" style="margin-top: 10px;">
        <span class="fa fa-file-alt" id="PANEL_TEXT" name="PANEL_TEXT"></span>
        <span class="fa fa-database" id="PANEL_QP" name="PANEL_QP"></span>
        <span class="fa fa-paint-brush" id="PANEL_DRAW" name="PANEL_DRAW"></span>
        <span class="fa fa-user-md fa-sm" name="Shorthand_kb"></span>
        <span class="fa fa-times" id="close-panel-bt"></span>
      </div>
      <div id="right_panel_refresh" data-role="panel" name="right_panel_refresh">
        <?php
        // We are building the panel bar with the patient medical info
        // Since the "lists" table has a "subtype" field now
        // each section could be customized, like SOCHx, subtype "smoking"
        // However openEMR stores most of this SocHx data in the layout_options table with
        // the form_id='HIS' and group_name='4Lifestyle' fields.
        // So we need to conform and pull this information out of the current "History" fields.
        // We do this in the eye_mag_functions.php file by creating a new array $PMSFH
        // pulling in the issues, Social History, FH and ROS into one place.
        // Eye Form uses $PMSFH to build two display options:
        // 1. PMH_QP (square panel)
        //      - function display_PRIOR_section("PMSFH",$id,$id,$pid) in php/eye_mag_functions.php
        //      - creates/populates the PMSFH values to the right of the PMH zone, in the PMH_2: QP zone.
        // 2. Right Panel
        //      - function show_PMSFH_panel($PMSFH) in php/eye_mag_functions.php
        //      - creates/populates the right panel NavBar
        echo $output_PMSFH_panel = show_PMSFH_panel($PMSFH);
        ?>
      </div>
    </div>
    <script>
      $('#left-panel-link').panelslider({side: 'left', clickClose: false, duration: 600, easingOpen: 'easeInBack', easingClose: 'easeOutBack'});
      $('#right-panel-link').panelslider({side: 'right', clickClose: false, duration: 600, easingOpen: 'easeInBack', easingClose: 'easeOutBack'});
      $('#right-panel-link_2').panelslider({side: 'right', clickClose: false, duration: 600, easingOpen: 'easeInBack', easingClose: 'easeOutBack'});
      $('#close-panel-bt').click(function() {
      $.panelslider.close();
      });
        <?php
        if (($PANEL_RIGHT ?? null) > '0') { ?>
          $("#right-panel-link").trigger("click");
            <?php
        }
        ?>

        document.addEventListener('DOMContentLoaded', function() {
            document.addEventListener('dblclick', function(event) {
                const target = event.target;
                // Only for textarea or text input (skip elements with class 'skip-template-editor')
                if (target.matches('textarea') || (target.matches('input[type="text"]') && !target.classList.contains('skip-template-editor'))) {
                    let context = target.nodeName === 'TEXTAREA' ? target.dataset.textcontext || '' : 'Sentence';
                    // Call the same CustomTemplateApi function
                    doTemplateEditor(target, event, context);
                }
            });
        });
    </script>
  </body>
</html>
