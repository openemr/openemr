<?php

/**
 * forms/eye_mag/save.php
 *
 * This saves the submitted data.
 *  Forms: new and updates
 *  User preferences for displaying the form as the user desires.
 *    Each time a form is used, layout choices auto-change preferences.
 *  Retrieves old records so the user can flip through old values within this form,
 *    ideally with the intent that the old data can be carried forward.
 *    Yeah, gotta write that carry forward stuff yet.  Next week it'll be done?
 *  HTML5 Canvas images the user draws.
 *    For now we have one image per section
 *    I envision a user definable image they can upload to draw on and name such as
 *    A face image to draw injectable location/dosage for fillers or botulinum toxins.
 *    Ideally this concept when it comes to fruition will serve as a basis for any specialty image form
 *    to be used.  Upload image, drop widget and save it...
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ray Magauran <rmagauran@gmail.com>
 * @copyright Copyright (c) 2016- Raymond Magauran <rmagauran@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

$table_name = "form_eye_mag";
$form_name = "eye_mag";
$form_folder = "eye_mag";


require_once(__DIR__ . "/../../globals.php");

use Mpdf\Mpdf;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\BC\Utilities;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\FeeSheetChargeLookup;
use OpenEMR\Billing\HcpcsDrugDefaults;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\EyeMag\CodeTypeResolver;
use OpenEMR\Forms\EyeMag\CopyMode;
use OpenEMR\Forms\EyeMag\EyeFormData;
use OpenEMR\Forms\EyeMag\FamilyHistory;
use OpenEMR\Forms\EyeMag\FeeSheetLine;
use OpenEMR\Forms\EyeMag\PmsfhPanel;
use OpenEMR\Forms\EyeMag\SqlFragment;
use OpenEMR\Forms\EyeMag\Zone;
use OpenEMR\Pdf\Config_Mpdf;
use OpenEMR\Services\PatientIssuesService;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_append_report_materials;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_prior_refractions;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_report_filename;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_save_materials;
use function OpenEMR\Forms\EyeMag\Drawing\eye_mag_drawing_background_key_valid;

$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
require_once("php/" . $form_name . "_functions.php");
require_once($srcdir . "/../controllers/C_Document.class.php");
require_once($srcdir . "/documents.php");
require_once($srcdir . "/options.inc.php");
require_once($srcdir . "/report.inc.php");

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid');

// Captured here, at the top, because the form-save paths below rewrite $_POST
// and $_REQUEST in place as they normalize fields. Reading the request through
// this object gets the values the browser actually sent.
$request = CurrentRequest::get();
$posted = $request->request->all();
$input = array_replace($request->query->all(), $posted);

// Validate the mode before any downstream branch (lock flow, ACL check,
// mutation dispatch) runs. An unrecognized mode has no valid dispatch target
// and must not enter the pre-dispatch flow -- reject early.
//
// An absent mode is allowed: several eye_mag AJAX endpoints send no mode and
// dispatch on their own parameter instead (AJAX_PREFS, canvas, copy/copy-forward).
// All of them run after the ACL check below, so they are gated the same way the
// moded paths are.
$requestMode = $request->request->get('mode', $request->query->get('mode', ''));
$allowedModes = ['new', 'update', 'retrieve', 'show_PDF'];
if ($requestMode !== '' && !in_array($requestMode, $allowedModes, true)) {
    AccessDeniedHelper::denyWithTemplate("Unsupported mode for Eye Form Save", xl("Eye Form"));
}

// Update-mode mutations require write access; addonly is insert-only and only
// applies to the new-mode path that creates a new form row.
$requiredAccess = $requestMode === 'update' ? 'write' : ['write', 'addonly'];
if (!AclMain::aclCheckCore('patients', 'med', '', $requiredAccess)) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/med: Eye Form Save", xl("Eye Form"));
}

$is92060Selection = ($posted['action'] ?? '') === 'set_92060';
if (($posted['action'] ?? '') === 'store_IMPPLAN') {
    $planPatient = EyeFormData::identifier($session->get('pid'));
    $planEncounter = EyeFormData::identifier($session->get('encounter'));
    $planForm = EyeFormData::identifier($posted['form_id'] ?? null);
    $planToken = $posted['csrf_token_form'] ?? null;
    if (!$request->isMethod('POST') || $requestMode !== 'update' || !is_string($planToken)
        || !CsrfUtils::verifyCsrfToken($planToken, $session)) {
        http_response_code(403);
        exit;
    }
    if (!$planPatient || !$planEncounter || !$planForm
        || EyeFormData::identifier($posted['encounter'] ?? null) !== $planEncounter
        || !QueryUtils::querySingleRow(
            "SELECT form_id FROM forms WHERE form_id=? AND pid=? AND encounter=? AND formdir='eye_mag' AND deleted=0 LIMIT 1",
            [$planForm, $planPatient, $planEncounter]
        )) {
        http_response_code(404);
        exit;
    }
}
if ($is92060Selection) {
    $selectionPatient = EyeFormData::identifier($session->get('pid'));
    $selectionEncounter = EyeFormData::identifier($session->get('encounter'));
    $selectionForm = EyeFormData::identifier($posted['form_id'] ?? null);
    $selectionValue = $posted['selected'] ?? null;
    $token = $posted['csrf_token_form'] ?? null;
    if ($requestMode !== 'update' || !is_string($token) || !CsrfUtils::verifyCsrfToken($token, $session)
        || (!AclMain::aclCheckCore('encounters', 'coding_a', '', 'write') && !AclMain::aclCheckCore('encounters', 'coding', '', 'write'))) {
        http_response_code(403);
        exit;
    }
    if (!$selectionPatient || !$selectionEncounter || !$selectionForm || !in_array($selectionValue, ['0', '1'], true)
        || EyeFormData::identifier($_REQUEST['form_id'] ?? null) !== $selectionForm
        || EyeFormData::identifier($posted['encounter'] ?? null) !== $selectionEncounter) {
        http_response_code(400);
        exit;
    }
    $selectionOwner = QueryUtils::querySingleRow(
        "SELECT form_id FROM forms WHERE form_id=? AND pid=? AND encounter=? AND formdir='eye_mag' AND deleted=0 LIMIT 1",
        [$selectionForm, $selectionPatient, $selectionEncounter]
    );
    if (!$selectionOwner) {
        http_response_code(404);
        exit;
    }
}

if (($posted['action'] ?? '') === 'drawing_tool_preference') {
    header('Content-Type: application/json');
    $userId = EyeFormData::integer($session->get('authUserID'));
    if (!$userId || !is_string($posted['csrf_token_form'] ?? null)
        || !CsrfUtils::verifyCsrfToken($posted['csrf_token_form'], $session)) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit;
    }
    $drawingZone = EyeFormData::text($posted['zone'] ?? '');
    $drawingTool = EyeFormData::text($posted['tool'] ?? '');
    if (!in_array($drawingZone, ['HPI', 'PMH', 'EXT', 'ANTSEG', 'RETINA', 'SDRETINA', 'NEURO', 'IMPPLAN'], true)
        || !in_array($drawingTool, ['draw', 'select'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
        exit;
    }
    $location = $drawingZone . '_TOOL';
    QueryUtils::sqlStatementThrowException(
        "REPLACE INTO form_eye_mag_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
         VALUES ('DRAW_TOOL', ?, 'Drawing tool', ?, ?, 0, ?, 0)",
        [$location, $userId, $location, $drawingTool]
    );
    echo json_encode(['ok' => true]);
    exit;
}

/**
 * Dot Phrase access control API
 * Any authenticated user can create phrases and share/edit/delete their own.
 * Administrators (acl admin/super) can delete any phrase. Responses are JSON.
 */
