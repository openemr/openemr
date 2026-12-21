<?php

/**
 * Controller to handle user password change requests.
 *
 * <pre>
 * Expected REQUEST parameters
 * $_REQUEST['pk'] - The primary key being used for encryption. The browser would have requested this previously
 * $_REQUEST['curPass'] - ciphertext of the user's current password
 * $_REQUEST['newPass'] - ciphertext of the new password to use
 * $_REQUEST['newPass2']) - second copy of ciphertext of the new password to confirm proper user entry.
 * </pre>
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2013 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2013 OEMR
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// A user held for a required password change (PasswordChangeGate) posts here
$allowedDuringPasswordChange = true;
require_once("../globals.php");

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\PasswordChangeGate;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!empty($_POST)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
}

$curPass = $_REQUEST['curPass'];
$newPass = $_REQUEST['newPass'];
$newPass2 = $_REQUEST['newPass2'];

if ($newPass != $newPass2) {
    echo "<div class='alert alert-danger'>" . xlt("Passwords Don't match!") . "</div>";
    exit;
}

$authUtilsUpdatePassword = new AuthUtils();
$authUserID = $session->get('authUserID');
$success = $authUtilsUpdatePassword->updatePassword($authUserID, $authUserID, $curPass, $newPass);
if ($success) {
    $successMessage = text(xl('Password change successful'));
    if (PasswordChangeGate::isHeld($session)) {
        // The required change is made: end the held session, so the user signs in
        // again with the new password. Destroying the session ends the hold with it.
        // The link names the site, which the destroyed session no longer holds.
        $siteId = $session->get('site_id');
        authCloseSession();
        $successMessage .= ' <a href="../logout.php?site=' . attr_url(is_string($siteId) ? $siteId : '') . '" target="_top">' . text(xl('Sign in with your new password')) . '</a>';
    }
    echo "<div class='alert alert-success'>" . $successMessage . "</div>";
} else {
    // If updatePassword fails the error message is returned
    echo "<div class='alert alert-danger'>" . text($authUtilsUpdatePassword->getErrorMessage()) . "</div>";
}
