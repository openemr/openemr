<?php

/**
 * /interface/main/messages/save.php
 *
 * Handles AJAX actions for the Message Center - recall CRUD, postcard/label
 * printing preparation, and message updates.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once "../../globals.php";

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\RecallService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if ($_REQUEST['action'] == "new_recall") {
    if (!AclMain::aclCheckCore('patients', 'appt')) {
        http_response_code(403);
        exit;
    }
    $targetPidInput = filter_input(INPUT_POST, 'pid', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_int($targetPidInput)) {
        http_response_code(400);
        exit;
    }
    $query = "SELECT * FROM patient_data WHERE pid=?";
    $result = sqlQuery($query, [$targetPidInput]);
    $result['age'] = RecallService::getAge(is_string($result['DOB'] ?? null) ? $result['DOB'] : '');
    // uuid is binary and will break json_encode in binary form (not needed, so will remove it from $result array)
    unset($result['uuid']);

    /**
     *  Did the clinician create a PLAN at the last visit?
     *  To do an in office test, and get paid for it,
     *  we must have an order (and a report of the findings).
     *  If the practice is using the eye form then uncomment the 5 lines below.
     *  It provides the PLAN and orders for next visit.
     *  As forms mature, there should be a uniform way to find the PLAN?
     *  And when that day comes we'll put it here...
     *  The other option is to use Visit Categories here.  Maybe both?  Consensus?
     */
    $query = "SELECT ORDER_DETAILS FROM form_eye_mag_orders WHERE pid=? AND ORDER_DATE_PLACED < NOW() ORDER BY ORDER_DATE_PLACED DESC LIMIT 1";
    $result2 = sqlQuery($query, [$targetPidInput]);
    if (!empty($result2)) {
        $result['PLAN'] = $result2['ORDER_DETAILS'];
    }

    $query = "SELECT * FROM openemr_postcalendar_events WHERE pc_pid =? ORDER BY pc_eventDate DESC LIMIT 1";
    $result2 = sqlQuery($query, [\OpenEMR\Services\AppointmentService::calendarPid($targetPidInput)]);
    if ($result2) { //if they were never actually scheduled this would be blank
        $result['DOLV']     = oeFormatShortDate($result2['pc_eventDate']);
        $result['provider'] = $result2['pc_aid'];
        $result['facility'] = $result2['pc_facility'];
    }
    /**
     * Is there an existing Recall in place already????
     * If so we need to use that info...
     */
    $query = "SELECT * FROM patient_recalls WHERE r_pid=?";
    $result3 = sqlQuery($query, [$targetPidInput]);
    if ($result3) {
        $result['recall_date']  = $result3['r_eventDate'];
        $result['PLAN']         = $result3['r_reason'];
        $result['facility']     = $result3['r_facility'];
        $result['provider']     = $result3['r_provider'];
    }
    echo json_encode($result);
    exit;
}

if (($_REQUEST['action'] == 'addRecall') || ($_REQUEST['add_new'])) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        http_response_code(403);
        exit;
    }
    $targetPidInput = filter_input(INPUT_POST, 'new_pid', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_int($targetPidInput)) {
        http_response_code(400);
        exit;
    }
    $recallInput = CurrentRequest::get()->request->all();
    $recallField = static function (string $key) use ($recallInput): string {
        $value = $recallInput[$key] ?? '';
        return is_scalar($value) ? (string) $value : '';
    };
    $data = [
        'new_pid' => $targetPidInput,
        'new_provider' => $recallField('new_provider') !== '' ? $recallField('new_provider') : $recallField('provider'),
        'new_facility' => $recallField('new_facility') !== '' ? $recallField('new_facility') : $recallField('facility'),
        'form_recall_date' => $recallField('form_recall_date'),
        'new_reason' => $recallField('new_reason') !== '' ? $recallField('new_reason') : $recallField('reason'),
    ];
    // Only include demographic fields when the user holds the write permission
    if (AclMain::aclCheckCore('patients', 'demo', '', 'write')) {
        $data += [
            'new_phone_home' => $recallInput['new_phone_home'] ?? null,
            'new_phone_cell' => $recallInput['new_phone_cell'] ?? null,
            'new_email' => $recallInput['new_email'] ?? null,
            'new_email_allow' => $recallInput['new_email_allow'] ?? null,
            'new_voice' => $recallInput['new_voice'] ?? null,
            'new_allowsms' => $recallInput['new_allowsms'] ?? null,
            'new_address' => $recallInput['new_address'] ?? null,
            'new_postal_code' => $recallInput['new_postal_code'] ?? null,
            'new_city' => $recallInput['new_city'] ?? null,
            'new_state' => $recallInput['new_state'] ?? null,
        ];
    }
    $saveError = null;
    try {
        (new RecallService())->saveWithDemographics($data);
    } catch (\InvalidArgumentException $e) {
        $saveError = $e->getMessage();
    }
    if ($saveError !== null) {
        http_response_code(400);
        echo json_encode(['error' => $saveError]);
        exit;
    }
    echo json_encode('saved');
    exit;
}

