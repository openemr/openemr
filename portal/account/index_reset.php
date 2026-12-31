<?php

/**
 * Credential Changes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019-2021 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$ignoreAuth_onsite_portal = false;
$ignoreAuth = false;
// Will start the (patient) portal OpenEMR session/cookie.
// Need access to classes, so run autoloader now instead of in globals.php.
require_once(__DIR__ . "/../../vendor/autoload.php");
$globalsBag = OEGlobalsBag::getInstance();
$session = SessionWrapperFactory::getInstance()->getActiveSession();


// kick out if patient not authenticated
if (!empty($session->get('pid')) && !empty($session->get('patient_portal_onsite_two'))) {
    $ignoreAuth_onsite_portal = true;
} else {
    $landingpage = "./../index.php?" . QueryString::build(['site' => (string) $session->get('site_id', '')]);
    SessionWrapperFactory::getInstance()->destroyPortalSession();
    header('Location: ' . $landingpage . '&w');
    exit;
}
require_once(__DIR__ . '/../../interface/globals.php');
require_once(__DIR__ . "/../lib/appsql.class.php");


$logit = new ApplicationTable();
// exit if portal is turned off
if (!$globalsBag->getBoolean('portal_onsite_two_enable')) {
    echo xlt('Patient Portal is turned off');
    exit;
}
if (!empty($_POST)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: "portal_index_reset", dieOnFail: true);
}
SessionUtil::setSession('credentials_update', 1);

DEFINE("TBL_PAT_ACC_ON", "patient_access_onsite");
DEFINE("COL_ID", "id");
DEFINE("COL_PID", "pid");
DEFINE("COL_POR_PWD", "portal_pwd");
DEFINE("COL_POR_USER", "portal_username");
DEFINE("COL_POR_LOGINUSER", "portal_login_username");
DEFINE("COL_POR_PWD_STAT", "portal_pwd_status");

$sql = "SELECT " . implode(",", [COL_ID, COL_PID, COL_POR_PWD, COL_POR_USER, COL_POR_LOGINUSER, COL_POR_PWD_STAT]) .
    " FROM " . TBL_PAT_ACC_ON . " WHERE pid = ?";
$auth = QueryUtils::querySingleRow($sql, [$session->get('pid')], log: false);
if (!is_array($auth)) {
    throw new \RuntimeException('No portal credentials for the signed-in patient.');
}
$password = trim($_POST['pass_current'] ?? '');
unset($_POST['pass_current']);

$password_new = trim($_POST['pass_new'] ?? '');
$errmsg = "";
unset($_POST['pass_new']);
$isSaved = false;
$valid = ((!empty(trim($_POST['uname'] ?? ''))) &&
    (!empty(trim($_POST['login_uname'] ?? ''))) &&
    (!empty($password)) &&
    (trim((string) $_POST['uname']) == $auth[COL_POR_USER]) &&
    (AuthHash::passwordVerify($password, $auth[COL_POR_PWD])));
if (isset($_POST['submit'])) {
    if (!$valid) {
        $errmsg = xl("The credentials you entered were invalid.");
        $logit->portalLog('Credential update attempt', '', ($_POST['uname'] . ':unknown'), '', '0');
    } else {
        $sql = " UPDATE " . TBL_PAT_ACC_ON . " SET ";
        $bind = [];
        $updateFields = [];
        if (!empty($password_new)) {
            $new_hash = (new AuthHash())->passwordHash($password_new);
            unset($password_new);
            if (empty($new_hash)) {
                // Something is seriously wrong
                error_log('OpenEMR Error : OpenEMR is not working because unable to create a hash.');
                die("OpenEMR Error : OpenEMR is not working because unable to create a hash.");
            }
            $updateFields[] = COL_POR_PWD . "=? ";
            $bind[] = $new_hash;
        }
        if (!empty($_POST['login_uname'])) {
            $updateFields[] = COL_POR_LOGINUSER . "=? ";
            $bind[] = $_POST['login_uname'];
        }
        // update username or password or both fields.
        if (!empty($updateFields)) {
            $sqlUpdatePwd = $sql . implode(",", $updateFields) . " WHERE " . COL_ID . "=?";
            $bind[] = $auth[COL_ID];
            QueryUtils::sqlStatementThrowException($sqlUpdatePwd, $bind, noLog: true);
        }
        $isSaved = true;
    }
}

$vars = [
    'isSubmit' => !empty($_POST['submit'])
    ,'auth' => $auth
    ,'pid' => $session->get('pid')
    ,'errMsg' => $errmsg
    ,'isSaved' => $isSaved
];
try {
    echo ServiceContainer::getTwig()->render("portal/portal-credentials-settings.html.twig", $vars);
} catch (\Throwable $exception) {
    (new \OpenEMR\Common\Logging\SystemLogger())->error($exception->getMessage(), ['exception' => $exception]);
    die(xlt("Failed to render twig file"));
}