if (($input['action'] ?? '') === 'dotphrase') {
    if (($input['sub'] ?? '') !== 'list') {
        if ($request->getMethod() !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        \OpenEMR\Common\Csrf\CsrfUtils::checkCsrfInput(INPUT_POST, $session, dieOnFail: true);
    }
    $authUserID = EyeFormData::integer($session->get('authUserID') ?? 0);
    $isAdmin = AclMain::aclCheckCore('admin', 'super');
    $sub = $input['sub'] ?? '';
    $out = ['ok' => false, 'msg' => 'unknown subaction'];

    $keyFromPost = static function (string $raw): string {
        $key = trim($raw);
        if ($key === '') {
            return '';
        }
        if ($key[0] !== '.') {
            $key = '.' . $key;
        }
        return strtolower($key);
    };

    if (!$authUserID) {
        $out['msg'] = 'not authenticated';
    } else {
        switch ($sub) {
            case 'list':
                $q = "SELECT d.id,d.phrase_key,d.name,d.owner_uid,d.visibility,d.content_type,d.content,
                             d.zones,d.improvement_of,d.updated_at,
                             TRIM(CONCAT(COALESCE(u.fname,''),' ',COALESCE(u.lname,''))) AS creator_name
                      FROM form_eye_dotphrases d
                      LEFT JOIN users u ON u.id=d.owner_uid
                      WHERE d.owner_uid=? OR (d.visibility='shared' AND d.active=1)
                      ORDER BY d.name,d.id";
                $r = QueryUtils::sqlStatementThrowException($q, [$authUserID]);
                $rows = [];
                while ($row = QueryUtils::fetchArrayFromResultSet($r)) {
                    $rows[] = $row;
                }
                $out = ['ok' => true, 'phrases' => $rows];
                break;

            case 'create':
                $key = $keyFromPost(EyeFormData::text($posted['phrase_key'] ?? ''));
                $name = trim(EyeFormData::text($posted['name'] ?? ''));
                $contentType = ($posted['content_type'] ?? 'text') === 'object' ? 'object' : 'text';
                $content = EyeFormData::text($posted['content'] ?? '');
                $zones = trim(EyeFormData::text($posted['zones'] ?? ''));
                if ($key === '' || $name === '') {
                    $out['msg'] = 'phrase key and name are required';
                    break;
                }
                if ($contentType === 'object' && json_decode($content, true) === null) {
                    $out['msg'] = 'object content must be valid JSON';
                    break;
                }
                $now = date('Y-m-d H:i:s');
                $ins = "INSERT INTO form_eye_dotphrases
                        (phrase_key,name,owner_uid,visibility,active,content_type,content,zones,created_at,updated_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?)";
                QueryUtils::sqlStatementThrowException($ins, [$key, $name, $authUserID, 'private', 1, $contentType, $content, $zones, $now, $now]);
                $out = ['ok' => true, 'msg' => 'created', 'id' => EyeFormData::integer(QueryUtils::getLastInsertId())];
                break;

            case 'update':
                $id = EyeFormData::identifier($posted['id'] ?? 0);
                $row = $id ? QueryUtils::querySingleRow("SELECT * FROM form_eye_dotphrases WHERE id=?", [$id]) : false;
                if (!$row) {
                    $out['msg'] = 'not found';
                    break;
                }
                if (EyeFormData::integer($row['owner_uid']) !== $authUserID) {
                    $out['msg'] = 'not your phrase';
                    break;
                }
                $name = trim(EyeFormData::text($posted['name'] ?? $row['name']));
                $contentType = ($posted['content_type'] ?? $row['content_type']) === 'object' ? 'object' : 'text';
                $content = EyeFormData::text($posted['content'] ?? $row['content']);
                $zones = trim(EyeFormData::text($posted['zones'] ?? $row['zones']));
                $key = isset($posted['phrase_key']) ? $keyFromPost(EyeFormData::text($posted['phrase_key'])) : EyeFormData::text($row['phrase_key']);
                if ($name === '' || $key === '') {
                    $out['msg'] = 'phrase key and name are required';
                    break;
                }
                if ($contentType === 'object' && json_decode($content, true) === null) {
                    $out['msg'] = 'object content must be valid JSON';
                    break;
                }
                QueryUtils::sqlStatementThrowException(
                    "UPDATE form_eye_dotphrases
                     SET phrase_key=?,name=?,content_type=?,content=?,zones=?,updated_at=?
                     WHERE id=?",
                    [$key, $name, $contentType, $content, $zones, date('Y-m-d H:i:s'), $id]
                );
                $out = ['ok' => true, 'msg' => 'updated'];
                break;

            case 'delete':
                $id = EyeFormData::identifier($posted['id'] ?? 0);
                $row = $id ? QueryUtils::querySingleRow("SELECT * FROM form_eye_dotphrases WHERE id=?", [$id]) : false;
                if (!$row) {
                    $out['msg'] = 'not found';
                    break;
                }
                if (EyeFormData::integer($row['owner_uid']) !== $authUserID && !$isAdmin) {
                    $out['msg'] = 'owner or admin only';
                    break;
                }
                QueryUtils::sqlStatementThrowException("DELETE FROM form_eye_dotphrases WHERE id=?", [$id]);
                $out = ['ok' => true, 'msg' => 'deleted'];
                break;

            case 'share':
                $id = EyeFormData::identifier($posted['id'] ?? 0);
                $row = $id ? QueryUtils::querySingleRow("SELECT * FROM form_eye_dotphrases WHERE id=?", [$id]) : false;
                if (!$row) {
                    $out['msg'] = 'not found';
                    break;
                }
                if (EyeFormData::integer($row['owner_uid']) !== $authUserID) {
                    $out['msg'] = 'not your phrase';
                    break;
                }
                // Share-back: if this is an improved copy, retire the shared row it improved.
                $sourceId = EyeFormData::integer($row['improvement_of'] ?? 0);
                if ($sourceId) {
                    $sourceRow = QueryUtils::querySingleRow("SELECT owner_uid FROM form_eye_dotphrases WHERE id=?", [$sourceId]);
                    if ($sourceRow
                        && (EyeFormData::integer($sourceRow['owner_uid'] ?? 0) === $authUserID
                            || AclMain::aclCheckCore('admin', 'super'))) {
                        QueryUtils::sqlStatementThrowException("UPDATE form_eye_dotphrases SET active=0 WHERE id=? AND visibility='shared'", [$sourceId]);
                    }
                }
                QueryUtils::sqlStatementThrowException("UPDATE form_eye_dotphrases SET visibility='shared', active=1, updated_at=? WHERE id=?",
                    [date('Y-m-d H:i:s'), $id]);
                $out = ['ok' => true, 'msg' => 'shared'];
                break;

            case 'unshare':
                $id = EyeFormData::identifier($posted['id'] ?? 0);
                $row = $id ? QueryUtils::querySingleRow("SELECT * FROM form_eye_dotphrases WHERE id=?", [$id]) : false;
                if (!$row) {
                    $out['msg'] = 'not found';
                    break;
                }
                if (EyeFormData::integer($row['owner_uid']) !== $authUserID) {
                    $out['msg'] = 'not your phrase';
                    break;
                }
                QueryUtils::sqlStatementThrowException("UPDATE form_eye_dotphrases SET visibility='private', updated_at=? WHERE id=?",
                    [date('Y-m-d H:i:s'), $id]);
                $out = ['ok' => true, 'msg' => 'unshared'];
                break;

            case 'import':
                $sourceId = EyeFormData::identifier($posted['id'] ?? 0);
                $source = $sourceId ? QueryUtils::querySingleRow(
                    "SELECT * FROM form_eye_dotphrases WHERE id=? AND visibility='shared' AND active=1",
                    [$sourceId]
                ) : false;
                if (!$source) {
                    $out['msg'] = 'shared phrase not found';
                    break;
                }
                $now = date('Y-m-d H:i:s');
                // If the user already imported this source, refresh their copy instead of duplicating.
                $existing = QueryUtils::querySingleRow(
                    "SELECT id FROM form_eye_dotphrases WHERE owner_uid=? AND improvement_of=?",
                    [$authUserID, $sourceId]
                );
                if ($existing) {
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE form_eye_dotphrases
                         SET phrase_key=?,name=?,content_type=?,content=?,zones=?,updated_at=?
                         WHERE id=?",
                        [$source['phrase_key'], $source['name'], $source['content_type'],
                         $source['content'], $source['zones'], $now, $existing['id']]
                    );
                    $out = ['ok' => true, 'msg' => 'refreshed', 'id' => EyeFormData::integer($existing['id'])];
                } else {
                    QueryUtils::sqlStatementThrowException(
                        "INSERT INTO form_eye_dotphrases
                         (phrase_key,name,owner_uid,visibility,active,content_type,content,zones,improvement_of,created_at,updated_at)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                        [$source['phrase_key'], $source['name'], $authUserID, 'private', 1,
                         $source['content_type'], $source['content'], $source['zones'], $sourceId, $now, $now]
                    );
                    $out = ['ok' => true, 'msg' => 'imported', 'id' => EyeFormData::integer(QueryUtils::getLastInsertId())];
                }
                break;
        }
    }

    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

$returnurl = 'encounter_top.php';

// The form/dispense row id is a distinct value from pid; falling back to pid
// when id is missing was a latent bug -- $id is only ever used with
// formUpdate() below, which expects a form row id. Read only $_REQUEST['id'].
$id = $_REQUEST['id'] ?? '';

$encounter = $_REQUEST['encounter'] ?? '';

$AJAX_PREFS = $_REQUEST['AJAX_PREFS'] ?? '';
$PMSFH_SAVE = ($_REQUEST['PMSFH_save'] ?? '') === '1';
// Copy forward (and the read-only view's refresh) posts the prior form's id as
// copy_from and the patient, but no encounter, id or mode. The copy branch below
// checks those itself.
$COPY_REQUEST = $request->request->getString('copy') !== '';
if ($encounter == "" && !$id && !$AJAX_PREFS && !$PMSFH_SAVE && !$COPY_REQUEST && (($requestMode != "retrieve") or ($requestMode == "show_PDF"))) {
    echo "Sorry Charlie..."; //should lead to a database of errors for explanation.
    exit;
}

/**
 * Save/update the preferences
 */
if ($_REQUEST['AJAX_PREFS'] ?? '') {
    $authUserID = $session->get('authUserID');
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
                VALUES
                ('PREFS','VA','Vision',?,'RS','51',?,'1')";
    sqlQuery($query, [$session->get('authUserID'), $_REQUEST['PREFS_VA'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
                VALUES
                ('PREFS','VAHx','Vision History',?,'VAHx','1001',?,'1')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_VAHx'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
                VALUES
                ('PREFS','VAHX_EXCLUDE','VAHx excluded datasets',?,'VAHX_EXCLUDE','1002',?,'1')";
    QueryUtils::querySingleRow($query, [$authUserID, $input['PREFS_VAHX_EXCLUDE'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
                VALUES
                ('PREFS','W','Current Rx',?,'W','52',?,'2')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_W'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
                VALUES
                ('PREFS','W_width','Detailed Rx',?,'W_width','80',?,'100')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_W_width'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','MR','Manifest Refraction',?,'MR','53',?,'3')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_MR'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
                VALUES
                ('PREFS','MR_width','Detailed MR',?,'MR_width','81',?,'110')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_W_width'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','CR','Cycloplegic Refraction',?,'CR','54',?,'4')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_CR'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','CTL','Contact Lens',?,'CTL','55',?,'5')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_CTL'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS', 'VAX', 'Visual Acuities', ?, 'VAX','65', ?,'15')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_VAX'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS', 'RXHX', 'Prior Refractions', ?, 'RXHX','65', ?,'115')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_RXHX'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','ADDITIONAL','Additional Data Points',?,'ADDITIONAL','56',?,'6')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_ADDITIONAL'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','CLINICAL','CLINICAL',?,'CLINICAL','57',?,'7')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_CLINICAL'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','IOP','Intraocular Pressure',?,'IOP','67',?,'17')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_IOP'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','EXAM','EXAM',?,'EXAM','58',?,'8')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_EXAM'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','CYLINDER','CYL',?,'CYL','59',?,'9')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_CYL'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','HPI_VIEW','HPI View',?,'HPI_VIEW','60',?,'10')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_HPI_VIEW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','EXT_VIEW','External View',?,'EXT_VIEW','66',?,'16')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_EXT_VIEW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','ANTSEG_VIEW','Anterior Segment View',?,'ANTSEG_VIEW','61',?,'11')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_ANTSEG_VIEW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','RETINA_VIEW','Retina View',?,'RETINA_VIEW','62',?,'12')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_RETINA_VIEW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','NEURO_VIEW','Neuro View',?,'NEURO_VIEW','63',?,'13')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_NEURO_VIEW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','ACT_VIEW','ACT View',?,'ACT_VIEW','64',?,'14')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_ACT_VIEW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','ACT_SHOW','ACT Show',?,'ACT_SHOW','65',?,'15')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_ACT_SHOW'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','HPI_RIGHT','HPI DRAW',?,'HPI_RIGHT','70',?,'16')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_HPI_RIGHT'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','PMH_RIGHT','PMH DRAW',?,'PMH_RIGHT','71',?,'17')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_PMH_RIGHT'] ?? '']);
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','EXT_RIGHT','EXT DRAW',?,'EXT_RIGHT','72',?,'18')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_EXT_RIGHT'] ?? '']);
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','ANTSEG_RIGHT','ANTSEG DRAW',?,'ANTSEG_RIGHT','73',?,'19')";
    $result = sqlQuery($query, [$authUserID, $_REQUEST['PREFS_ANTSEG_RIGHT'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','RETINA_RIGHT','RETINA DRAW',?,'RETINA_RIGHT','74',?,'20')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_RETINA_RIGHT'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','SDRETINA_RIGHT','SDRETINA DRAW',?,'SDRETINA_RIGHT','80',?,'26')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_SDRETINA_RIGHT'] ?? '']);

    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','NEURO_RIGHT','NEURO DRAW',?,'NEURO_RIGHT','75',?,'21')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_NEURO_RIGHT'] ?? '']);
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','IMPPLAN_RIGHT','IMPPLAN DRAW',?,'IMPPLAN_RIGHT','76',?,'22')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_IMPPLAN_RIGHT'] ?? '']);
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','PANEL_RIGHT','PMSFH Panel',?,'PANEL_RIGHT','77',?,'23')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_PANEL_RIGHT'] ?? '']);
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','KB_VIEW','KeyBoard View',?,'KB_VIEW','78',?,'24')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_KB'] ?? '']);
    $query = "REPLACE INTO " . $table_name . "_prefs (PEZONE,LOCATION,LOCATION_text,id,selection,ZONE_ORDER,GOVALUE,ordering)
              VALUES
              ('PREFS','TOOLTIPS','Toggle Tooltips',?,'TOOLTIPS','79',?,'25')";
    sqlQuery($query, [$authUserID, $_REQUEST['PREFS_TOOLTIPS'] ?? '']);

    // These settings are sticky user preferences linked to a given page.
// Could do ALL preferences this way instead of the modified extract above...
// mdsupport - user_settings prefix
    $uspfx = "EyeFormSettings_";
    $setting_tabs_left = prevSetting($uspfx, 'setting_tabs_left', 'setting_tabs_left', '0');
    $setting_HPI = prevSetting($uspfx, 'setting_HPI', 'setting_HPI', '1');
    $setting_PMH = prevSetting($uspfx, 'setting_PMH', 'setting_PMH', '1');
    $setting_ANTSEG = prevSetting($uspfx, 'setting_ANTSEG', 'setting_ANTSEG', '1');
    $setting_RETINA = prevSetting($uspfx, 'setting_RETINA', 'setting_RETINA', '1');
    $setting_SDRETINA = prevSetting($uspfx, 'setting_SDRETINA', 'setting_SDRETINA', '1');
    $setting_EXT = prevSetting($uspfx, 'setting_EXT', 'setting_EXT', '1');
    $setting_NEURO = prevSetting($uspfx, 'setting_NEURO', 'setting_NEURO', '1');
    $setting_IMPPLAN = prevSetting($uspfx, 'setting_IMPPLAN', 'setting_IMPPLAN', '1');
    echo "Prefs set";
    die();
}

/**
 * ADD ANY NEW PREFERENCES above, and as a hidden field in the body.
 */

/** <!-- End Preferences --> **/

/**
 * Create, update or retrieve a form and its values
 */
$userauthorized = $session->get('userauthorized');
if ($encounter == "") {
    $encounter = date("Ymd");
}

$form_id = $_REQUEST['form_id'] ?? '';
$zone = $_REQUEST['zone'] ?? '';


$providerID = findProvider($pid, $encounter);
if ($providerID == '0') {
    $providerID = $userauthorized;//who is the default provider?
}

// The form is submitted to be updated or saved in some way.
// Give each instance of a form a uniqueID.  If the form has no owner, update DB with this uniqueID.
// If the DB shows a uniqueID ie. an owner, and the save request uniqueID does not = the uniqueID in the DB,
// ask if the new user wishes to take ownership?
// If yes, any other's attempt to save fields/form are denied and the return code says you are not the owner...
if (($_REQUEST['unlock'] ?? null) === '1') {
    // we are releasing the form, by closing the page or clicking on ACTIVE FORM, so unlock it.
    // if it's locked and they own it ($REQUEST[LOCKEDBY] == LOCKEDBY), they can unlock it
    $query = "SELECT LOCKED,LOCKEDBY,LOCKEDDATE from form_eye_locking WHERE ID=?";
    $lock = sqlQuery($query, [$form_id]);
    if (($lock['LOCKED'] > '')) { //&& ($_REQUEST['LOCKEDBY'] == $lock['LOCKEDBY'])) {
        $query = "update form_eye_locking set LOCKED='',LOCKEDBY='' where id=?";
        sqlQuery($query, [$form_id]);
    }

    exit;
} elseif (($_REQUEST['acquire_lock'] ?? null) === "1") {
    //we are taking over the form's active state, others will go read-only
    $query = "UPDATE form_eye_locking set LOCKED='1',LOCKEDBY=? where id=?";//" and LOCKEDBY=?";
    $result = sqlQuery($query, [$_REQUEST['uniqueID'], $form_id ]);
    $query = "SELECT LOCKEDDATE from form_eye_locking WHERE ID=?";
    $lock = sqlQuery($query, [$form_id]);
    echo $lock['LOCKEDDATE'];

    exit;
} else {
    $query = "SELECT LOCKED,LOCKEDBY,LOCKEDDATE from form_eye_locking WHERE ID=?";
    $lock = sqlQuery($query, [$form_id]);
    if (($lock['LOCKED'] ?? '') && ($_REQUEST['uniqueID'] != $lock['LOCKEDBY'])) {
        // This session not the owner or it is not new so it is locked
        // Did the user send a demand to take ownership?
        if ($lock['LOCKEDBY'] != $_REQUEST['ownership']) {
            //tell them they are locked out by another user now
            echo "Code 400";
            // or return a JSON encoded string with current LOCK ID?
            // echo "Sorry Charlie, you get nothing since this is locked...  No save for you!";
            exit;
        } elseif ($lock['LOCKEDBY'] == $_REQUEST['ownership']) {
            // then they are taking ownership - all others get locked...
            // new LOCKEDBY becomes our uniqueID LOCKEDBY
            $_REQUEST['LOCKED'] = '1';
            $_REQUEST['LOCKEDBY'] = $_REQUEST['uniqueID'];
            //update table
            $query = "update form_eye_locking set LOCKED=?,LOCKEDBY=? where id=?";
            sqlQuery($query, ['1', $_REQUEST['LOCKEDBY'], $form_id]);
            //go on to save what we want...
        }
    } elseif (!($lock['LOCKED'] ?? '')) { // it is not locked yet
        $_REQUEST['LOCKED'] = '1';
        $query = "update form_eye_locking set LOCKED=?,LOCKEDBY=?,LOCKEDDATE=NOW() where id=?";
        sqlQuery($query, ['1', ($_REQUEST['LOCKEDBY'] ?? ''), $form_id]);
        //go on to save what we want...
    }

    if (!($_REQUEST['LOCKEDBY'] ?? '')) {
        $_REQUEST['LOCKEDBY'] = random_int(0, mt_getrandmax());
    }
}

