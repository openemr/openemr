<?php

/**
 * For various specialty forms to call from dialog using the
 * Ajax, iFrame, Alert, Confirm or HTML modes. Just follow
 * the example patient previous names history form pattern shown below.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2021 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientNameHistoryService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$post_items = $_POST;

// Mirror the hosting demographics edit page ACL (demographics_full.php):
// saving previous names requires write or addonly; deleting requires write.
$requiredAccess = (($post_items['task_name_history'] ?? '') === 'delete') ? 'write' : ['write', 'addonly'];
if (!AclMain::aclCheckCore('patients', 'demo', '', $requiredAccess)) {
    AccessDeniedHelper::deny('Updating patient name history is not authorized');
}

if ($post_items['task_name_history'] === 'save') {
    nameHistorySave($post_items);
}
if ($post_items['task_name_history'] === 'delete') {
    nameHistoryDelete($post_items['id']);
}

function nameHistoryDelete($id): never
{
    $patientNameService = new PatientNameHistoryService();
    $is_ok = $patientNameService->deletePatientNameHistoryById($id);
    $is_ok =  empty($is_ok) ? xlt("Success") : xlt("Failed");
    echo js_escape($is_ok);
    exit;
}

function nameHistorySave($post_items): void
{
    // A previous name needs at least a first or a last name.
    $hasName = false;
    foreach (['previous_name_first', 'previous_name_last'] as $namePart) {
        $value = is_array($post_items) ? ($post_items[$namePart] ?? '') : '';
        $hasName = $hasName || (is_string($value) && trim($value) !== '');
    }

    $ret = [];
    if (!$hasName) {
        $ret['error'] = xl('Enter a first or last name.');
    } else {
        if (!empty($post_items['previous_name_enddate'])) {
            $date = new DateTime($post_items['previous_name_enddate']);
            $post_items['previous_name_enddate'] = $date->format('Y-m-d');
        }
        $patientNameService = new PatientNameHistoryService();
        $is_new = $patientNameService->createPatientNameHistory($post_items['pid'], $post_items);
        $name = $patientNameService->formatPreviousName($post_items);
        if (!empty($is_new)) {
            $ret['id'] = $is_new;
            $ret['name'] = $name;
        } else {
            $ret['error'] = xl('Previous name history already exist. Try again or Cancel.');
        }
    }

    echo js_escape($ret);
    exit;
}
