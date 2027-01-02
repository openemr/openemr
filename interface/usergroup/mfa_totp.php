<?php

/**
 * App Based TOTP Support
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Anthony Zullo <anthonykzullo@gmail.com>
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Anthony Zullo <anthonykzullo@gmail.com>
 * @copyright Copyright (c) 2018 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Set $sessionAllowWrite to true to prevent session concurrency issues during authorization related code
$sessionAllowWrite = true;
// A user held at MFA enrollment (force_mfa) is sent here, so this page must run while one is
$allowedDuringMfaEnrollment = true;
require_once('../globals.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Common\Auth\MfaUtils;
use OpenEMR\Common\Auth\Totp;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\OeUI\OemrUI;
use OpenEMR\Services\Globals\UserSettingsService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$userid = $session->get('authUserID');
$action = $_REQUEST['action'];
$user_name = UserSettingsService::getUserIDInfo($userid);
$user_full_name = $user_name['fname'] . " " . $user_name['lname'];
// A held user has the page on its own, with no tab shell to return to (so no
// top.restoreSession() either): Cancel and a finished registration sign them out.
$heldAfter = MfaEnrollmentGate::heldAfter($session);
$heldForEnrollment = $heldAfter instanceof FirstFactor;
// A user held after a Google or OIDC sign-in may have no local password, so enrollment
// does not ask for one; the session itself is minutes old.
$confirmsPassword = !($heldAfter?->isExternal() ?? false);
$logoutUrl = OEGlobalsBag::getInstance()->getWebRoot() . '/interface/logout.php';
// A held user who has a factor by now (registered from another session) is
// done: sign them out to sign in with it, and never show a held session,
// which may have skipped the password step, a key that already exists. A held
// session the site no longer holds signs in again too, before it registers
// anything, so a new factor is always answered before the user goes on.
if (MfaEnrollmentGate::mustSignInAgain($session, OEGlobalsBag::getInstance(), (new MfaUtils($userid))->isMfaRequired(...))) {
    MfaEnrollmentGate::release($session);
    $signInAgainUrl = MfaEnrollmentGate::signInAgainUrl(OEGlobalsBag::getInstance(), $session);
    authCloseSession();
    header('Location: ' . $signInAgainUrl);
    exit();
}

?>
<html>
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo xlt('TOTP Registration'); ?></title>
    <script>

        function doregister(step, error) {
            var f = document.forms[0];
            f.action.value = step;
            if (error) {
                f.error.value = error;
            }
            f.action.value = step;
            if (typeof top.restoreSession === 'function') top.restoreSession();
            f.submit();
        }

        function docancel() {
            window.location.href = window.top === window ? '../logout.php' : 'mfa_registrations.php';
        }

        $(function () {
            $('#clearPass').focus();
        });
    </script>
    <style>
        p {
            text-align: center
        }
            .alert-msg {
            font-size:100%;
            font-weight:700;
        }
    </style>
    <?php
    $arrOeUiSettings = [
        'heading_title' => xl('Register Time Based One Time Password Key') . " - " . xl('TOTP'),
        'include_patient_name' => false,
        'expandable' => false,
        'expandable_files' => [],// all file names need suffix _xpd
        'action' => "",// conceal, reveal, search, reset, link or back
        'action_title' => "",
        'action_href' => "",// only for actions - reset, link or back
        'show_help_icon' => false,
        'help_file_name' => ""
    ];
    $oemr_ui = new OemrUI($arrOeUiSettings);
    ?>
</head>
<body class="body_top">
    <div id="container_div" class="<?php echo $oemr_ui->oeContainer();?>">
    <?php
    // If current step is reg1 or reg2, display the header
    if ($action == 'reg1' || $action == 'reg2') { ?>
        <div id="container_div" class="<?php echo $oemr_ui->oeContainer();?>">
            <div class="row">
                <div class="col-sm-12">
                    <?php echo $oemr_ui->pageHeading() . "\r\n"; ?>
                </div>
            </div>
        <?php
    } ?>    <div class="row">
                <div class="col-sm-12">
                    <form method='post' class="form-horizontal" action='mfa_totp.php' onsubmit="doregister(this.totp_code ? 'reg3' : 'reg2')">
                        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />




                        <?php
                        // step 1 is to verify the password
                        if ($action == 'reg1') {
                            $error = $_GET["error"] ?? false;
                            ?>
                            <div>
                                <fieldset>
                                    <legend><?php echo ($confirmsPassword ? xlt('Provide Password for') : xlt('Set Up Multi-Factor Authentication for')) . " " . text($user_full_name); ?></legend>
                                    <div class="row">
                                        <div class="col-sm-12">
                                            <?php if ($error == "auth") { ?>
                                                <div class="alert alert-danger alert-msg login-failure m-1">
                                                    <?php echo xlt('Invalid password'); ?>
                                                </div>
                                            <?php } ?>
                                            <p><?php echo $confirmsPassword ? xlt('In order to register your device, please provide your OpenEMR login password') : xlt('Your organization requires multi-factor authentication. Select Submit to register an authenticator app.'); ?></p>
                                            <div class="col-sm-4 offset-sm-4">
                                                <input type="<?php echo $confirmsPassword ? 'password' : 'hidden'; ?>" class="form-control" id="clearPass" name="clearPass" placeholder="<?php echo xla('Password'); ?>:" >
                                            </div>
                                        </div>
                                    </div>
                                </fieldset>
                                <div class="form-group clearfix">
                                <div class="col-sm-12 text-left position-override">
                                        <button type="submit" class="btn btn-secondary btn-save" value="<?php echo xla('Submit'); ?>"><?php echo xlt('Submit'); ?></button>
                                        <button type="button" class="btn btn-link btn-cancel" value="<?php echo xla('Cancel'); ?>" onclick="docancel()" ><?php echo xlt('Cancel'); ?></button>
                                    </div>
                                </div>
                            </div>
                            <?php
                        // step 2 is to validate password and display qr code
                        } elseif ($action == 'reg2') {
                            CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

                            // Redirect back to step 1 if user password is incorrect
                            if ($confirmsPassword && !(new AuthUtils())->confirmPassword($session->get('authUser'), $_POST['clearPass'])) {
                                header("Location: mfa_totp.php?action=reg1&error=auth");
                                exit();
                            }

                            // Determines whether existing TOTP method exists already. A held
                            // session never loads an existing key, even one registered from
                            // another session since the check at the top of this page: it gets
                            // a new one, and reg3 refuses to save it over the existing factor.
                            $existingSecret = $heldForEnrollment ? [] : QueryUtils::querySingleRow(
                                "SELECT var1 FROM login_mfa_registrations WHERE " .
                                "`user_id` = ? AND `method` = 'TOTP'",
                                [$userid],
                                log: false
                            );
                            if (empty($existingSecret['var1'])) {
                                $secret = false;
                                $doesExist = false;
                            } else {
                                $cryptoGen = ServiceContainer::getCrypto();
                                $secret = $cryptoGen->decryptFromDatabase(is_string($existingSecret['var1']) ? $existingSecret['var1'] : null);
                                $doesExist = true;
                            }

                            // Generate a new QR code or existing QR code
                            $mfaAuth = new Totp($secret, $session->get('authUser'));
                            $qr = $mfaAuth->generateQrCode();


                            // if secret did not exist previously, stores secret in session variable for saving
                            if (!$doesExist) {
                                $session->set('totpSecret', $mfaAuth->getSecret());
                            }
                            ?>
                            <fieldset>
                                <legend><?php echo xlt('Register TOTP Key for') . " " . text($user_full_name); ?></legend>
                                <div class="row">
                                    <div class="col-sm-12">
                                        <?php if (!$doesExist) { ?>
                                            <p>
                                                <?php echo xlt('Scan the following QR code with your preferred authenticator app to register a new TOTP key.'); ?>
                                            </p>
                                        <?php } else { // $doesExist ?>
                                            <p>
                                                <?php echo xlt('Your current TOTP key QR code is displayed below.'); ?>
                                            </p>
                                        <?php } ?>
                                            <br />
                                            <img src="<?php echo attr($qr); ?>" class="img-responsive center-block" style="height:200px !Important"/>
                                            <br />
                                            <p><?php echo xlt("Or paste in the following code into your authenticator app"); ?></p>
                                            <p><?php echo $mfaAuth->getSecret(); ?></p>
                                            <p><?php echo xlt('Example authenticator apps include'); ?>:</p>
                                            <div class="col-sm-4 offset-sm-4">
                                                <ul>
                                                    <li><?php echo xlt('Google Auth'); ?>
                                                        (<a href="https://itunes.apple.com/us/app/google-authenticator/id388497605?mt=8" target="_blank" rel="noopener">
                                                            <?php echo xlt('ios'); ?>
                                                        </a>,
                                                        <a href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2&hl=en" target="_blank" rel="noopener">
                                                            <?php echo xlt('android'); ?>
                                                        </a>)</li>
                                                    <li><?php echo xlt('Authy'); ?>
                                                        (<a href="https://itunes.apple.com/us/app/authy/id494168017?mt=8" target="_blank" rel="noopener"><?php echo xlt('ios'); ?></a>, <a href="https://play.google.com/store/apps/details?id=com.authy.authy&hl=en" target="_blank" rel="noopener"><?php echo xlt('android'); ?></a>)</li>
                                                </ul>
                                            </div>
                                    </div>
                                </div>
                            </fieldset>
                            <div class="form-group clearfix">
                                <div class="col-sm-12 text-left position-override">
                                    <?php if (!$doesExist) { ?>
                                        <input type="text" name="totp_code" class="form-control d-inline-block w-auto" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required placeholder="<?php echo xla('Code from your app'); ?>" /> <button type="button" class="btn btn-secondary btn-save" value="<?php echo xla('Register'); ?>" onclick="doregister('reg3')"><?php echo xlt('Register'); ?></button>
                                        <button type="button" class="btn btn-link btn-cancel" value="<?php echo xla('Cancel'); ?>" onclick="docancel()" ><?php echo xlt('Cancel'); ?></button>
                                    <?php } else { // $doesExist ?>
                                        <button type="button" class="btn btn-link btn-back" value="<?php echo xla('Back'); ?>" onclick="docancel()" ><?php echo xlt('Back'); ?></button>
                                    <?php } ?>
                                    </div>
                                </div>
                            </div>
                            <?php
                        // step 3 is to save the qr code
                        } elseif ($action == 'reg3') {
                            CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

                            // Verify that no TOTP method exists already
                            $row = QueryUtils::querySingleRow(
                                "SELECT COUNT(*) AS count FROM login_mfa_registrations WHERE " .
                                "`user_id` = ? AND `method` = 'TOTP'",
                                [$userid],
                                log: false
                            );

                            $alertMessage = null;
                            $nextLocation = "window.location.href = 'mfa_registrations.php';";
                            $totpSecret = $session->get('totpSecret');
                            // Save the key only once the app shows it was set up: a key saved
                            // unscanned locks the user out at the next login.
                            $codeMatches = is_string($totpSecret) && $totpSecret !== ''
                                && (new Totp($totpSecret))->validateCode(CurrentRequest::get()->request->getString('totp_code'));
                            $canSave = empty($row['count']) && $totpSecret;
                            if ($canSave && !$codeMatches) {
                                $alertMessage = xl('That code does not match. Scan the new QR code and enter the code your app shows.');
                                $nextLocation = "window.location.href = 'mfa_totp.php?action=reg1';";
                            } elseif ($canSave) {
                                $cryptoGen = ServiceContainer::getCrypto();
                                QueryUtils::sqlStatementThrowException(
                                    "INSERT INTO login_mfa_registrations " .
                                    "(`user_id`, `method`, `name`, `var1`, `var2`) VALUES " .
                                    "(?, 'TOTP', 'App Based 2FA', ?, '')",
                                    [$userid, $cryptoGen->encryptForDatabase(is_string($totpSecret) ? $totpSecret : null)],
                                    noLog: true
                                );
                                $session->remove('totpSecret');
                                if ($heldForEnrollment) {
                                    // Enrolled: sign in again, this time with the new factor.
                                    MfaEnrollmentGate::release($session);
                                    authCloseSession();
                                    $alertMessage = xl('Multi-factor authentication is set up. Sign in again with your authenticator code.');
                                    $nextLocation = 'top.location.href = ' . js_escape($logoutUrl) . ';';
                                }
                            } else {
                                $alertMessage = xl('TOTP Method already exists and is enabled. Try again.');
                            }

                            echo "<script>\n"
                                . ($alertMessage === null ? '' : ' alert(' . js_escape($alertMessage) . ");\n")
                                . $nextLocation . "\n</script>\n";
                        }
                        ?>

                        <input type='hidden' name='action' value='' /><input type='hidden' name='error' value='' />
                    </form>
                </div>
            </div>
    </div><!--end of container div -->
    <?php $oemr_ui->oeBelowContainerDiv();?>
</body>
</html>