if (($_REQUEST["mode"]  ?? '') == "new") {
    $base_array = [];
    $newid = formSubmit('form_eye_base', '', $id, $userauthorized);

    addForm($encounter, $form_name, $newid, $form_folder, $pid, $userauthorized);
        //we need to poulate all the rest of  $tables with an $newid and blank values...
    $tables = ['form_eye_hpi','form_eye_ros','form_eye_vitals',
        'form_eye_acuity','form_eye_refraction','form_eye_biometrics',
        'form_eye_external', 'form_eye_antseg','form_eye_postseg',
        'form_eye_neuro','form_eye_locking'];

    foreach ($tables as $table_name) {
        $query = "INSERT INTO " . $table_name . " (`id`,`pid`) VALUES (?,?)";
        $result = QueryUtils::sqlStatementThrowException($query, [$newid,$pid]);
    }
} elseif (($_REQUEST["mode"]  ?? '') == "update") {
    // The user has write privileges to work with...

    if ($is92060Selection) {
        header('Content-Type: application/json');
        $billingLocked = false;
        try {
            QueryUtils::inTransaction(static function () use ($selectionPatient, $selectionEncounter, $selectionForm, $selectionValue): void {
                $neuro = QueryUtils::querySingleRow('SELECT id,CPT_92060_SELECTED,CPT_92060_REMOVED_IDS FROM form_eye_neuro WHERE id=? AND pid=? FOR UPDATE', [$selectionForm, $selectionPatient]);
                if (!$neuro) {
                    throw new \DomainException('Missing Eye Form');
                }
                $previousIds = json_decode(EyeFormData::text($neuro['CPT_92060_REMOVED_IDS'] ?? ''), true);
                $previousIds = is_array($previousIds) ? array_values(array_filter(array_map(EyeFormData::identifier(...), $previousIds))) : [];
                $removedIds = [];
                if ($selectionValue === '0') {
                    $charges = QueryUtils::fetchRecords(
                        "SELECT id,billed,bill_process,bill_date FROM billing WHERE pid=? AND encounter=? AND code_type='CPT4' AND code='92060' AND activity=1 FOR UPDATE",
                        [$selectionPatient, $selectionEncounter]
                    );
                    foreach ($charges as $charge) {
                        if (EyeFormData::integer($charge['billed'] ?? 0) !== 0 || EyeFormData::integer($charge['bill_process'] ?? 0) !== 0 || !in_array(EyeFormData::text($charge['bill_date'] ?? ''), ['', '0'], true)) {
                            throw new \DomainException('Already billed');
                        }
                        $removedIds[] = EyeFormData::identifier($charge['id'] ?? null);
                    }
                    if ($removedIds === [] && EyeFormData::text($neuro['CPT_92060_SELECTED'] ?? '') === '0') {
                        $removedIds = $previousIds;
                    }
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE billing SET activity=0 WHERE pid=? AND encounter=? AND code_type='CPT4' AND code='92060' AND activity=1",
                        [$selectionPatient, $selectionEncounter]
                    );
                } elseif ($previousIds !== []) {
                    $active = QueryUtils::querySingleRow(
                        "SELECT id FROM billing WHERE pid=? AND encounter=? AND code_type='CPT4' AND code='92060' AND activity=1 LIMIT 1 FOR UPDATE",
                        [$selectionPatient, $selectionEncounter]
                    );
                    if (!$active) {
                        foreach ($previousIds as $chargeId) {
                            QueryUtils::sqlStatementThrowException(
                                "UPDATE billing SET activity=1 WHERE id=? AND pid=? AND encounter=? AND code_type='CPT4' AND code='92060' AND activity=0 AND COALESCE(billed,0)=0 AND bill_process=0 AND bill_date IS NULL",
                                [$chargeId, $selectionPatient, $selectionEncounter]
                            );
                        }
                    }
                }
                QueryUtils::sqlStatementThrowException('UPDATE form_eye_neuro SET CPT_92060_SELECTED=?,CPT_92060_REMOVED_IDS=? WHERE id=? AND pid=?', [(int) $selectionValue, $selectionValue === '0' ? json_encode($removedIds) : null, $selectionForm, $selectionPatient]);
            });
        } catch (\DomainException) {
            $billingLocked = true;
        }
        if ($billingLocked) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => xl('This charge has already entered billing and cannot be removed here.')]);
            exit;
        }
        echo json_encode(['ok' => true, 'selected' => $selectionValue === '1']);
        exit;
    }

    if (($_REQUEST['action'] ?? '') == "store_PDF") {
        // Retain every explicitly stored version, including its patient materials.
        $query = "select id from categories where name = 'Encounters'";
        $result = sqlStatement($query);
        $ID = sqlFetchArray($result);
        $category_id = $ID['id'] ?? null;
        $PDF_OUTPUT = '1';

        $filename = eye_mag_report_filename(EyeFormData::integer($pid), EyeFormData::integer($encounter));
        $config_mpdf = Config_Mpdf::getConfigMpdf();
        $pdf = new mPDF($config_mpdf);
        if ($session->get('language_direction') === 'rtl') {
            $pdf->SetDirectionality('rtl');
        }
        // The form-level globals below are populated by globals.php / extract()
        // earlier in the request; pre-init keeps PHPStan happy in the static path.
        $form_encounter ??= $encounter;
        $N ??= 0;
        $printable ??= false;
        $projectDir = OEGlobalsBag::getInstance()->getProjectDir();
        ob_start();
        ?>
        <link rel="stylesheet" href="<?php echo $projectDir; ?>/interface/themes/style_pdf.css">
    <div id="report_custom" style="width:100%;">  <!-- large outer DIV -->
        <?php
        echo report_header($pid);
        include_once(OEGlobalsBag::getInstance()->getKernel()->getIncludeRoot() . "/forms/eye_mag/report.php");
        ($form_name . "_report")($pid, $form_encounter, $N, $form_id);
        if ($printable) {
            echo "" . xl('Signature') . ": _______________________________<br />";
        }
        ?>
      </div> <!-- end of report_custom DIV -->

        <?php

        $content = ob_get_clean();
        // Below is for including style sheet for report specific styles. Left here for future use.
        //$styles = file_get_contents('../css/report.css');
        //$pdf->writeHTML($styles, 1);
        //$pdf->writeHTML($content, 2);

        $pdf->writeHTML($content);
        eye_mag_append_report_materials($pdf, EyeFormData::integer($form_id), EyeFormData::integer($pid));
        $tmpdir = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/temp/'; // Best to get a known system temp directory to ensure a writable directory.
        $temp_filename = $tmpdir . $filename;
        $content_pdf = $pdf->Output($temp_filename, 'F');
        $type = "application/pdf";
        $size = filesize($temp_filename);
        $return = addNewDocument($filename, $type, $temp_filename, 0, $size, $session->get('authUserID'), $pid, $category_id);
        $doc_id = $return['doc_id'];
        $sql = "UPDATE documents set encounter_id=? where id=?"; //link it to this encounter
        sqlQuery($sql, [$encounter, $doc_id]);

        unlink($temp_filename);

        exit();
    }

    // Store the IMPPLAN area.  This is separate from the rest of the form
    // It is in a separate table due to its one-to-many relationship with the form_id.
    if (($_REQUEST['action'] ?? '') == "store_IMPPLAN") {
        $IMPPLAN = json_decode(EyeFormData::text($posted['parameter'] ?? ''), true);
        if (!is_array($IMPPLAN) || !array_is_list($IMPPLAN) || count($IMPPLAN) > 128) {
            http_response_code(400);
            exit;
        }
        $fields = ['title', 'code', 'codetype', 'codedesc', 'codetext', 'plan', 'PMSFH_link'];
        foreach ($IMPPLAN as $item) {
            if (!is_array($item)) {
                http_response_code(400);
                exit;
            }
            foreach ($fields as $field) {
                if (isset($item[$field]) && !is_scalar($item[$field])) {
                    http_response_code(400);
                    exit;
                }
            }
        }
        QueryUtils::inTransaction(static function () use ($IMPPLAN, $fields, $form_id, $pid): void {
            QueryUtils::sqlStatementThrowException('DELETE FROM form_eye_mag_impplan WHERE form_id=? AND pid=?', [$form_id, $pid]);
            foreach ($IMPPLAN as $i => $item) {
                $values = array_map(static fn(string $field): string => EyeFormData::text($item[$field] ?? ''), $fields);
                QueryUtils::sqlStatementThrowException(
                    'INSERT IGNORE INTO form_eye_mag_impplan (form_id,pid,title,code,codetype,codedesc,codetext,plan,IMPPLAN_order,PMSFH_link) VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [$form_id, $pid, $values[0], $values[1], $values[2], $values[3], $values[4], $values[5], $i, $values[6]]
                );
            }
        });

        //Since we are potentially ignoring duplicates, build json IMPPLAN_items and return it to the user to rebuild IMP/Plan area
        $IMPPLAN_items = build_IMPPLAN_items($pid, $form_id);
        echo json_encode($IMPPLAN_items);
        exit;
    }

    //change PCP/referring doc
    if (($_POST['action'] ?? '') == 'docs') {
        // Both Demographics provider fields are nullable integers. Empty select
        // values must be NULL, not '', or strict SQL mode rejects the whole update.
        $pcpId = EyeFormData::identifier($posted['pcp'] ?? 0);
        $referringId = EyeFormData::identifier($posted['rDOC'] ?? 0);
        $query = "update patient_data set ref_providerID=?,providerID=? where pid =?";
        QueryUtils::sqlStatementThrowException($query, [$referringId ?: null, $pcpId ?: null, $pid]);
        $DOCS = [];

        $DOCS = [];
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        if ($_POST['pcp']) {
            //return PCP's data to end user to update their form
            $query = "SELECT * FROM users WHERE id =?";
            $DOC1 = sqlQuery($query, [$_POST['pcp']]);
            $DOCS['pcp']['name'] = $DOC1['fname'] . " " . $DOC1['lname'];
            if ($DOC1['suffix']) {
                $DOCS['pcp']['name'] .= ", " . $DOC1['suffix'];
            }
            $DOCS['pcp']['address'] =  $DOC1['street'] . "<br />" . $DOC1['city'] . ", " . $DOC1['state'] . "  " . $DOC1['zip'] . "<br />";
            if (!empty($DOC1['organization'])) {
                $DOCS['pcp']['address'] = $DOC1['organization'] . "<br />" . $DOCS['pcp']['address'];
            }
            $DOCS['pcp']['fax']     = $DOC1['fax'];
            $DOCS['pcp']['phone']   = $DOC1['phonew1'];
            // does the fax already exist?
            $query = "SELECT * FROM form_taskman WHERE TO_ID=? AND PATIENT_ID=? AND ENC_ID=?";
            $FAX_PCP = sqlQuery($query, [$_REQUEST['pcp'], $pid, $encounter]);
            if ($FAX_PCP['ID']) { //it is here already, make them print and manually fax it.  Show icon
                $DOCS['pcp']['fax_info'] = "&nbsp;&nbsp;
                                            <span id='status_Fax_pcp'>
                                                <a href='" . $webRoot . "/controller.php?document&view&patient_id=" . $pid . "&doc_id=" . $FAX_PCP['DOC_ID'] . "'
                                                    target='_blank' title='" . xla('View the Summary Report sent via Fax Server on') . " " . $FAX_PCP['COMPLETED_DATE'] . ".'>
                                                    <i class='far fa-file-pdf fa-fw'></i>
                                                </a>
                                                <i class='fas fa-redo fa-fw'
                                                   title='" . xla("Click to Re-Send this fax") . "'
                                                   onclick=\"top.restoreSession(); create_task('" . attr($_REQUEST['pcp']) . "','Fax-resend','ref'); return false;\"></i>
                                            </span>";
            } else {
                $DOCS['pcp']['fax_info'] = ' &nbsp;&nbsp;
                    <a href="JavaScript:void(0);"
                       title="' . xla('Send a report to this provider') . '"
                       onclick="top.restoreSession(); create_task(\'' . attr($_REQUEST['pcp']) . '\',\'Fax\',\'pcp\'); return false;">
                       <i class="fa fa-fax fa-fw"></i>
                    </a>';
            }
        }

        if ($_REQUEST['rDOC']) {
            //return referring Doc's data to end user to update their form
            $query = "SELECT * FROM users WHERE id =?";
            $DOC2 = sqlQuery($query, [$_REQUEST['rDOC']]);
            $DOCS['ref']['name'] = $DOC2['fname'] . " " . $DOC2['lname'];
            if ($DOC2['suffix']) {
                $DOCS['ref']['name'] .= ", " . $DOC2['suffix'];
            }
            if ($DOCS['ref']['address'] > '') {
                $DOCS['ref']['address'] = $DOC2['organization'] . "<br />";
            }
            $DOCS['ref']['address'] .= $DOC2['street'] . "<br />" . $DOC2['city'] . ", " . $DOC2['state'] . "  " . $DOC2['zip'] . "<br />";
            $DOCS['ref']['fax'] = $DOC2['fax'];
            $DOCS['ref']['phone'] = $DOC2['phonew1'];

            // does the fax already exist?
            $query = "SELECT * FROM form_taskman WHERE TO_ID=? AND PATIENT_ID=? AND ENC_ID=?";
            $FAX_REF = sqlQuery($query, [$_REQUEST['rDOC'], $pid, $encounter]);
            if ($FAX_REF['ID'] > '') { //it is here already, make them print and manually fax it.  Show icon
                $DOCS['ref']['fax_info'] = "&nbsp;&nbsp;
                                            <span id='status_Fax_ref'>
                                                <a href='" . $webRoot . "/controller.php?document&view&patient_id=" . $pid . "&doc_id=" . $FAX_REF['DOC_ID'] . "'
                                                    target='_blank' title='" . xla('View the Summary Report sent via Fax Server on') . " " . $FAX_REF['COMPLETED_DATE'] . ".'>
                                                    <i class='far fa-file-pdf fa-fw'></i>
                                                </a>
                                                <i class='fas fa-redo fa-fw'
                                                    title='" . xla("Click to Re-Send this fax") . "'
                                                   onclick=\"top . restoreSession(); create_task('" . attr($_REQUEST['rDOC']) . "','Fax-resend','ref'); return false;\"></i>
                                            </span>";
            } else {
                $DOCS['ref']['fax_info'] = '&nbsp;&nbsp;
                    <a href="JavaScript:void(0);"
                       title="' . xla('Send a report to this provider') . '"
                       onclick="top.restoreSession(); create_task(\'' . attr($_REQUEST['rDOC']) . '\',\'Fax\',\'ref\'); return false;">
                        <span id="status_Fax_ref"><i class="fas fa-fax fa-fw"></i></span>
                    </a>';
            }
        }

        echo json_encode($DOCS);
        exit;
    }

    /*** START CODE to DEAL WITH PMSFH/ISSUE_TYPES  ****/
    if ($PMSFH_SAVE) {
        $PMSFH ??= null;
        if (!$PMSFH) {
            $PMSFH = build_PMSFH($pid);
        }
        $PMSFH = is_array($PMSFH) ? $PMSFH : [];

        $issue = $_REQUEST['issue'] ?? '';
        $deletion = $_REQUEST['deletion'] ?? '';
        $form_save = $_REQUEST['form_save'] ?? '';
        $pid = $session->get('pid');
        $encounter = $session->get('encounter');
        $form_id = $_REQUEST['form_id'] ?? '';
        $form_type = is_string($_REQUEST['form_type'] ?? null) ? $_REQUEST['form_type'] : '';
        $panelType = $form_type;
        $r_PMSFH = $_REQUEST['r_PMSFH'] ?? '';
        if ($deletion == 1 && $issue !== '') {
            eye_mag_row_delete("issue_encounter", "list_id = '" . add_escape_custom($issue) . "'");
            eye_mag_row_delete("lists", "id = '" . add_escape_custom($issue) . "'");
            $PMSFH = build_PMSFH($pid);
            send_json_values($PMSFH);
            exit;
        } else {
            if ($form_type == 'ROS') { //ROS
                $query = "UPDATE form_eye_ros set ROSGENERAL=?,ROSHEENT=?,ROSCV=?,ROSPULM=?,ROSGI=?,ROSGU=?,ROSDERM=?,ROSNEURO=?,ROSPSYCH=?,ROSMUSCULO=?,ROSIMMUNO=?,ROSENDOCRINE=?,ROSCOMMENTS=?,pid=? where id=?";
                sqlStatement($query, [$_REQUEST['ROSGENERAL'], $_REQUEST['ROSHEENT'], $_REQUEST['ROSCV'], $_REQUEST['ROSPULM'], $_REQUEST['ROSGI'], $_REQUEST['ROSGU'], $_REQUEST['ROSDERM'], $_REQUEST['ROSNEURO'], $_REQUEST['ROSPSYCH'], $_REQUEST['ROSMUSCULO'], $_REQUEST['ROSIMMUNO'], $_REQUEST['ROSENDOCRINE'], $_REQUEST['ROSCOMMENTS'],$pid, $form_id]);
                $PMSFH = build_PMSFH($pid);
                send_json_values($PMSFH);
                exit;
            } elseif ($form_type == 'SOCH') { //SocHx
                $newdata = [];
                $fres = sqlStatement("SELECT * FROM layout_options " .
                    "WHERE form_id = 'HIS' AND uor > 0 AND field_id != '' " .
                    "ORDER BY group_id, seq");
                while ($frow = sqlFetchArray($fres)) {
                    $field_id = $frow['field_id'];
                    //get value only if field exist in $_POST (prevent deleting of field with disabled attribute)
                    if (isset($_POST["form_$field_id"])) {
                        $newdata[$field_id] = get_layout_form_value($frow);
                    }
                }
                // The history service clones the latest row; a new patient may not
                // have one yet, so supply the trusted session patient explicitly.
                $newdata['pid'] = $pid;
                updateHistoryData($pid, $newdata);
                if ($_REQUEST['marital_status'] > '') {
                    // have to match input with list_option for marital to not break openEMR
                    $query = "select * from list_options where list_id='marital'";
                    $fres = sqlStatement($query);
                    while ($frow = sqlFetchArray($fres)) {
                        if (($_REQUEST['marital_status'] == $frow['option_id']) || ($_REQUEST['marital_status'] == $frow['title'])) {
                            $status = $frow['option_id'];
                            $query = "UPDATE patient_data set status=? where pid=?";
                            sqlStatement($query, [$status, $pid]);
                        }
                    }
                }

                if ($_REQUEST['occupation'] > '') {
                    $query = "UPDATE patient_data set occupation=? where pid=?";
                    sqlStatement($query, [$_REQUEST['occupation'], $pid]);
                }

                $PMSFH = build_PMSFH($pid);
                send_json_values($PMSFH);
                exit;
            } elseif ($form_type == 'FH') {
                // Write only the family history columns the panel posted; the
                // ones it has no field for (mental illness, suicide) keep
                // whatever the History screen holds.
                $familyHistory = FamilyHistory::postedColumns($_REQUEST);
                if ($familyHistory !== []) {
                    QueryUtils::sqlStatementThrowException(
                        FamilyHistory::updateSql(),
                        [...FamilyHistory::updateValues($familyHistory), $pid]
                    );
                }
                $PMSFH = build_PMSFH($pid);
                send_json_values($PMSFH);
                exit;
            } else {
                if ($_REQUEST['form_title'] == '') {
                    return;
                }

                $subtype = '';
                if ($form_type == "POH") {
                    $form_type = "medical_problem";
                    $subtype = "eye";
                } elseif ($form_type == "PMH") {
                    $form_type = "medical_problem";
                } elseif ($form_type == "Allergy") {
                    $form_type = "allergy";
                } elseif ($form_type == "Surgery") {
                    $form_type = "surgery";
                } elseif ($form_type == "POS") {
                    $form_type = "surgery";
                    $subtype = "eye";
                } elseif (($form_type == "Medication") || ($form_type == "Eye Meds")) {
                    $form_type = "medication";
                    if (($_REQUEST['form_eye_subtype'] ?? '') !== '') {
                        $subtype = "eye";
                        //we always want a default begin date
                        //if it is empty, fill it with today
                        if ($_REQUEST['form_begin'] == '') {
                            $_REQUEST['form_begin'] = date("Y-m-d");
                        }
                    }

                    if ($_REQUEST['form_begin'] == '') {
                        $_REQUEST['form_begin'] = $visit_date ?? date('Y-m-d');
                    }
                }

                $i = 0;
                $form_begin = DateToYYYYMMDD($_REQUEST['form_begin']);
                $form_end   = DateToYYYYMMDD($_REQUEST['form_end']);
                $form_return = DateToYYYYMMDD($_REQUEST['form_return'] ?? '');
                // The injury_part / injury_type / text_type values aren't set
                // anywhere in this branch; pre-init so PHPStan can verify the
                // SQL parameter list (passing null preserves prior runtime
                // behavior, which silently coerced "undefined" to null).
                $form_injury_part ??= null;
                $form_injury_type ??= null;
                $text_type ??= null;

                /**
                 *  When adding an issue, see if the issue is already here.
                 *  If so we need to update it.  If not we are adding it.
                 *  Check the PMSFH array first by title.
                 *  If not present in PMSFH, check the DB to be sure.
                 */
                foreach (($PMSFH[0][$panelType] ?? []) as $item) {
                    if ($item['title'] == $_REQUEST['form_title']) {
                        $issue = $item['issue'];
                    }
                }

                if (!$issue) {
                    $panel = PmsfhPanel::tryFrom($panelType);
                    $subtypeCond = $panel
                        ? $panel->subtypeFilter()->condition()
                        : new SqlFragment('AND subtype = ?', [$subtype]);
                    // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- $subtypeCond->sql is one of four literals from SubtypeFilter::condition(); $panelType only selects the case and all values stay parameterized
                    $query = "SELECT id,pid from lists where title=? and type=? and pid=? {$subtypeCond->sql}";
                    $issue = QueryUtils::fetchSingleValue(
                        $query,
                        'id',
                        [$_REQUEST['form_title'], $form_type, $pid, ...$subtypeCond->params]
                    ) ?? 0;
                }

                $issue = 0 + $issue;
                $form_reinjury_id = ($_REQUEST['form_reinjury_id'] ?? '') === '' ? '0' : $_REQUEST['form_reinjury_id'];
                $form_injury_grade = ($_REQUEST['form_injury_grade'] ?? '') === '' ? '' : $_REQUEST['form_injury_grade'];
                $form_outcome = ($_REQUEST['form_outcome'] ?? '') === '' ? '0' : $_REQUEST['form_outcome'];

                if ($issue != '0') { //if this issue already exists we are updating it...
                    // TODO: @adunsulag at some point update eye_mag to use PatientIssuesService for all lists management
                    QueryUtils::sqlStatementThrowException(
                        <<<'SQL'
                        UPDATE `lists`
                        SET
                            `type` = ?,
                            `title` = ?,
                            `comments` = ?,
                            `begdate` = ?,
                            `enddate` = ?,
                            `returndate` = ?,
                            `diagnosis` = ?,
                            `occurrence` = ?,
                            `classification` = ?,
                            `reinjury_id` = ?,
                            `referredby` = ?,
                            `injury_grade` = ?,
                            `injury_part` = ?,
                            `injury_type` = ?,
                            `outcome` = ?,
                            `destination` = ?,
                            `reaction` = ?,
                            `erx_uploaded` = '0',
                            `modifydate` = NOW(),
                            `subtype` = ?
                        WHERE `id` = ?
                        SQL,
                        [
                            $form_type,
                            $_REQUEST['form_title'],
                            $_REQUEST['form_comments'],
                            $form_begin ?: null,
                            $form_end ?: null,
                            empty($form_return) ? null : $form_return,
                            $_REQUEST['form_diagnosis'],
                            $_REQUEST['form_occur'],
                            $_REQUEST['form_classification'],
                            $form_reinjury_id,
                            $_REQUEST['form_referredby'],
                            $form_injury_grade,
                            $form_injury_part,
                            $form_injury_type,
                            $form_outcome,
                            $_REQUEST['form_destination'],
                            $_REQUEST['form_reaction'],
                            $subtype,
                            $issue,
                        ]
                    );
                    if ($text_type == "medication" && $form_end != '') {
                        QueryUtils::sqlStatementThrowException(
                            <<<'SQL'
                            UPDATE `prescriptions`
                            SET `medication` = 0
                            WHERE
                                `patient_id` = ?
                                AND UPPER(TRIM(`drug`)) = ?
                                AND `medication` = 1
                            SQL,
                            [$pid, strtoupper((string) $_REQUEST['form_title'])]
                        );
                    }
                } else {
                    $issue = QueryUtils::sqlInsert(
                        <<<'SQL'
                        INSERT INTO `lists` (
                            `date`, `pid`, `type`, `title`, `activity`, `comments`,
                            `begdate`, `enddate`, `returndate`,
                            `diagnosis`, `occurrence`, `classification`, `referredby`, `user`,
                            `groupname`, `outcome`, `destination`, `reaction`, `subtype`
                        ) VALUES (
                            NOW(), ?, ?, ?, 1, ?,
                            ?, ?, ?,
                            ?, ?, ?, ?, ?,
                            ?, ?, ?, ?, ?
                        )
                        SQL,
                        [
                            $pid,
                            $form_type,
                            $_REQUEST['form_title'],
                            $_REQUEST['form_comments'],
                            $form_begin ?: null,
                            $form_end ?: null,
                            empty($form_return) ? null : $form_return,
                            $_REQUEST['form_diagnosis'],
                            $_REQUEST['form_occur'],
                            $_REQUEST['form_classification'],
                            $_REQUEST['form_referredby'],
                            $session->get('authUser'),
                            $session->get('authProvider'),
                            $form_outcome,
                            $_REQUEST['form_destination'],
                            $_REQUEST['form_reaction'],
                            $subtype,
                        ]
                    );

                    // For record/reporting purposes, place entry in lists_touch table.
                    setListTouch($pid, $form_type);

                    // If requested, link the issue to a specified encounter.
                    // we always link them, automatically.
                    if ($encounter) {
                        $patientIssuesService = new PatientIssuesService();
                        $patientIssuesService->linkIssueToEncounter($pid, $encounter, $issue, $session->get('authUserID'));
                    }
                }

                $irow = '';
                //if it is a medication do we need to do something with dosage fields?
                //leave all in title field form now.
            }

            $PMSFH = build_PMSFH($pid);
            send_json_values($PMSFH);
            exit;
        }
    }

    if (($_REQUEST['action'] ?? '') == 'code_PMSFH') {
        $parts = array_map(
            static fn($part): string => CodeTypeResolver::normalize($part),
            explode(';', EyeFormData::text($_POST['code'] ?? ''))
        );
        $diagnosis = implode(';', array_filter($parts, static fn($part): bool => $part !== ''));
        $query = "UPDATE lists SET diagnosis = ? WHERE id = ?";
        sqlStatement($query, [$diagnosis, $_POST['issue']]);
        exit;
    }

    if (($_REQUEST['action'] ?? '') == 'code_visit') {
        $CODING = json_decode((string) $_REQUEST['parameter'], true);
        if (!is_array($CODING) || EyeFormData::identifier($session->get('encounter')) !== EyeFormData::identifier($encounter)) {
            http_response_code(400);
            exit;
        }
        $billingLocked = false;
        try {
            QueryUtils::inTransaction(static function () use ($CODING, $form_id, $pid, $encounter, $providerID): void {
                // Serialize against the 92060 choice so a stale submission cannot re-add an opted-out charge.
                $choice = QueryUtils::querySingleRow(
                    "SELECT n.CPT_92060_SELECTED FROM form_eye_neuro n JOIN forms f ON f.form_id=n.id AND f.pid=n.pid WHERE n.id=? AND n.pid=? AND f.encounter=? AND f.formdir='eye_mag' AND f.deleted=0 FOR UPDATE",
                    [$form_id, $pid, $encounter]
                );
                if (!$choice) {
                    throw new \DomainException('Missing Eye Form');
                }
                $existing = QueryUtils::fetchRecords('SELECT billed,bill_process,bill_date FROM billing WHERE pid=? AND encounter=? AND activity=1 FOR UPDATE', [$pid, $encounter]);
                foreach ($existing as $line) {
                    if (EyeFormData::integer($line['billed'] ?? 0) !== 0 || EyeFormData::integer($line['bill_process'] ?? 0) !== 0 || !in_array(EyeFormData::text($line['bill_date'] ?? ''), ['', '0'], true)) {
                        throw new \DomainException('Already billed');
                    }
                }
                QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid=? AND encounter=? AND activity=1', [$pid, $encounter]);
                $dups = [];
                foreach ($CODING as $item) { //need toremove duplicate codes
                    if (!is_array($item)) {
                        continue;
                    }
                    if (($choice['CPT_92060_SELECTED'] ?? null) !== null && EyeFormData::integer($choice['CPT_92060_SELECTED']) === 0
                    && ($item['codetype'] ?? '') === 'CPT4' && ($item['code'] ?? '') === '92060') {
                        continue;
                    }
                    if (($dups[$item["code"]] ?? '') == '1') {
                        continue;
                    }

                    $dups[$item["code"]] = "1";
            // Same code row, price, units, NDC and modifier the fee sheet would use for this code.
                    $codeType = is_string($item['codetype'] ?? null) ? $item['codetype'] : '';
                    $code = is_string($item['code'] ?? null) ? $item['code'] : '';
                    $codedesc = is_string($item['codedesc'] ?? null) ? $item['codedesc'] : '';
                    $resolvedType = CodeTypeResolver::resolve($codeType, $code, $codedesc);
                    if ($resolvedType !== $codeType) {
                        $codeType = $resolvedType;
                        $item['codetype'] = $codeType;
                        $item['codetext'] = preg_replace(
                            '/^VALUESET:/i',
                            $codeType . ':',
                            is_string($item['codetext'] ?? null) ? $item['codetext'] : ''
                        );
                    }
                    $ndc_info = '';
                    $patientId = filter_var($pid, FILTER_VALIDATE_INT);
                    $charge = is_int($patientId) ? (new FeeSheetChargeLookup())->find($codeType, $code, $patientId) : null;
                    if ($charge !== null) {
                        $drug = $codeType === 'HCPCS' ? HcpcsDrugDefaults::forCode($code) : null;
                        $line = FeeSheetLine::fromCharge($charge, $drug, is_string($item['modifier'] ?? null) ? $item['modifier'] : '');
                        $item["codedesc"] = $line->codeText;// eg. = "NP EYE intermediate exam"
                        $item["units"] = $line->units;
                        $item["fee"] = $line->fee;
                        $item["modifier"] = $line->modifier;
                        $ndc_info = $line->ndcInfo;
                    }
                    $billed = "0";
                    $item["justify"] .= ":";
                    BillingUtilities::addBilling($encounter, $item["codetype"], $item["code"], $item["codedesc"], $pid, '1', $providerID, $item["modifier"], $item["units"], $item["fee"], $ndc_info, $item["justify"], $billed, '');
                }
            });
        } catch (\DomainException) {
            $billingLocked = true;
        }
        if ($billingLocked) {
            http_response_code(409);
            echo xlt('The fee sheet cannot be replaced after charges have entered billing.');
            exit;
        }
        echo "OK";
        exit;
    }


    if (($_REQUEST['action']  ?? '') == 'new_pharmacy') {
        $query = "UPDATE patient_data set pharmacy_id=? where pid=?";
        sqlStatement($query, [$_POST['new_pharmacy'], $pid]);
        echo "Pharmacy updated";
        exit;
    }
    /*** END CODE to DEAL WITH PMSFH/ISSUE_TYPES  ****/
    //Update the visit status for this appointment (from inside the Coding Engine)
    //we also have to update the flow board...  They are not linked automatically.
    //Flow board counts items for each events so we need to insert new item and update total for the event, via pc_eid...
    if (($_REQUEST['action'] ?? '') == 'new_appt_status') {
        if ($_POST['new_status']) {
            //make sure visit_date is in YYYY-MM-DD format
            $Vdated = new DateTime($_POST['visit_date']);
            $Vdate = $Vdated->format('Y-m-d');
            //get eid
            $sql = "select * from patient_tracker where  `pid` = ? and `apptdate`=?";
            // Scope the tracker lookup to the session pid; the previous
            // $_POST['pid'] read is redundant with the patient context that
            // already drives every other query in this file.
            // QueryUtils calls throw SqlQueryException on error; funnel them
            // through HelpfulDie so this block matches the surrounding
            // sqlStatement()/HelpfulDie() behavior in the rest of the file.
            try {
                $tracker = QueryUtils::querySingleRow($sql, [$pid, $Vdate]);
                if ($tracker !== false) {
                    QueryUtils::sqlStatementThrowException("UPDATE `patient_tracker` SET  `lastseq` = ? WHERE `id` = ?", [($tracker['lastseq'] + 1), $tracker['id']]);
                    #Add a tracker item.
                    $sql = "INSERT INTO `patient_tracker_element` " .
                        "(`pt_tracker_id`, `start_datetime`, `user`, `status`, `room`, `seq`) " .
                        "VALUES (?,NOW(),?,?,?,?)";
                    QueryUtils::sqlStatementThrowException($sql, [$tracker['id'], $userauthorized, $_POST['new_status'], ' ', ($tracker['lastseq'] + 1)]);
                    $sql = "UPDATE `openemr_postcalendar_events` SET `pc_apptstatus` = ?, pc_room='' WHERE `pc_eid` = ?";
                    QueryUtils::sqlStatementThrowException($sql, [$_POST['new_status'], $tracker['eid']]);
                }
            } catch (\OpenEMR\Common\Database\SqlQueryException $e) {
                ServiceContainer::getLogger()->error(
                    'eye_mag save: patient_tracker update failed',
                    ['exception' => $e]
                );
                HelpfulDie("Failed to update patient tracker");
            }
            echo "saved";
            exit;
        }
        echo "Failed to update Patient Tracker.";
        exit;
    }
    /** Let's save the encounter specific values.
     * Any field that exists in the database could be updated
     * so we need to exclude the important ones...
     * id  date  pid   user  groupname   authorized  activity.  Any other just add them below.
     * Doing it this way means you can add new fields on a web page and in the DB without touching this function.
     * The update feature still works because it only updates columns that are in the table you are working on.
     */
    if (($_POST['IOPTIME'] == '00:00:00') || (!$_POST['IOPTIME'])) {
        $_POST['IOPTIME'] = date('H:i:s');
    }

    $_POST['IOPTIME'] = date('H:i:s', strtotime((string) $_POST['IOPTIME']));
    // orders are checkboxes created from a user defined list in the PLAN area and stored as item1|item2|item3
    // if there are any, create the $field['PLAN'] value.
    // Remember --  If you uncheck a box, it won't be sent!
    // So delete all made today by this provider and reload with any Orders sent in this $_POST
    // in addition, we made a special table for orders, and when completed we can mark done?
    $query = "select form_encounter.date as encounter_date from form_encounter where form_encounter.encounter =?";
    $encounter_data = sqlQuery($query, [$encounter]);
    $dated = new DateTime($encounter_data['encounter_date']);
    $visit_date = $dated->format('Y-m-d');

    $N = count($_POST['PLAN']);
    $sql_clear = "DELETE from form_eye_mag_orders where pid =? and ORDER_PLACED_BYWHOM=? and ORDER_DATE_PLACED=? and ORDER_STATUS ='pending'";
    sqlQuery($sql_clear, [$pid, $providerID, $visit_date]);
    if ($N > '0') {
        for ($i = 0; $i < $N; $i++) {
            if ($_POST['PLAN'][$i] == '') {
                continue;
            }
            $fields ??= [];
            $fields['PLAN'] ??= '';
            $fields['PLAN'] .= $_POST['PLAN'][$i] . "|"; //this makes an entry for form_eyemag: PLAN
            $ORDERS_sql = "INSERT INTO form_eye_mag_orders (form_id,pid,ORDER_DETAILS,ORDER_PRIORITY,ORDER_STATUS,ORDER_DATE_PLACED,ORDER_PLACED_BYWHOM) VALUES (?,?,?,?,?,?,?) " .
                "ON DUPLICATE KEY UPDATE " .
                "form_id=IF(ORDER_STATUS='pending',VALUES(form_id),form_id), " .
                "ORDER_PRIORITY=IF(ORDER_STATUS='pending',VALUES(ORDER_PRIORITY),ORDER_PRIORITY), " .
                "ORDER_PLACED_BYWHOM=IF(ORDER_STATUS='pending',VALUES(ORDER_PLACED_BYWHOM),ORDER_PLACED_BYWHOM)";
            $okthen = sqlQuery($ORDERS_sql, [$form_id, $pid, $_POST['PLAN'][$i], $i, 'pending', $visit_date, $providerID]);
        }

        $_POST['PLAN'] = mb_substr(($fields['PLAN'] ?? ''), 0, -1); //get rid of trailing "|"
    }

    $M = is_array($posted['TEST'] ?? null) ? count($posted['TEST']) : 0;
    if ($M > '0') {
        for ($i = 0; $i < $M; $i++) {
            $_POST['Resource'] .= $_POST['TEST'][$i] . "|"; //this makes an entry for form_eyemag: Resource
        }

        $_POST['Resource'] = mb_substr($_POST['Resource'], 0, -1); //get rid of trailing "|"
    }

    /** Empty Checkboxes need to be entered manually as they are only submitted via POST when they are checked
     * If NOT checked on the form, they are sent via POST and thus are NOT overridden in the DB,
     *  so DB won't change unless we define them into the $fields array as "0"...
     */
    if (!$_POST['alert']) {
        $_POST['alert'] = '0';
    }

    if (!$_POST['oriented']) {
        $_POST['oriented'] = '0';
    }

    if (!$_POST['confused']) {
        $_POST['confused'] = '0';
    }

    if (!$_POST['PUPIL_NORMAL']) {
        $_POST['PUPIL_NORMAL'] = '0';
    }

    if (!$_POST['MOTILITYNORMAL']) {
        $_POST['MOTILITYNORMAL'] = '0';
    }

    if (!($_POST['ACT'] ?? '')) {
        $_POST['ACT'] = 'off';
    }

    if (!$_POST['DIL_RISKS']) {
        $_POST['DIL_RISKS'] = '0';
    }

    if ($_POST['DIL_MEDS']) {
        $_POST['IOPPOSTTIME'] =  date('H:i:s', strtotime((string) $_POST['DIL_MEDS']));
    }

    if (!($_POST['ATROPINE'] ?? '')) {
        $_POST['ATROPINE'] = '0';
    }

    if (!($_POST['CYCLOGYL'] ?? '')) {
        $_POST['CYCLOGYL'] = '0';
    }

    if (!($_POST['CYCLOMYDRIL'] ?? '')) {
        $_POST['CYCLOMYDRIL'] = '0';
    }

    if (!($_POST['NEO25'] ?? '')) {
        $_POST['NEO25'] = '0';
    }

    if (!($posted['NEO10'] ?? '')) {
        $posted['NEO10'] = '0';
    }

    if (!($_POST['TROPICAMIDE'] ?? '')) {
        $_POST['TROPICAMIDE'] = '0';
    }

    if (!($_POST['BALANCED'] ?? '')) {
        $_POST['BALANCED'] = '0';
    }

    // Preserve overactions when an older open form does not contain these new fields.
    $overDirections = ['RRSO', 'RLSO', 'RRIO', 'RLIO', 'LRSO', 'LLSO', 'LRIO', 'LLIO'];
    $missingOverFields = array_filter($overDirections, static fn(string $direction): bool => !array_key_exists('MOTILITY_' . $direction . '_OVER', $posted));
    $storedOveractions = [];
    if ($missingOverFields !== []) {
        $storedOveractions = EyeFormData::row(QueryUtils::querySingleRow(
            'SELECT MOTILITY_RRSO_OVER, MOTILITY_RLSO_OVER, MOTILITY_RRIO_OVER, MOTILITY_RLIO_OVER, MOTILITY_LRSO_OVER, MOTILITY_LLSO_OVER, MOTILITY_LRIO_OVER, MOTILITY_LLIO_OVER FROM form_eye_neuro WHERE id=? AND pid=?',
            [EyeFormData::integer($form_id), EyeFormData::integer($pid)]
        ));
    }
    foreach ($overDirections as $direction) {
        $limitationField = 'MOTILITY_' . $direction;
        $overField = $limitationField . '_OVER';
        if (array_key_exists($overField, $posted)) {
            $rawGrade = EyeFormData::text($posted[$overField]);
            if (!in_array($rawGrade, ['0', '1', '2', '3', '4'], true)) {
                http_response_code(400);
                exit;
            }
            $overGrade = (int) $rawGrade;
        } else {
            $overGrade = EyeFormData::integer($_POST[$limitationField] ?? 0) > 0
                ? 0 : max(0, min(4, EyeFormData::integer($storedOveractions[$overField] ?? 0)));
        }
        $_POST[$overField] = $overGrade;
        if ($overGrade > 0) {
            $_POST[$limitationField] = '0';
            $_POST['MOTILITYNORMAL'] = '0';
        }
    }
    foreach (['RS', 'RI', 'RR', 'RL', 'LS', 'LI', 'LR', 'LL', 'RRSO', 'RLSO', 'RRIO', 'RLIO', 'LRSO', 'LLSO', 'LRIO', 'LLIO'] as $direction) {
        if (EyeFormData::integer($_POST['MOTILITY_' . $direction] ?? 0) > 0) {
            $_POST['MOTILITYNORMAL'] = '0';
            break;
        }
    }

    $_POST['VF_UNABLE'] = ($posted['VF_UNABLE'] ?? '') === '1' ? '1' : '0';
    if ($_POST['VF_UNABLE'] === '1') {
        foreach (['ODVF1', 'ODVF2', 'ODVF3', 'ODVF4', 'OSVF1', 'OSVF2', 'OSVF3', 'OSVF4'] as $field) {
            $_POST[$field] = '0';
        }
    }

    if (!($_POST['ODVF1'] ?? '')) {
        $_POST['ODVF1'] = '0';
    }

    if (!($_POST['ODVF2'] ?? '')) {
        $_POST['ODVF2'] = '0';
    }

    if (!($_POST['ODVF3'] ?? '')) {
        $_POST['ODVF3'] = '0';
    }

    if (!($_POST['ODVF4'] ?? '')) {
        $_POST['ODVF4'] = '0';
    }

    if (!($_POST['OSVF1'] ?? '')) {
        $_POST['OSVF1'] = '0';
    }

    if (!($_POST['OSVF2'] ?? '')) {
        $_POST['OSVF2'] = '0';
    }

    if (!($_POST['OSVF3'] ?? '')) {
        $_POST['OSVF3'] = '0';
    }

    if (!($_POST['OSVF4'] ?? '')) {
        $_POST['OSVF4'] = '0';
    }

    if (!($_POST['TEST'] ?? '')) {
        $_POST['Resource'] = '';
    }

    if (!$_POST['PLAN']) {
        $_POST['PLAN'] = ' ';
    }

    $tables = ['form_eye_hpi','form_eye_vitals',
        'form_eye_acuity','form_eye_refraction','form_eye_biometrics',
        'form_eye_external', 'form_eye_antseg','form_eye_postseg',
        'form_eye_neuro','form_eye_locking'];

    foreach ($tables as $table_name) {
        $query = "SHOW COLUMNS from " . $table_name . "";
        $result = sqlStatement($query);
        if (!$result) {
            return 'Could not run query: No columns found in your table!  ';// . mysql_error();
            continue;
        }

        $fields = [];
        $sql2 = '';
        if (sqlNumRows($result) > 0) {
            while ($row = sqlFetchArray($result)) {
                //exclude critical columns/fields and those needing special processing from update
                if (
                    $row['Field'] == 'id' or
                    $row['Field'] == 'date' or
                    $row['Field'] == 'pid' or
                    $row['Field'] == 'user' or
                    $row['Field'] == 'groupname' or
                    $row['Field'] == 'authorized' or
                    $row['Field'] == 'LOCKED' or
                    $row['Field'] == 'LOCKEDBY' or
                    $row['Field'] == 'activity' or
                    $row['Field'] == 'CPT_92060_SELECTED' or
                    $row['Field'] == 'CPT_92060_REMOVED_IDS' or
                    $row['Field'] == 'NEURO_DRAWING_JSON' or
                    $row['Field'] == 'PLAN' or
                    $row['Field'] == 'Resource'
                ) {
                    continue;
                }
                $fields[] = $_POST[$row['Field']] ?? '';
                $sql2 .= " " . add_escape_custom($row['Field']) . " = ?,";
            }
            $sql = "update " . escape_table_name($table_name) . " set pid ='" . add_escape_custom($session->get('pid')) . "'," . $sql2;

            $sql = substr($sql, 0, -1);
            $sql .= " where id=?";
            $fields[] = $form_id;
            $success = sqlStatement($sql, $fields);
        }
    }

    if (array_key_exists('MATERIALS_TO_PRINT', $posted)) {
        eye_mag_save_materials(EyeFormData::integer($form_id), EyeFormData::integer($pid), $posted);
    }
    //now save any Wear RXs (1-4) entered.

    $rx_number = '1';
    if ($_POST['W_1'] == '1') {
        $query = "REPLACE INTO `form_eye_mag_wearing` (`ENCOUNTER` ,`FORM_ID` ,`PID` ,`RX_NUMBER` ,`ODSPH` ,`ODCYL` ,`ODAXIS` ,
            `ODVA` ,`ODADD` ,`ODNEARVA` ,`OSSPH` ,`OSCYL` ,`OSAXIS` ,
            `OSVA` ,`OSADD` ,`OSNEARVA` ,`ODMIDADD` ,`OSMIDADD` ,
            `RX_TYPE` ,`COMMENTS`,
            `ODHPD`,`ODHBASE`,`ODVPD`,`ODVBASE`,`ODSLABOFF`,`ODVERTEXDIST`,
            `OSHPD`,`OSHBASE`,`OSVPD`,`OSVBASE`,`OSSLABOFF`,`OSVERTEXDIST`,
            `ODMPDD`,`ODMPDN`,`OSMPDD`,`OSMPDN`,`BPDD`,`BPDN`,`LENS_MATERIAL`,
            `LENS_TREATMENTS`,`ODPRISM`,`OSPRISM`,
            `ORODSPH`,`ORODCYL`,`ORODAXIS`,`ORODADD`,`ORODMIDADD`,`ORODPRISM`,`ORODVA`,`ORODNEARVA`,
            `OROSSPH`,`OROSCYL`,`OROSAXIS`,`OROSADD`,`OROSMIDADD`,`OROSPRISM`,`OROSVA`,`OROSNEARVA`,`ORCOMMENTS`
            ) VALUES (" . implode(',', array_fill(0, 59, '?')) . ")";
            $LENS_TREATMENTS_1 = implode("|", $_POST['LENS_TREATMENTS_1'] ?? []);
            sqlQuery($query, [$encounter, $form_id, $pid, $rx_number, $_POST['ODSPH_1'], $_POST['ODCYL_1'], $_POST['ODAXIS_1'],
                $_POST['ODVA_1'], $_POST['ODADD_1'], $_POST['ODNEARVA_1'], $_POST['OSSPH_1'], $_POST['OSCYL_1'], $_POST['OSAXIS_1'],
                $_POST['OSVA_1'], $_POST['OSADD_1'], $_POST['OSNEARVA_1'], $_POST['ODMIDADD_1'], $_POST['OSMIDADD_1'],
                0 + ($_POST['RX_TYPE_1'] ?? null), ($_POST['COMMENTS_1'] ?? ''),
                $_POST['ODHPD_1'], $_POST['ODHBASE_1'], $_POST['ODVPD_1'], $_POST['ODVBASE_1'], $_POST['ODSLABOFF_1'], $_POST['ODVERTEXDIST_1'],
                $_POST['OSHPD_1'], $_POST['OSHBASE_1'], $_POST['OSVPD_1'], $_POST['OSVBASE_1'], $_POST['OSSLABOFF_1'], $_POST['OSVERTEXDIST_1'],
                $_POST['ODMPDD_1'], $_POST['ODMPDN_1'], $_POST['OSMPDD_1'], $_POST['OSMPDN_1'], $_POST['BPDD_1'], $_POST['BPDN_1'], $_POST['LENS_MATERIAL_1'],
                $LENS_TREATMENTS_1, $posted['ODPRISM_1'] ?? '', $posted['OSPRISM_1'] ?? '',
            $_POST['ORODSPH_1'] ?? '', $_POST['ORODCYL_1'] ?? '', $_POST['ORODAXIS_1'] ?? '', $_POST['ORODADD_1'] ?? '', $_POST['ORODMIDADD_1'] ?? '', $posted['ORODPRISM_1'] ?? '', $_POST['ORODVA_1'] ?? '', $_POST['ORODNEARVA_1'] ?? '',
            $_POST['OROSSPH_1'] ?? '', $_POST['OROSCYL_1'] ?? '', $_POST['OROSAXIS_1'] ?? '', $_POST['OROSADD_1'] ?? '', $_POST['OROSMIDADD_1'] ?? '', $posted['OROSPRISM_1'] ?? '', $_POST['OROSVA_1'] ?? '', $_POST['OROSNEARVA_1'] ?? '', $_POST['ORCOMMENTS_1'] ?? '']);
            $rx_number++;
    } else {
        $query = "DELETE FROM form_eye_mag_wearing where ENCOUNTER=? and PID=? and FORM_ID=? and RX_NUMBER=?";
        sqlQuery($query, [$encounter, $pid, $form_id, '1']);
    }
    if ($_POST['W_2'] == '1') {
        //store W_2
        $query = "REPLACE INTO `form_eye_mag_wearing` (`ENCOUNTER` ,`FORM_ID` ,`PID` ,`RX_NUMBER` ,`ODSPH` ,`ODCYL` ,`ODAXIS` ,
        `ODVA` ,`ODADD` ,`ODNEARVA` ,`OSSPH` ,`OSCYL` ,`OSAXIS` ,
        `OSVA` ,`OSADD` ,`OSNEARVA` ,`ODMIDADD` ,`OSMIDADD` ,
        `RX_TYPE` ,`COMMENTS`,
        `ODHPD`,`ODHBASE`,`ODVPD`,`ODVBASE`,`ODSLABOFF`,`ODVERTEXDIST`,
        `OSHPD`,`OSHBASE`,`OSVPD`,`OSVBASE`,`OSSLABOFF`,`OSVERTEXDIST`,
        `ODMPDD`,`ODMPDN`,`OSMPDD`,`OSMPDN`,`BPDD`,`BPDN`,`LENS_MATERIAL`,
        `LENS_TREATMENTS`,`ODPRISM`,`OSPRISM`,
            `ORODSPH`,`ORODCYL`,`ORODAXIS`,`ORODADD`,`ORODMIDADD`,`ORODPRISM`,`ORODVA`,`ORODNEARVA`,
            `OROSSPH`,`OROSCYL`,`OROSAXIS`,`OROSADD`,`OROSMIDADD`,`OROSPRISM`,`OROSVA`,`OROSNEARVA`,`ORCOMMENTS`
        ) VALUES (" . implode(',', array_fill(0, 59, '?')) . ")";
        $LENS_TREATMENTS_2 = implode("|", $_POST['LENS_TREATMENTS_2'] ?? []);
        sqlQuery($query, [$encounter, $form_id, $pid, $rx_number, $_POST['ODSPH_2'], $_POST['ODCYL_2'], $_POST['ODAXIS_2'],
            $_POST['ODVA_2'], $_POST['ODADD_2'], $_POST['ODNEARVA_2'] ?? '', $_POST['OSSPH_2'], $_POST['OSCYL_2'], $_POST['OSAXIS_2'],
            $_POST['OSVA_2'], $_POST['OSADD_2'], $_POST['OSNEARVA_2'] ?? '', $_POST['ODMIDADD_2'], $_POST['OSMIDADD_2'],
            0 + $_POST['RX_TYPE_2'], $_POST['COMMENTS_2'] ?? '',
            $_POST['ODHPD_2'], $_POST['ODHBASE_2'], $_POST['ODVPD_2'], $_POST['ODVBASE_2'], $_POST['ODSLABOFF_2'], $_POST['ODVERTEXDIST_2'],
            $_POST['OSHPD_2'], $_POST['OSHBASE_2'], $_POST['OSVPD_2'], $_POST['OSVBASE_2'], $_POST['OSSLABOFF_2'], $_POST['OSVERTEXDIST_2'],
            $_POST['ODMPDD_2'], $_POST['ODMPDN_2'], $_POST['OSMPDD_2'], $_POST['OSMPDN_2'], $_POST['BPDD_2'], $_POST['BPDN_2'], $_POST['LENS_MATERIAL_2'],
            $LENS_TREATMENTS_2, $posted['ODPRISM_2'] ?? '', $posted['OSPRISM_2'] ?? '',
            $_POST['ORODSPH_2'] ?? '', $_POST['ORODCYL_2'] ?? '', $_POST['ORODAXIS_2'] ?? '', $_POST['ORODADD_2'] ?? '', $_POST['ORODMIDADD_2'] ?? '', $posted['ORODPRISM_2'] ?? '', $_POST['ORODVA_2'] ?? '', $_POST['ORODNEARVA_2'] ?? '',
            $_POST['OROSSPH_2'] ?? '', $_POST['OROSCYL_2'] ?? '', $_POST['OROSAXIS_2'] ?? '', $_POST['OROSADD_2'] ?? '', $_POST['OROSMIDADD_2'] ?? '', $posted['OROSPRISM_2'] ?? '', $_POST['OROSVA_2'] ?? '', $_POST['OROSNEARVA_2'] ?? '', $_POST['ORCOMMENTS_2'] ?? '']);
        $rx_number++;
    } else {
        $query = "DELETE FROM form_eye_mag_wearing where ENCOUNTER=? and PID=? and FORM_ID=? and RX_NUMBER=?";
        sqlQuery($query, [$encounter, $pid, $form_id, '2']);
    }
    if (($posted['W_3'] ?? '') == '1') {
        //store W_3
        $query = "REPLACE INTO `form_eye_mag_wearing` (`ENCOUNTER` ,`FORM_ID` ,`PID` ,`RX_NUMBER` ,`ODSPH` ,`ODCYL` ,`ODAXIS` ,
        `ODVA` ,`ODADD` ,`ODNEARVA` ,`OSSPH` ,`OSCYL` ,`OSAXIS` ,
        `OSVA` ,`OSADD` ,`OSNEARVA` ,`ODMIDADD` ,`OSMIDADD` ,
        `RX_TYPE` ,`COMMENTS`,
        `ODHPD`,`ODHBASE`,`ODVPD`,`ODVBASE`,`ODSLABOFF`,`ODVERTEXDIST`,
        `OSHPD`,`OSHBASE`,`OSVPD`,`OSVBASE`,`OSSLABOFF`,`OSVERTEXDIST`,
        `ODMPDD`,`ODMPDN`,`OSMPDD`,`OSMPDN`,`BPDD`,`BPDN`,`LENS_MATERIAL`,
        `LENS_TREATMENTS`,`ODPRISM`,`OSPRISM`,
            `ORODSPH`,`ORODCYL`,`ORODAXIS`,`ORODADD`,`ORODMIDADD`,`ORODPRISM`,`ORODVA`,`ORODNEARVA`,
            `OROSSPH`,`OROSCYL`,`OROSAXIS`,`OROSADD`,`OROSMIDADD`,`OROSPRISM`,`OROSVA`,`OROSNEARVA`,`ORCOMMENTS`
        ) VALUES (" . implode(',', array_fill(0, 59, '?')) . ")";
        $LENS_TREATMENTS_3 = implode("|", array_map(EyeFormData::text(...), is_array($posted['LENS_TREATMENTS_3'] ?? null) ? $posted['LENS_TREATMENTS_3'] : []));
        sqlQuery($query, [$encounter, $form_id, $pid, $rx_number, $posted['ODSPH_3'] ?? '', $posted['ODCYL_3'] ?? '', $posted['ODAXIS_3'] ?? '',
            $posted['ODVA_3'] ?? '', $posted['ODADD_3'] ?? '', $posted['ODNEARVA_3'] ?? '', $posted['OSSPH_3'] ?? '', $posted['OSCYL_3'] ?? '', $posted['OSAXIS_3'] ?? '',
            $posted['OSVA_3'] ?? '', $posted['OSADD_3'] ?? '', $posted['OSNEARVA_3'] ?? '', $posted['ODMIDADD_3'] ?? '', $posted['OSMIDADD_3'] ?? '',
            EyeFormData::integer($posted['RX_TYPE_3'] ?? 0), $posted['COMMENTS_3'] ?? '',
            $posted['ODHPD_3'] ?? '', $posted['ODHBASE_3'] ?? '', $posted['ODVPD_3'] ?? '', $posted['ODVBASE_3'] ?? '', $posted['ODSLABOFF_3'] ?? '', $posted['ODVERTEXDIST_3'] ?? '',
            $posted['OSHPD_3'] ?? '', $posted['OSHBASE_3'] ?? '', $posted['OSVPD_3'] ?? '', $posted['OSVBASE_3'] ?? '', $posted['OSSLABOFF_3'] ?? '', $posted['OSVERTEXDIST_3'] ?? '',
            $posted['ODMPDD_3'] ?? '', $posted['ODMPDN_3'] ?? '', $posted['OSMPDD_3'] ?? '', $posted['OSMPDN_3'] ?? '', $posted['BPDD_3'] ?? '', $posted['BPDN_3'] ?? '', $posted['LENS_MATERIAL_3'] ?? '',
            $LENS_TREATMENTS_3, $posted['ODPRISM_3'] ?? '', $posted['OSPRISM_3'] ?? '',
            $posted['ORODSPH_3'] ?? '', $posted['ORODCYL_3'] ?? '', $posted['ORODAXIS_3'] ?? '', $posted['ORODADD_3'] ?? '', $posted['ORODMIDADD_3'] ?? '', $posted['ORODPRISM_3'] ?? '', $posted['ORODVA_3'] ?? '', $posted['ORODNEARVA_3'] ?? '',
            $posted['OROSSPH_3'] ?? '', $posted['OROSCYL_3'] ?? '', $posted['OROSAXIS_3'] ?? '', $posted['OROSADD_3'] ?? '', $posted['OROSMIDADD_3'] ?? '', $posted['OROSPRISM_3'] ?? '', $posted['OROSVA_3'] ?? '', $posted['OROSNEARVA_3'] ?? '', $posted['ORCOMMENTS_3'] ?? '']);
        $rx_number++;
    } else {
        $query = "DELETE FROM form_eye_mag_wearing where ENCOUNTER=? and PID=? and FORM_ID=? and RX_NUMBER=?";
        sqlQuery($query, [$encounter, $pid, $form_id, '3']);
    }
    if (($posted['W_4'] ?? '') == '1') {
        //store W_4
        $query = "REPLACE INTO `form_eye_mag_wearing` (`ENCOUNTER` ,`FORM_ID` ,`PID` ,`RX_NUMBER` ,`ODSPH` ,`ODCYL` ,`ODAXIS` ,
        `ODVA` ,`ODADD` ,`ODNEARVA` ,`OSSPH` ,`OSCYL` ,`OSAXIS` ,
        `OSVA` ,`OSADD` ,`OSNEARVA` ,`ODMIDADD` ,`OSMIDADD` ,
        `RX_TYPE` ,`COMMENTS`,
        `ODHPD`,`ODHBASE`,`ODVPD`,`ODVBASE`,`ODSLABOFF`,`ODVERTEXDIST`,
        `OSHPD`,`OSHBASE`,`OSVPD`,`OSVBASE`,`OSSLABOFF`,`OSVERTEXDIST`,
        `ODMPDD`,`ODMPDN`,`OSMPDD`,`OSMPDN`,`BPDD`,`BPDN`,`LENS_MATERIAL`,
        `LENS_TREATMENTS`,`ODPRISM`,`OSPRISM`,
            `ORODSPH`,`ORODCYL`,`ORODAXIS`,`ORODADD`,`ORODMIDADD`,`ORODPRISM`,`ORODVA`,`ORODNEARVA`,
            `OROSSPH`,`OROSCYL`,`OROSAXIS`,`OROSADD`,`OROSMIDADD`,`OROSPRISM`,`OROSVA`,`OROSNEARVA`,`ORCOMMENTS`
        ) VALUES (" . implode(',', array_fill(0, 59, '?')) . ")";
        $LENS_TREATMENTS_4 = implode("|", array_map(EyeFormData::text(...), is_array($posted['LENS_TREATMENTS_4'] ?? null) ? $posted['LENS_TREATMENTS_4'] : []));
        sqlQuery($query, [$encounter, $form_id, $pid, $rx_number, $posted['ODSPH_4'] ?? '', $posted['ODCYL_4'] ?? '', $posted['ODAXIS_4'] ?? '',
            $posted['ODVA_4'] ?? '', $posted['ODADD_4'] ?? '', $posted['ODNEARVA_4'] ?? '', $posted['OSSPH_4'] ?? '', $posted['OSCYL_4'] ?? '', $posted['OSAXIS_4'] ?? '',
            $posted['OSVA_4'] ?? '', $posted['OSADD_4'] ?? '', $posted['OSNEARVA_4'] ?? '', $posted['ODMIDADD_4'] ?? '', $posted['OSMIDADD_4'] ?? '',
            EyeFormData::integer($posted['RX_TYPE_4'] ?? 0), $posted['COMMENTS_4'] ?? '',
            $posted['ODHPD_4'] ?? '', $posted['ODHBASE_4'] ?? '', $posted['ODVPD_4'] ?? '', $posted['ODVBASE_4'] ?? '', $posted['ODSLABOFF_4'] ?? '', $posted['ODVERTEXDIST_4'] ?? '',
            $posted['OSHPD_4'] ?? '', $posted['OSHBASE_4'] ?? '', $posted['OSVPD_4'] ?? '', $posted['OSVBASE_4'] ?? '', $posted['OSSLABOFF_4'] ?? '', $posted['OSVERTEXDIST_4'] ?? '',
            $posted['ODMPDD_4'] ?? '', $posted['ODMPDN_4'] ?? '', $posted['OSMPDD_4'] ?? '', $posted['OSMPDN_4'] ?? '', $posted['BPDD_4'] ?? '', $posted['BPDN_4'] ?? '', $posted['LENS_MATERIAL_4'] ?? '',
            $LENS_TREATMENTS_4, $posted['ODPRISM_4'] ?? '', $posted['OSPRISM_4'] ?? '',
            $posted['ORODSPH_4'] ?? '', $posted['ORODCYL_4'] ?? '', $posted['ORODAXIS_4'] ?? '', $posted['ORODADD_4'] ?? '', $posted['ORODMIDADD_4'] ?? '', $posted['ORODPRISM_4'] ?? '', $posted['ORODVA_4'] ?? '', $posted['ORODNEARVA_4'] ?? '',
            $posted['OROSSPH_4'] ?? '', $posted['OROSCYL_4'] ?? '', $posted['OROSAXIS_4'] ?? '', $posted['OROSADD_4'] ?? '', $posted['OROSMIDADD_4'] ?? '', $posted['OROSPRISM_4'] ?? '', $posted['OROSVA_4'] ?? '', $posted['OROSNEARVA_4'] ?? '', $posted['ORCOMMENTS_4'] ?? '']);
        $rx_number++;
    } else {
        $query = "DELETE FROM form_eye_mag_wearing where ENCOUNTER=? and PID=? and FORM_ID=? and RX_NUMBER=?";
        sqlQuery($query, [$encounter, $pid, $form_id, '4']);
    }
    if (($posted['W_5'] ?? '') == '1') {
        // Store the fifth panel too; the UI has long offered five Wear panels.
        $query = "REPLACE INTO `form_eye_mag_wearing` (`ENCOUNTER` ,`FORM_ID` ,`PID` ,`RX_NUMBER` ,`ODSPH` ,`ODCYL` ,`ODAXIS` ,
        `ODVA` ,`ODADD` ,`ODNEARVA` ,`OSSPH` ,`OSCYL` ,`OSAXIS` ,
        `OSVA` ,`OSADD` ,`OSNEARVA` ,`ODMIDADD` ,`OSMIDADD` ,
        `RX_TYPE` ,`COMMENTS`,
        `ODHPD`,`ODHBASE`,`ODVPD`,`ODVBASE`,`ODSLABOFF`,`ODVERTEXDIST`,
        `OSHPD`,`OSHBASE`,`OSVPD`,`OSVBASE`,`OSSLABOFF`,`OSVERTEXDIST`,
        `ODMPDD`,`ODMPDN`,`OSMPDD`,`OSMPDN`,`BPDD`,`BPDN`,`LENS_MATERIAL`,
        `LENS_TREATMENTS`,`ODPRISM`,`OSPRISM`,
            `ORODSPH`,`ORODCYL`,`ORODAXIS`,`ORODADD`,`ORODMIDADD`,`ORODPRISM`,`ORODVA`,`ORODNEARVA`,
            `OROSSPH`,`OROSCYL`,`OROSAXIS`,`OROSADD`,`OROSMIDADD`,`OROSPRISM`,`OROSVA`,`OROSNEARVA`,`ORCOMMENTS`
        ) VALUES (" . implode(',', array_fill(0, 59, '?')) . ")";
        $LENS_TREATMENTS_5 = implode("|", array_map(EyeFormData::text(...), is_array($posted['LENS_TREATMENTS_5'] ?? null) ? $posted['LENS_TREATMENTS_5'] : []));
        QueryUtils::querySingleRow($query, [$encounter, $form_id, $pid, $rx_number, $posted['ODSPH_5'] ?? '', $posted['ODCYL_5'] ?? '', $posted['ODAXIS_5'] ?? '',
            $posted['ODVA_5'] ?? '', $posted['ODADD_5'] ?? '', $posted['ODNEARVA_5'] ?? '', $posted['OSSPH_5'] ?? '', $posted['OSCYL_5'] ?? '', $posted['OSAXIS_5'] ?? '',
            $posted['OSVA_5'] ?? '', $posted['OSADD_5'] ?? '', $posted['OSNEARVA_5'] ?? '', $posted['ODMIDADD_5'] ?? '', $posted['OSMIDADD_5'] ?? '',
            EyeFormData::integer($posted['RX_TYPE_5'] ?? 0), $posted['COMMENTS_5'] ?? '',
            $posted['ODHPD_5'] ?? '', $posted['ODHBASE_5'] ?? '', $posted['ODVPD_5'] ?? '', $posted['ODVBASE_5'] ?? '', $posted['ODSLABOFF_5'] ?? '', $posted['ODVERTEXDIST_5'] ?? '',
            $posted['OSHPD_5'] ?? '', $posted['OSHBASE_5'] ?? '', $posted['OSVPD_5'] ?? '', $posted['OSVBASE_5'] ?? '', $posted['OSSLABOFF_5'] ?? '', $posted['OSVERTEXDIST_5'] ?? '',
            $posted['ODMPDD_5'] ?? '', $posted['ODMPDN_5'] ?? '', $posted['OSMPDD_5'] ?? '', $posted['OSMPDN_5'] ?? '', $posted['BPDD_5'] ?? '', $posted['BPDN_5'] ?? '', $posted['LENS_MATERIAL_5'] ?? '',
            $LENS_TREATMENTS_5, $posted['ODPRISM_5'] ?? '', $posted['OSPRISM_5'] ?? '',
            $posted['ORODSPH_5'] ?? '', $posted['ORODCYL_5'] ?? '', $posted['ORODAXIS_5'] ?? '', $posted['ORODADD_5'] ?? '', $posted['ORODMIDADD_5'] ?? '', $posted['ORODPRISM_5'] ?? '', $posted['ORODVA_5'] ?? '', $posted['ORODNEARVA_5'] ?? '',
            $posted['OROSSPH_5'] ?? '', $posted['OROSCYL_5'] ?? '', $posted['OROSAXIS_5'] ?? '', $posted['OROSADD_5'] ?? '', $posted['OROSMIDADD_5'] ?? '', $posted['OROSPRISM_5'] ?? '', $posted['OROSVA_5'] ?? '', $posted['OROSNEARVA_5'] ?? '', $posted['ORCOMMENTS_5'] ?? '']);
        $rx_number++;
    } else {
        $query = "DELETE FROM form_eye_mag_wearing where ENCOUNTER=? and PID=? and FORM_ID=? and RX_NUMBER=?";
        QueryUtils::querySingleRow($query, [$encounter, $pid, $form_id, '5']);
    }

    for ($i = $rx_number; $i < 6; $i++) {
        $query = "DELETE FROM form_eye_mag_wearing where ENCOUNTER=? and PID=? and FORM_ID=? and RX_NUMBER=?";
        sqlQuery($query, [$encounter, $pid, $form_id, $i]);
    }
    //now return the obj
    $send['IMPPLAN_items'] = build_IMPPLAN_items($pid, $form_id);
    $send['Clinical'] = start_your_engines($_REQUEST);
    $send['PMH_panel'] = display_PMSFH('2');
    $PMSFH = build_PMSFH($pid);
    $send['right_panel'] = show_PMSFH_panel($PMSFH);
    $send['PMSFH'] = $PMSFH[0];
    $send['Coding'] = build_CODING_items($pid, $encounter);

    echo json_encode($send);
    exit;
} elseif (($_REQUEST["mode"]  ?? '') == "retrieve") {
    if ($_REQUEST['PRIORS_query']) {
        if ($_REQUEST['zone'] == 'REFRACTIONS') {
            $result = eye_mag_prior_refractions($pid, $input['orig_id'], 3);

            foreach ($result as $visit) {
                echo display_PRIOR_section('REFRACTIONS', $visit['id'], $visit['id'], $pid);
            }
            exit;
        } else {
            echo display_PRIOR_section($_REQUEST['zone'], $_REQUEST['orig_id'], $_REQUEST['id_to_show'], $pid);
            exit;
        }
    }
}