if ($_REQUEST['action'] == 'delete_Recall') {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        http_response_code(403);
        exit;
    }
    $recallIdInput = filter_input(INPUT_POST, 'r_ID', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_int($recallIdInput)) {
        http_response_code(400);
        exit;
    }
    $recallRow = QueryUtils::querySingleRow(
        'SELECT r_pid FROM patient_recalls WHERE r_ID = ?',
        [$recallIdInput],
    );
    if (!is_array($recallRow) || !is_numeric($recallRow['r_pid'] ?? null)) {
        http_response_code(404);
        exit;
    }
    (new RecallService())->deleteRecallByPidOrId((int) $recallRow['r_pid'], $recallIdInput);
    echo json_encode('deleted');
    exit;
}

if (($_REQUEST['action'] ?? '') == 'save_postcard_template') {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        http_response_code(403);
        echo json_encode(['error' => xl('Access denied')]);
        exit;
    }
    $val = CurrentRequest::get()->request->getString('postcard_top');
    $existing = QueryUtils::fetchRecords("SELECT gl_value FROM globals WHERE gl_name = 'recall_board_postcard_top' LIMIT 1");
    if ($existing !== []) {
        QueryUtils::sqlStatementThrowException("UPDATE globals SET gl_value = ? WHERE gl_name = 'recall_board_postcard_top'", [$val]);
    } else {
        QueryUtils::sqlStatementThrowException("INSERT INTO globals (gl_name, gl_value) VALUES ('recall_board_postcard_top', ?)", [$val]);
    }
    echo json_encode(['success' => true]);
    exit;
}

// Clear the pidList session whenever this page is loaded.
// session 'pidList' will hold array of patient ids
// which is then used to print 'postcards' and 'Address Labels'
// Thanks Terry!
SessionUtil::unsetSession('pidList');
$pid_list = [];

if ($_REQUEST['action'] == "process") {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        http_response_code(403);
        exit;
    }
    $new_pid = json_decode((string) $_POST['parameter'], true);
    $new_pc_eid = json_decode((string) $_POST['pc_eid'], true);

    $authUserID = $session->get('authUserID');
    if (($_POST['item'] == "phone") || (($_POST['item'] == "notes") && ($_POST['msg_notes'] > ''))) {
        $sql = "INSERT INTO recall_board_actions (msg_pc_eid, msg_type, msg_reply, msg_extra_text) VALUES (?,?,?,?)";
        sqlQuery($sql, ['recall_' . $new_pid[0], $_POST['item'], $authUserID, $_POST['msg_notes']]);
        return "done";
    }
    $pc_eidList = json_decode((string) $_POST['pc_eid'], true);
    $pidList = json_decode((string) $_POST['parameter'], true);
    $sessionSetArray = [];
    $sessionSetArray['pc_eidList'] = $pc_eidList[0];
    $sessionSetArray['pidList'] = $pidList;
    SessionUtil::setSession($sessionSetArray);

    if ($_POST['item'] == "postcards") {
        foreach ($pidList as $pid) {
            $sql = "INSERT INTO recall_board_actions (msg_pc_eid, msg_type, msg_reply, msg_extra_text) VALUES (?,?,?,?)";
            sqlQuery($sql, ['recall_' . $pid, $_POST['item'], $authUserID, 'Postcard printed locally']);
        }
    }
    if ($_POST['item'] == "labels") {
        foreach ($pidList as $pid) {
            $sql = "INSERT INTO recall_board_actions (msg_pc_eid, msg_type, msg_reply, msg_extra_text) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE msg_extra_text='Label repeat'";
            sqlQuery($sql, ['recall_' . $pid, $_POST['item'], $authUserID, 'Label printed locally']);
        }
    }
    echo text(json_encode($pidList));
    exit;
}
