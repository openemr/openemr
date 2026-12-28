<?php

/**
 * Patient Portal
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2016-2021 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Need to unwrap data to ensure user/patient is authorized
$data = json_decode(file_get_contents("php://input"), false, 512);
if (!$data instanceof \stdClass) {
    // No or malformed request body (for example the URL opened in a browser): refuse cleanly.
    require_once __DIR__ . '/../../../vendor/autoload.php';
    (new \Symfony\Component\HttpFoundation\Response('', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST))->send();
    exit();
}
$data = (array) $data;
$req_pid = $data['pid'] ?? null;
$user = $data['user'] ?? null;
$type = $data['type'] ?? null;
$isPortal = $data['is_portal'] ?? null;
$signer = '';
$ignoreAuth = false;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Session\SessionWrapperFactory;

// this script is used by both the patient portal and main openemr; below does authorization.
if ($isPortal) {
    // Will start the (patient) portal OpenEMR session/cookie.
    // Need access to classes, so run autoloader now instead of in globals.php.
    require_once(__DIR__ . "/../../../vendor/autoload.php");
    $session = SessionWrapperFactory::getInstance()->getPortalSession();

    if ($session->has('pid') && $session->has('patient_portal_onsite_two')) {
        // authorized by patient portal
        $req_pid = $session->get('pid');
        $ignoreAuth_onsite_portal = true;

        // Portal users can only sign for themselves - override any user value from POST
        // This must match save-signature.php which also sets $user = $req_pid
        $user = $req_pid;
    } else {
        SessionWrapperFactory::getInstance()->destroyPortalSession();
        echo '"error"';
        exit();
    }
}
require_once("../../../interface/globals.php");
$session = SessionWrapperFactory::getInstance()->getActiveSession();

if ($isPortal) {
    // Portal users can only view patient signatures, not admin signatures
    if ($type === 'admin-signature') {
        AccessDeniedHelper::deny('Portal user attempted to view admin signature');
    }
} else {
    if ($user != $session->get('authUserID')) {
        AccessDeniedHelper::deny('User ID mismatch in show-signature');
    }
}

$created = time();
$lastmod = date('Y-m-d H:i:s');
$status = 'filed';
$info_query = [];
$isAdmin = ($type === 'admin-signature');
if ($isAdmin) {
    $req_pid = 0;
}
if ($type === 'witness-signature') {
    echo '"Witness Signature"';
    exit();
}
if ($req_pid === 0 || empty($user)) {
    if (!$isAdmin) {
        echo '"error not an admin"';
        exit();
    }
}

if (($data['mode'] ?? null) === 'fetch_info') {
    $stmt = "Select CONCAT(IFNULL(fname,''), ' ',IFNULL(lname,'')) as userName From users Where id = ?";
    $user_result = sqlQuery($stmt, [$user]) ?: [];
    $stmt = "Select CONCAT(IFNULL(fname,''), ' ',IFNULL(lname,'')) as ptName From patient_data Where pid = ?";
    $pt_result = sqlQuery($stmt, [$req_pid]) ?: [];
    $signature = [];
    $info_query = $pt_result ? array_merge($pt_result, $user_result, $signature) : array_merge($user_result, $signature);

    $signer = $isAdmin ? $user_result['userName'] : $pt_result['ptName'];
    if (!$signer) {
        echo '"error"';
        exit();
    }
}

if ($isAdmin) {
    $req_pid = 0;
    $row = sqlQuery("SELECT pid,status,sig_image,type,user FROM onsite_signatures WHERE user=? && type=?", [$user, $type]);
} else {
    $row = sqlQuery("SELECT pid,status,sig_image,type,user FROM onsite_signatures WHERE pid=? And user=?", [$req_pid, $user]);
}

if (!($row['pid'] ?? null) && !($row['user'] ?? null)) {
    $status = 'waiting';
    $qstr = "INSERT INTO onsite_signatures (pid,lastmod,status,type,user,signator,created) VALUES (?,?,?,?,?,?,?)";
    sqlStatement($qstr, [$req_pid, $lastmod, $status, $type, $user, $signer, $created]);
}

if (($row['status'] ?? null) == 'filed') {
    if (($data['mode'] ?? null) === 'fetch_info') {
        $info_query['signature'] = $row['sig_image'];
        echo js_escape($info_query);
        exit();
    }
    echo js_escape($row['sig_image']);
} elseif (($row['status'] ?? null) == 'waiting' || $status === 'waiting') {
    $info_query['message'] = 'waiting';
    echo js_escape($info_query);
}

exit();