/**
 * Save the canvas drawings
 */

if ($_REQUEST['canvas'] ?? '') {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!$pid || !$encounter || !$zone || !($posted['imgBase64'] ?? '')) {
        http_response_code(400);
        exit;
    }
    $rawImage = EyeFormData::text($posted['imgBase64']);

    $rawEncounter = $request->request->get('encounter', $request->query->get('encounter', ''));
    $drawingForm = EyeFormData::row(QueryUtils::querySingleRow(
        'SELECT form_id, encounter FROM forms WHERE form_id=? AND pid=? AND formdir=? AND deleted=0 LIMIT 1',
        [EyeFormData::integer($id), EyeFormData::integer($pid), 'eye_mag']
    ));
    $formEncounter = EyeFormData::integer($drawingForm['encounter'] ?? 0);
    $requestedEncounter = EyeFormData::integer($rawEncounter);
    if (EyeFormData::integer($drawingForm['form_id'] ?? 0) <= 0
        || ($requestedEncounter > 0 && $requestedEncounter !== $formEncounter)
        || EyeFormData::text($input['canvas'] ?? '') !== $zone) {
        http_response_code(404);
        exit;
    }
    $encounter = (string) $formEncounter;

    $side = "OU";
    $base_name = $pid . "_" . $encounter . "_" . $side . "_" . $zone . "_VIEW";
    $filename = $base_name . ".jpg";

    $drawingZones = ['HPI', 'PMH', 'EXT', 'ANTSEG', 'RETINA', 'SDRETINA', 'NEURO', 'IMPPLAN'];
    if (!in_array($zone, $drawingZones, true)) {
        http_response_code(400);
        echo "Invalid drawing zone.";
        exit;
    }
    $overlayJson = EyeFormData::text($posted['overlayJson'] ?? '[]');
    $decodedOverlay = json_decode($overlayJson, true);
    if (!is_array($decodedOverlay) || strlen($overlayJson) > 1048576) {
        http_response_code(400);
        echo "Invalid drawing annotation data.";
        exit;
    }
    $backgroundKey = EyeFormData::text($posted['backgroundKey'] ?? '');
    if (!eye_mag_drawing_background_key_valid($backgroundKey, $zone)) {
        http_response_code(400);
        echo "Invalid drawing background.";
        exit;
    }
    $rasterMode = EyeFormData::text($posted['rasterMode'] ?? '');
    if ($zone === 'NEURO' && $rasterMode === '') {
        // Older clients save only a flattened image; do not restore an outdated separate base.
        $rasterMode = 'legacy';
    }
    $rasterBase = null;
    $hadRasterBase = false;
    if ($zone === 'NEURO') {
        if (!in_array($rasterMode, ['separate', 'legacy'], true)) {
            http_response_code(400);
            exit;
        }
        $rasterUrl = EyeFormData::text($posted['rasterBase'] ?? '');
        if ($rasterMode === 'legacy') {
            $priorRaster = EyeFormData::row(QueryUtils::querySingleRow(
                'SELECT raster_base IS NOT NULL AS has_base FROM form_eye_mag_drawing_overlays WHERE form_id=? AND pid=? AND zone=?',
                [EyeFormData::integer($id), EyeFormData::integer($pid), $zone]
            ));
            $hadRasterBase = EyeFormData::integer($priorRaster['has_base'] ?? 0) === 1;
        }
        if ($rasterMode === 'separate' || $rasterUrl !== '') {
            $prefix = 'data:image/png;base64,';
            if (!str_starts_with($rasterUrl, $prefix) || strlen($rasterUrl) > 7 * 1024 * 1024) {
                http_response_code(400);
                exit;
            }
            $decodedRaster = base64_decode(substr($rasterUrl, strlen($prefix)), true);
            if ($decodedRaster === false || strlen($decodedRaster) > 5 * 1024 * 1024
                || !str_starts_with($decodedRaster, "\x89PNG\r\n\x1a\n")) {
                http_response_code(400);
                exit;
            }
            $rasterSize = getimagesizefromstring($decodedRaster);
            if ($rasterSize === false || $rasterSize[0] !== 450 || $rasterSize[1] !== 250 || $rasterSize['mime'] !== 'image/png') {
                http_response_code(400);
                exit;
            }
            $rasterBase = $decodedRaster;
        }
    }
    QueryUtils::sqlStatementThrowException(
        "INSERT INTO form_eye_mag_drawing_overlays
            (form_id, pid, zone, overlay_json, background_key, updated_at)
         VALUES (?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE pid=VALUES(pid), overlay_json=VALUES(overlay_json),
             background_key=VALUES(background_key), updated_at=NOW()",
        [EyeFormData::integer($id), EyeFormData::integer($pid), $zone, $overlayJson, $backgroundKey]
    );
    if ($zone === 'NEURO') {
        QueryUtils::sqlStatementThrowException(
            "UPDATE form_eye_neuro SET NEURO_DRAWING_JSON=? WHERE id=? AND pid=?",
            [$overlayJson, EyeFormData::integer($id), EyeFormData::integer($pid)]
        );
    }

    // Retain the previous image until the replacement and its separate raster are saved.
    $sql = "SELECT * from documents where documents.name = ? AND foreign_id = ? AND encounter_id = ? AND deleted = 0 ORDER BY id DESC";
    $ans1 = sqlQuery($sql, [$filename, EyeFormData::integer($pid), EyeFormData::integer($encounter)]);
    $category_id = 1; // addNewDocument() falls back to the default category when none matches.
    $catRes = sqlStatement("SELECT id FROM categories WHERE name = 'Drawings - Eye' OR name LIKE 'Drawings%' ORDER BY (name = 'Drawings - Eye') DESC LIMIT 1");
    $catRow = sqlFetchArray($catRes);
    $catId = EyeFormData::integer($catRow['id'] ?? 0);
    if ($catId > 0) {
        $category_id = $catId;
    }

    $type = "image/jpeg"; // all our canvases are this type
    $data = $rawImage;
    $data = substr($data, strpos($data, ",") + 1);
    $data = base64_decode($data);
    $size = strlen($data);

    $return = addNewDocument($filename, $type, $rawImage, 0, $size, $session->get('authUserID'), $pid, $category_id);
    $doc_id = is_array($return) ? EyeFormData::integer($return['doc_id'] ?? 0) : 0;
    if ($doc_id <= 0) {
        http_response_code(500);
        exit;
    }
    $sql = "UPDATE documents set encounter_id=? where id=?"; //link it to this encounter
    sqlQuery($sql, [$encounter, $doc_id]);

    if ($zone === 'NEURO') {
        // Do not write patient image bytes into the SQL audit log.
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_eye_mag_drawing_overlays SET raster_base=?, raster_legacy=? WHERE form_id=? AND pid=? AND zone=?',
            [$rasterBase, $rasterMode === 'legacy' ? 1 : 0, EyeFormData::integer($id), EyeFormData::integer($pid), $zone],
            true
        );
    }

    $preserveLegacyOriginal = $zone === 'NEURO' && $rasterMode === 'legacy' && !$hadRasterBase;
    if (($ans1['id'] ?? '') && EyeFormData::integer($ans1['id']) !== $doc_id && !$preserveLegacyOriginal) {
        $oldId = EyeFormData::integer($ans1['id']);
        sqlQuery('DELETE FROM categories_to_documents WHERE document_id = ?', [$oldId]);
        sqlQuery('DELETE FROM documents WHERE id = ? AND foreign_id = ? AND encounter_id = ?', [$oldId, EyeFormData::integer($pid), EyeFormData::integer($encounter)]);
        $file = substr(EyeFormData::text($ans1['url'] ?? ''), 7);
        foreach (glob($file) ?: [] as $fileToDelete) {
            unlink($fileToDelete);
        }
    }

    echo "doc stored.";
    exit;
}

// Both copy-forward callers post these; the typed getters hand back strings, so
// the enums are the only thing that still has to recognize the value.
if ($request->request->getString('copy') !== '') {
    $requestedZone = $request->request->getString('zone');
    $copyFrom = $request->request->getString('copy_from');
    $copyMode = Zone::tryFrom($requestedZone) ?? CopyMode::tryFrom($requestedZone);

    // A patient id reaches here as either the session's int or a request string;
    // anything else is not a patient and must not be stringified into the query.
    if ($copyMode !== null && (is_string($pid) || is_int($pid))) {
        copy_forward($copyMode, $copyFrom, (string) $pid);
    } else {
        // The browser asked for this with dataType: 'json'; an empty body is a parse error.
        echo json_encode([]);
    }
    return;
}

function debug($local_var): void
{
    echo "<pre><BR>We are in the debug function.<BR>";
    echo "Passed variable = " . $local_var . " <BR>";
    print_r($local_var);
    exit;
}

/* From original issue.php */

function eye_mag_row_delete(string $table, string $where): void
{
    $query = "SELECT * FROM " . escape_table_name($table) . " WHERE $where";
    $tres = sqlStatement($query);
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $count = 0;
    while ($trow = sqlFetchArray($tres)) {
        $logstring = "";
        foreach ($trow as $key => $value) {
            if (Utilities::isDateEmpty($value)) {
                continue;
            }

            if ($logstring) {
                $logstring .= " ";
            }

            $logstring .= $key . "='" . addslashes((string) $value) . "'";
        }

        EventAuditLogger::getInstance()->newEvent("delete", $session->get('authUser'), $session->get('authProvider'), 1, "$table: $logstring");
        ++$count;
    }

    if ($count) {
        $query = "DELETE FROM " . escape_table_name($table) . " WHERE $where";
        sqlStatement($query);
    }
}

exit;
?>
