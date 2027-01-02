<?php

/**
 * import_template.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cassian LUP <cassi.lup@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Tyler Wrenn <tyler@tylerwrenn.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2011 Cassian LUP <cassi.lup@gmail.com>
 * @copyright Copyright (c) 2016-2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Tyler Wrenn <tyler@tylerwrenn.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// prevent UI redressing
Header("X-Frame-Options: DENY");
Header("Content-Security-Policy: frame-ancestors 'none'");

// setting the session & other config options

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\Exception\OneTimeAuthException;
use OpenEMR\Common\Auth\Exception\OneTimeAuthExpiredException;
use OpenEMR\Common\Auth\OneTimeAuth;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\RandomGenUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LogoService;

// Will start the (patient) portal OpenEMR session/cookie.
//  Need access to classes, so run autoloader now instead of in globals.php.
require_once(__DIR__ . "/../vendor/autoload.php");
$globalsBag = OEGlobalsBag::getInstance();
SessionUtil::setAppCookie(SessionUtil::PORTAL_SESSION_ID);
// Ensure that the cookie is there when we select session wrapper on first page load of login page
$_COOKIE[SessionUtil::APP_COOKIE_NAME] = SessionUtil::PORTAL_SESSION_ID;
// Login/registration flow writes heavily to the session
$sessionAllowWrite = true;
SessionWrapperFactory::getInstance()->setSessionReadOnly(false);
$session = SessionWrapperFactory::getInstance()->getPortalSession();

// don't require standard openemr authorization in globals.php
$ignoreAuth_onsite_portal = true;

// includes
require_once '../interface/globals.php';
require_once __DIR__ . "/lib/appsql.class.php";
$logit = new ApplicationTable();

// For redirect if the site on session does not match
$landingpage = $globalsBag->getString('web_root') . "/portal/index.php?" . QueryString::build(['site' => (string) $session->get('site_id', '')]);
$logoService = new LogoService();
$logoSrc = $logoService->getLogo("portal/login/primary");
$logo2ndSrc = $logoService->getLogo("portal/login/secondary"); /* rm - add secondary logo */

// exit if portal is turned off
if (!$globalsBag->getBoolean('portal_onsite_two_enable')) {
    echo xlt('Patient Portal is turned off');
    exit;
}
$auth['portal_pwd'] = '';
if (isset($_GET['woops'])) {
    unset($_GET['woops']);
    SessionUtil::unsetSession('password_update');
}
/*
    The below will test and set the where to session variable when redirecting from the login page.
    First unset the where to session variable in case it is wrongly used.
*/
unset($_REQUEST['whereto']);
unset($_GET['whereto']);
// set the where to session variable to the page from previous session.
$whereto = $session->get('whereto', null);
// set the landOn session variable to the redirect page after successfully login.
SessionUtil::setSession('landOn', $_GET['landOn'] ?? null);
// unset the landOn super.
unset($_REQUEST['landOn']);
unset($_GET['landOn']);
/*
 allow both get and post redirect params here... everything will be sanitized in get_patient_info.php before we
 actually do anything with the redirect
 this value should already be url encoded.
*/
$redirectUrl = $_REQUEST['redirect'] ?? '';
// Carry a supplied redirect through the portal's own cancel and reset links
$redirectParams = [];
if (is_string($redirectUrl) && $redirectUrl !== '') {
    $redirectParams['redirect'] = $redirectUrl;
}

/*
 * Patient for onetime is verified when token redirect is decoded.
 * The embedded pid in token is compared to the token looked up result pid.
 * Also verified as the portal account id is rebuilt from patient data
 * and compared to portal credential account id lookup.
 * */
if (!empty($_REQUEST['service_auth'] ?? null)) {
    $oneTime = new OneTimeAuth();
    if (!empty($_GET['service_auth'] ?? null)) {
        // we have to setup the csrf key to prevent CSRF Login attacks
        // we also implement this mechanism in order to handle Same-Site cookie blocking when being referred by
        // an external site domain.  We used to auto process via GET but now we submit via the POST in order to make it
        // a same site cookie origin request. This is a workaround for the Same-Site cookie blocking.
        $token = $_GET['service_auth'];
        try {
            // Decoding now enforces the token's consumption policy (expiry,
            // one-time use, max access count), so an already-consumed or expired
            // token is refused here instead of rendering the autologin form.
            $ot = $oneTime->decodePortalOneTime($token, logUpdate: false);
        } catch (OneTimeAuthExpiredException $exception) {
            // '&oe' is read below (see the $_GET['oe'] handler) to alert the
            // patient that the one-time link has expired.
            $logit->portalLog(
                'onetime login attempt',
                $exception->getPid() ?? '',
                ':invalid one time',
                '',
                '0'
            );
            SessionUtil::portalSessionCookieDestroy();
            header('Location: ' . $landingpage . '&oe');
            exit();
        } catch (OneTimeAuthException $exception) {
            // '&oi' is read below (see the $_GET['oi'] handler) to alert the
            // patient that the one-time link is invalid or already consumed.
            $logit->portalLog(
                'onetime login attempt',
                $exception->getPid() ?? '',
                ':invalid one time',
                '',
                '0'
            );
            SessionUtil::portalSessionCookieDestroy();
            header('Location: ' . $landingpage . '&oi');
            exit();
        }
        $pin_required = $ot['actions']['enforce_auth_pin'] ? 1 : 0;
        CsrfUtils::setupCsrfKey($session);
        echo ServiceContainer::getTwig()->render('portal/login/autologin.html.twig', [
            'action' => $globalsBag->getString('web_root') . '/portal/index.php',
            'service_auth' => text($_GET['service_auth']),
            'csrf_token' => CsrfUtils::collectCsrfToken($session, 'autologin'),
            'pagetitle' => xl("OpenEMR Patient Portal"),
            'images_static_relative' => $globalsBag->get('images_static_relative') ?? '',
            'pin_required' => $pin_required,
        ]);
        exit;
    }
    if (!empty($_POST['service_auth'] ?? null)) {
        $token = $_POST['service_auth'];
        $csrfToken = $_POST['csrf_token'] ?? null;
        try {
            if (!CsrfUtils::verifyCsrfToken($csrfToken, $session, 'autologin')) {
                throw new OneTimeAuthException('Invalid CSRF token');
            }
            $auth = $oneTime->processOnetime($token);
            $logit->portalLog('onetime login attempt', $auth['pid'], 'patient logged in and redirecting', '', '1');
            exit();
        } catch (OneTimeAuthExpiredException $exception) {
            $logit->portalLog(
                'onetime login attempt',
                $exception->getPid() ?? '',
                ':invalid one time',
                '',
                '0'
            );
            // do we want a separate message that their token has expired?
            SessionUtil::portalSessionCookieDestroy();
            header('Location: ' . $landingpage . '&oe');
            exit();
        } catch (OneTimeAuthException $exception) {
            $logit->portalLog(
                'onetime login attempt',
                $exception->getPid() ?? '',
                ':invalid one time',
                '',
                '0'
            );
            SessionUtil::portalSessionCookieDestroy();
            header('Location: ' . $landingpage . '&oi');
            exit();
        }
    } else {
        ServiceContainer::getLogger()->error("Invalid service_auth request - should never reach here");
        exit();
    }
}

if (!empty($_GET['forward_email_verify'])) {
    if (!$globalsBag->getBoolean('portal_onsite_two_register') || empty($globalsBag->getString('google_recaptcha_site_key')) || empty($globalsBag->getString('google_recaptcha_secret_key'))) {
        ServiceContainer::getLogger()->debug("registration not supported, so stopped attempt to use forward_email_verify token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }

    $token_one_time = is_string($_GET['forward_email_verify']) ? $_GET['forward_email_verify'] : '';
    if (strlen($token_one_time) !== RandomGenUtils::DEFAULT_TOKEN_LENGTH || !ctype_alnum($token_one_time)) {
        ServiceContainer::getLogger()->debug("invalid token format, so stopped attempt to use forward_email_verify token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }

    $sqlResource = sqlStatementNoLog("SELECT `id`, `token_onetime`, `fname`, `mname`, `lname`, `dob`, `email`, `language` FROM `verify_email` WHERE `active` = 1 AND `token_onetime` LIKE BINARY ?", [$token_one_time . '%']);
    if (sqlNumRows($sqlResource) > 1) {
        ServiceContainer::getLogger()->debug("active token found more than once, so stopped attempt to use forward_email_verify token");
        EventAuditLogger::getInstance()->newEvent('patient-reg-email-verify', '', '', 0, "active token found more than once, so stopped attempt to use forward_email_verify token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    if (!sqlNumRows($sqlResource)) {
        ServiceContainer::getLogger()->debug("active token not found, so stopped attempt to use forward_email_verify token");
        EventAuditLogger::getInstance()->newEvent('patient-reg-email-verify', '', '', 0, "active token not found, so stopped attempt to use forward_email_verify token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    $sqlVerify = sqlFetchArray($sqlResource);
    if (empty($sqlVerify['id']) || empty($sqlVerify['token_onetime'])) {
        ServiceContainer::getLogger()->debug("active token not properly set up, so stopped attempt to use forward_email_verify token");
        EventAuditLogger::getInstance()->newEvent('patient-reg-email-verify', '', '', 0, "active token not properly set up, so stopped attempt to use forward_email_verify token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    // have "used" token, so now make it inactive
    sqlStatementNoLog("UPDATE `verify_email` SET `active` = 0 WHERE `id` = ?", [$sqlVerify['id']]);

    $validateTime = hex2bin(str_replace($token_one_time, '', $sqlVerify['token_onetime']));
    if ($validateTime <= time()) {
        ServiceContainer::getLogger()->debug("active token has expired, so stopped attempt to use forward_email_verify token");
        EventAuditLogger::getInstance()->newEvent('patient-reg-email-verify', '', '', 0, "active token has expired, so stopped attempt to use forward_email_verify token");
        SessionUtil::portalSessionCookieDestroy();
        die(xlt("Your email verification link has expired. Reset and try again."));
    }

    if (!empty($sqlVerify['fname']) && !empty($sqlVerify['lname']) && !empty($sqlVerify['dob']) && !empty($sqlVerify['email']) && !empty($sqlVerify['language'])) {
        // token has passed and have all needed data
        $fnameRegistration = $sqlVerify['fname'];
        $mnameRegistration = $sqlVerify['mname'] ?? '';
        $lnameRegistration = $sqlVerify['lname'];
        $dobRegistration = $sqlVerify['dob'];
        $emailRegistration = $sqlVerify['email'];
        $languageRegistration = $sqlVerify['language'];
        $portalRegistrationAuthorization = true;
        SessionUtil::setSession([
            'fnameRegistration' => $fnameRegistration,
            'mnameRegistration' => $mnameRegistration,
            'lnameRegistration' => $lnameRegistration,
            'dobRegistration' => $dobRegistration,
            'emailRegistration' => $emailRegistration,
            'language_choice' => (int)($languageRegistration ?? 1),
            'token_id_holder' => $sqlVerify['id'],
        ]);
        ServiceContainer::getLogger()->debug("token worked for forward_email_verify token, now on to registration");
        EventAuditLogger::getInstance()->newEvent('patient-reg-email-verify', '', '', 1, "token was successful for forward_email_verify token");
        require_once(__DIR__ . "/account/register.php");
        exit();
    }

    ServiceContainer::getLogger()->debug("active token did not have all required data, so stopped attempt to use forward_email_verify token");
    EventAuditLogger::getInstance()->newEvent('patient-reg-email-verify', '', '', 0, "active token did not have all required data, so stopped attempt to use forward_email_verify token");
    SessionUtil::portalSessionCookieDestroy();
    header('Location: ' . $landingpage . '&w&u');
    exit();
}

if (isset($_GET['forward'])) {
    if ((!$globalsBag->getBoolean('portal_two_pass_reset') && !$globalsBag->getBoolean('portal_onsite_two_register')) || empty($globalsBag->getString('google_recaptcha_site_key')) || empty($globalsBag->getString('google_recaptcha_secret_key'))) {
        ServiceContainer::getLogger()->debug("reset password and registration not supported, so stopped attempt to use forward token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    $one_time = is_string($_GET['forward']) ? $_GET['forward'] : '';
    if (strlen($one_time) !== RandomGenUtils::DEFAULT_TOKEN_LENGTH || !ctype_alnum($one_time)) {
        ServiceContainer::getLogger()->error('One time reset: invalid token format');
        $logit->portalLog('login attempt', '', 'invalid one time token', '', '0');
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    $records = QueryUtils::fetchRecordsNoLog("SELECT * FROM `patient_access_onsite` WHERE `portal_onetime` LIKE BINARY ?", [$one_time . '%']);
    if (count($records) > 1) {
        ServiceContainer::getLogger()->debug("token found more than once, so stopped attempt to use forward token");
        EventAuditLogger::getInstance()->newEvent('patient-reset-credentials', '', '', 0, "token found more than once, so stopped attempt to use forward token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    if (count($records) === 0) {
        ServiceContainer::getLogger()->error("One time reset: token not found");
        $logit->portalLog('login attempt', '', 'invalid one time token', '', '0');
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    $auth = $records[0];
    if (!array_key_exists('portal_onetime', $auth)) {
        ServiceContainer::getLogger()->debug("token data not properly set up, so stopped attempt to use forward token");
        EventAuditLogger::getInstance()->newEvent('patient-reset-credentials', '', '', 0, "token data not properly set up, so stopped attempt to use forward token");
        SessionUtil::portalSessionCookieDestroy();
        header('Location: ' . $landingpage . '&w&u');
        exit();
    }
    $parse = str_replace($one_time, '', $auth['portal_onetime']);
    $validate = hex2bin(substr($parse, 6));
    if ($validate <= time()) {
        ServiceContainer::getLogger()->error('One time reset link expired');
        $logit->portalLog('password reset attempt', '', ($_POST['uname'] . ':link expired'), '', '0');
        SessionUtil::portalSessionCookieDestroy();
        die(xlt("Your one time credential reset link has expired. Reset and try again.") . "time:$validate time:" . time());
    }
    SessionUtil::setSession([
        'pin' => substr($parse, 0, 6),
        'forward' => $auth['portal_onetime'],
        'portal_username' => $auth['portal_username'],
        'portal_login_username' => $auth['portal_login_username'],
        'password_update' => 2,
        'onetime' => $auth['portal_pwd'],
    ]);
    unset($auth);
}
// security measure -- will check on next page.
SessionUtil::setSession('itsme', 1);
//

//
// Deal with language selection
//
// collect default language id (skip this if this is a password update or reset)
if (!$session->has('password_update') && !($globalsBag->getBoolean('portal_two_pass_reset') && !empty($globalsBag->getString('google_recaptcha_site_key')) && !empty($globalsBag->getString('google_recaptcha_secret_key')) && isset($_GET['requestNew']))) {
    $res2 = sqlStatement("select * from lang_languages where lang_description = ?", [$globalsBag->getString('language_default')]);
    for ($iter = 0; $row = sqlFetchArray($res2); $iter++) {
        $result2[$iter] = $row;
    }

    if (count($result2) === 1) {
        $defaultLangID = $result2[0]["lang_id"];
        $defaultLangName = $result2[0]["lang_description"];
    } else {
        // default to english if any problems
        $defaultLangID = 1;
        $defaultLangName = "English";
    }

    // set session variable to default so login information appears in default language
    SessionUtil::setSession('language_choice', $defaultLangID);
    // collect languages if showing language menu
    if ($globalsBag->get('language_menu_login')) {
        // sorting order of language titles depends on language translation options.
        $languageChoice = $session->get('language_choice');
        $mainLangID = empty($languageChoice) ? '1' : $languageChoice;
        // Use and sort by the translated language name.
        $sql = "SELECT ll.lang_id, " .
            "IF(LENGTH(ld.definition),ld.definition,ll.lang_description) AS trans_lang_description, " .
            "ll.lang_description " .
            "FROM lang_languages AS ll " .
            "LEFT JOIN lang_constants AS lc ON lc.constant_name = ll.lang_description " .
            "LEFT JOIN lang_definitions AS ld ON ld.cons_id = lc.cons_id AND " .
            "ld.lang_id = ? " .
            "ORDER BY IF(LENGTH(ld.definition),ld.definition,ll.lang_description), ll.lang_id";
        $res3 = sqlStatement($sql, [$mainLangID]);
        for ($iter = 0; $row = sqlFetchArray($res3); $iter++) {
            $result3[$iter] = $row;
        }
        if (count($result3) === 1) {
            // default to english if only return one language
            $hiddenLanguageField = "<input type='hidden' name='languageChoice' value='1' />\n";
        }
    } else {
        $hiddenLanguageField = "<input type='hidden' name='languageChoice' value='" . attr($defaultLangID) . "' />\n";
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Patient Portal Login'); ?></title>
    <?php
    Header::setupHeader(['no_main-theme', 'portal-theme', 'datetime-picker']);
    ?>
    <script>
        function checkUserName() {
            let vacct = document.getElementById('uname').value;
            let vsuname = document.getElementById('login_uname').value;
            if (vsuname.length < 8) {
                alert(<?php echo xlj('User Name must be at least 8 characters!'); ?>);
                return false;
            }
            let data = {
                'action': 'userIsUnique',
                'account': vacct,
                'loginUname': vsuname
            };
            $.ajax({
                type: 'GET',
                url: './account/account.php',
                data: data
            }).done(function (rtn) {
                if (rtn === '1') {
                    return true;
                }
                alert(<?php echo xlj('Log In Name is unavailable. Try again!'); ?>);
                return false;
            });
        }

        function process() {
            if (!(validate())) {
                alert(<?php echo xlj('Field(s) are missing!'); ?>);
                return false;
            }
            return true;
        }

        function validate() {
            let pass = true;

            if (document.getElementById('uname').value == "") {
                $('#uname').addClass('is-invalid');
                pass = false;
            }
            if (document.getElementById('pass').value == "") {
                $('#pass').addClass('is-invalid');
                pass = false;
            }
            return pass;
        }

        function process_new_pass() {
            if (!(validate_new_pass())) {
                alert(<?php echo xlj('Field(s) are missing!'); ?>);
                return false;
            }
            if (document.getElementById('pass_new').value != document.getElementById('pass_new_confirm').value) {
                alert(<?php echo xlj('The new password fields are not the same.'); ?>);
                return false;
            }
            if (document.getElementById('pass').value == document.getElementById('pass_new').value) {
                alert(<?php echo xlj('The new password can not be the same as the current password.'); ?>);
                return false;
            }
        }

        function validate_new_pass() {
            var pass = true;
            if (document.getElementById('uname').value == "") {
                $('#uname').addClass('is-invalid');
                pass = false;
            }
            if (document.getElementById('pass').value == "") {
                $('#pass').addClass('is-invalid');
                pass = false;
            }
            if (document.getElementById('pass_new').value == "") {
                $('#pass_new').addClass('is-invalid');
                pass = false;
            }
            if (document.getElementById('pass_new_confirm').value == "") {
                $('#pass_new_confirm').addClass('is-invalid');
                pass = false;
            }
            return pass;
        }

        document.addEventListener('DOMContentLoaded', function () {
            // Show/hide toggle for every password field that has a .password-toggle icon.
            document.querySelectorAll('.password-toggle').forEach(function (toggle) {
                const input = document.getElementById(toggle.dataset.target);
                if (!input) {
                    return;
                }
                const flip = function () {
                    const isPassword = input.getAttribute('type') === 'password';
                    input.setAttribute('type', isPassword ? 'text' : 'password');
                    toggle.classList.toggle('fa-eye');
                    toggle.classList.toggle('fa-eye-slash');
                };
                toggle.addEventListener('click', flip);
                toggle.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        flip();
                    }
                });
            });
        });
    </script>

    <?php if ($globalsBag->getBoolean('portal_two_pass_reset') && !empty($globalsBag->getString('google_recaptcha_site_key')) && !empty($globalsBag->getString('google_recaptcha_secret_key')) && isset($_GET['requestNew'])) { ?>
        <script src="https://www.google.com/recaptcha/api.js" async defer></script>
        <script>
            function enableVerifyBtn() {
                document.getElementById("submitRequest").disabled = false;
            }
        </script>
        <?php // add csrf mechanism for the password reset ui
        CsrfUtils::setupCsrfKey($session);
        ?>
    <?php } ?>
    <style>
        body {
            display: flex;
            justify-content: center;
            align-items: center;
            height: 100vh;
            margin: 0;
        }

        .login-wrapper {
            width: 100%;
            max-width: 800px;
            margin: 30px 0px auto;
            padding: 10px;
            box-shadow: 0px 0px 10px rgba(0, 0, 0, 0.2);
            border-radius: 10px;
        }

        .login-logo {
            max-width: 60%;
            height: auto;
            text-align: center;
        }

        .login-title {
            margin-bottom: 20px;
            text-align: center;
        }
    </style>
</head>
<body class="login">
    <div id="wrapper" class="login-wrapper mx-auto">
        <?php if ($session->has('password_update') || isset($_GET['password_update'])) {
            SessionUtil::setSession('password_update', 1);
            ?>
            <h2 class="title"><?php echo xlt('Please Enter New Credentials'); ?></h2>
            <form class="form pb-5" action="get_patient_info.php" method="POST" onsubmit="return process_new_pass()">
                <?php if (isset($redirectUrl)) { ?>
                    <input id="redirect" type="hidden" name="redirect" value="<?php echo attr($redirectUrl); ?>" />
                <?php } ?>
                <div class="form-row my-3">
                    <label class="col-md-2 col-form-label" for="uname"><?php echo xlt('Account ID (cannot be changed)'); ?></label>
                    <div class="col-md">
                        <input class="form-control" name="uname" id="uname" type="text" readonly autocomplete="none" value="<?php echo attr($session->get('portal_username')); ?>" />
                    </div>
                </div>
                <div class="form-row my-3">
                    <label class="col-md-2 col-form-label" for="login_uname"><?php echo xlt('Choose your login username (minimum 8 characters)'); ?></label>
                    <div class="col-md">
                        <input class="form-control" name="login_uname" id="login_uname" type="text" autofocus autocomplete="none" title="<?php echo xla('Please enter a username of a minimum of 8 characters. Recommended to include symbols and numbers but not required.'); ?>" placeholder="<?php echo xla('Must be a minimum of 8 characters'); ?>" pattern=".{8,80}" value="<?php echo attr($session->get('portal_login_username')); ?>" onblur="checkUserName()" />
                    </div>
                </div>
                <div class="form-row my-3">
                    <label class="col-md-2 col-form-label" for="pass"><?php echo empty($session->get('onetime')) ? xlt('Current Password') : ''; ?></label>
                    <div class="col-md">
                        <?php $showCurrentPasswordToggle = !(bool) $session->get('onetime'); ?>
                        <div class="input-group">
                            <input class="form-control" name="pass" id="pass" <?php echo ($session->get('onetime')) ? 'type="hidden" ' : 'type="password" '; ?> autocomplete="none" value="<?php echo attr($session->get('onetime') ?? '');
                            SessionUtil::setSession('password_update', ($session->get('onetime') ? 2 : 1));
                            SessionUtil::unsetSession('onetime'); ?>" required />
                            <?php if ($showCurrentPasswordToggle) { ?>
                                <div class="input-group-append">
                                    <span class="input-group-text">
                                        <i class="fa fa-eye password-toggle" data-target="pass" role="button" tabindex="0" title="<?php echo xla('Show or hide password'); ?>" aria-label="<?php echo xla('Show or hide password'); ?>" style="cursor: pointer;"></i>
                                    </span>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
                <?php if ($session->get('pin', null)) { ?>
                    <div class="form-row my-3">
                        <label class="col-md-2 col-form-label" for="token_pin"><?php echo xlt('One Time PIN'); ?></label>
                        <div class="col-md">
                            <input class="form-control" name="token_pin" id="token_pin" type="password" autocomplete="none" value="" required pattern=".{6,20}" />
                        </div>
                    </div>
                <?php } ?>
                <div class="form-row my-3">
                    <label class="col-md-2 col-form-label" for="pass_new"><?php echo xlt('New Password'); ?></label>
                    <div class="col-md">
                        <div class="input-group">
                            <input class="form-control" name="pass_new" id="pass_new" type="password" required placeholder="<?php echo xla('Min length is 8 with upper,lowercase,numbers mix'); ?>" pattern="(?=.*\d)(?=.*[a-z])(?=.*[A-Z]).{8,}" />
                            <div class="input-group-append">
                                <span class="input-group-text">
                                    <i class="fa fa-eye password-toggle" data-target="pass_new" role="button" tabindex="0" title="<?php echo xla('Show or hide password'); ?>" aria-label="<?php echo xla('Show or hide password'); ?>" style="cursor: pointer;"></i>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="form-row my-3">
                    <label class="col-md-2 col-form-label" for="pass_new_confirm"><?php echo xlt('Confirm New Password'); ?></label>
                    <div class="col-md">
                        <div class="input-group">
                            <input class="form-control" name="pass_new_confirm" id="pass_new_confirm" type="password" required pattern="(?=.*\d)(?=.*[a-z])(?=.*[A-Z]).{8,}" />
                            <div class="input-group-append">
                                <span class="input-group-text">
                                    <i class="fa fa-eye password-toggle" data-target="pass_new_confirm" role="button" tabindex="0" title="<?php echo xla('Show or hide password'); ?>" aria-label="<?php echo xla('Show or hide password'); ?>" style="cursor: pointer;"></i>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
                <?php if ($globalsBag->getBoolean('enforce_signin_email')) { ?>
                    <div class="form-row my-3">
                        <label class="col-md-2 col-form-label" for="passaddon"><?php echo xlt('Confirm Email Address'); ?></label>
                        <div class="col-md">
                            <input class="form-control" name="passaddon" id="passaddon" required placeholder="<?php echo xla('Current on record trusted email'); ?>" type="email" autocomplete="none" value="" />
                        </div>
                    </div>
                <?php } ?>
                <input class="btn btn-secondary" type="button" onclick="document.location.replace(<?php echo attr_js('./index.php?' . QueryString::buildUntyped(['woops' => 1, 'site' => $session->get('site_id')] + $redirectParams)); ?>);" value="<?php echo xla('Cancel'); ?>" />
                <input class="btn btn-primary" type="submit" value="<?php echo xla('Log In'); ?>" />
            </form>
        <?php } elseif ($globalsBag->getBoolean('portal_two_pass_reset') && !empty($globalsBag->getString('google_recaptcha_site_key')) && !empty($globalsBag->getString('google_recaptcha_secret_key')) && isset($_GET['requestNew'])) { ?>
            <form id="resetPass" action="#" method="post">
                <input type='hidden' id='csrf_token_form' name='csrf_token_form' value='<?php echo CsrfUtils::collectCsrfToken($session, 'passwordResetCsrf'); ?>' />
                <?php if (isset($redirectUrl)) { ?>
                    <input id="redirect" type="hidden" name="redirect" value="<?php echo attr($redirectUrl); ?>" />
                <?php } ?>
                <div class="text-center">
                    <fieldset>
                        <legend class='bg-primary text-white pt-2 py-1'><h3><?php echo xlt('Patient Credentials Reset') ?></h3></legend>
                        <div class="jumbotron jumbotron-fluid px-5 py-3">
                            <div class="form-row my-3">
                                <label class="col-md-2 col-form-label" for="fname"><?php echo xlt('First Name') ?></label>
                                <div class="col-md">
                                    <input type="text" class="form-control" id="fname" required placeholder="<?php echo xla('First Name'); ?>" />
                                </div>
                            </div>
                            <div class="form-row my-3">
                                <label class="col-md-2 col-form-label" for="lname"><?php echo xlt('Last Name') ?></label>
                                <div class="col-md">
                                    <input type="text" class="form-control" id="lname" required placeholder="<?php echo xla('Last Name'); ?>" />
                                </div>
                            </div>
                            <div class="form-row my-3">
                                <label class="col-md-2 col-form-label" for="dob"><?php echo xlt('Birth Date') ?></label>
                                <div class="col-md">
                                    <input id="dob" type="text" required class="form-control datepicker" placeholder="<?php echo xla('YYYY-MM-DD'); ?>" />
                                </div>
                            </div>
                            <div class="form-row my-3">
                                <label class="col-md-2 col-form-label" for="emailInput"><?php echo xlt('Enter E-Mail Address') ?></label>
                                <div class="col-md">
                                    <input id="emailInput" type="email" class="form-control" required placeholder="<?php echo xla('Current trusted email address on record.'); ?>" maxlength="100" />
                                </div>
                            </div>
                        </div>
                        <div class="form-group">
                            <div class="d-flex justify-content-center">
                                <div class="g-recaptcha" data-sitekey="<?php echo attr($globalsBag->getString('google_recaptcha_site_key')); ?>" data-callback="enableVerifyBtn"></div>
                            </div>
                        </div>
                        <input class="btn btn-secondary" type="button" onclick="document.location.replace(<?php echo attr_js('./index.php?' . QueryString::buildUntyped(['woops' => 1, 'site' => $session->get('site_id')] + $redirectParams)); ?>);" value="<?php echo xla('Cancel'); ?>" />
                        <button id="submitRequest" class="btn btn-primary nextBtn" type="submit" disabled="disabled"><?php echo xlt('Verify') ?></button>
                    </fieldset>
                </div>
            </form>
        <?php } else {
            ?> <!-- Main logon -->
        <div class="container-xl p-1">
            <!-- Optionally show two logos, and in either order -->
            <?php if ($globalsBag->get('secondary_portal_logo_position') === 'second') { ?>
                <?php if ($globalsBag->getBoolean('show_portal_primary_logo')) { ?>
                    <div class="img-fluid text-center"><img class="login-logo" src='<?php echo $logoSrc; ?>'></div>
                <?php } ?>
                <?php if ($globalsBag->getBoolean('extra_portal_logo_login')) { ?>
                    <div class="img-fluid text-center"><img class="login-logo" src='<?php echo $logo2ndSrc; ?>'></div>
                <?php } ?>
            <?php } else {
                if ($globalsBag->get('secondary_portal_logo_position') === 'first') { ?>
                    <?php if ($globalsBag->getBoolean('extra_portal_logo_login')) { ?>
                        <div class="img-fluid text-center"><img class="login-logo" src='<?php echo $logo2ndSrc; ?>'></div>
                    <?php } ?>
                    <?php if ($globalsBag->getBoolean('show_portal_primary_logo')) { ?>
                        <div class="img-fluid text-center"><img class="login-logo" src='<?php echo $logoSrc; ?>'></div>
                    <?php } ?>
                <?php } ?>
            <?php } ?>
            <legend class="text-center bg-light text-dark pt-2 py-1"><h2><?php echo $globalsBag->getString('openemr_name') . ' ' . xlt('Portal Login'); ?></h2></legend>
            <form class="mx-1" action="get_patient_info.php" method="POST" onsubmit="return process()">
                <?php if (isset($redirectUrl)) { ?>
                    <input id="redirect" type="hidden" name="redirect" value="<?php echo attr($redirectUrl); ?>" />
                <?php } ?>
                <div class="form-group">
                    <label for="uname"><?php echo xlt('Username') ?></label>
                    <input type="text" class="form-control" name="uname" id="uname" autocomplete="none" required aria-describedby="unameHelp" />
                    <small id="unameHelp" class="form-text text-muted"><?php echo xlt('The username you chose (not the Account ID)'); ?></small>
                </div>
                    <div id="standard-auth-password" class="form-group">
                        <label for="pass"><?php echo xlt('Password') ?></label>
                        <div class="input-group">
                            <input class="form-control" name="pass" id="pass" type="password" required autocomplete="none" />
                            <div class="input-group-append">
                                <span class="input-group-text">
                                    <i class="fa fa-eye password-toggle" data-target="pass" role="button" tabindex="0" title="<?php echo xla('Show or hide password'); ?>" aria-label="<?php echo xla('Show or hide password'); ?>" style="cursor: pointer;"></i>
                                </span>
                            </div>
                        </div>
                    </div>
                <?php if ($globalsBag->getBoolean('enforce_signin_email')) { ?>
                    <div class="form-group">
                        <label for="passaddon"><?php echo xlt('E-Mail Address') ?></label>
                        <input class="form-control" name="passaddon" id="passaddon" type="email" autocomplete="none" aria-describedby="passaddonHelp" />
                        <small id="passaddonHelp" class="form-text text-muted"><?php echo xlt('The e-mail address the practice has on file for you'); ?></small>
                    </div>
                <?php } ?>
                <?php if ($globalsBag->get('language_menu_login')) { ?>
                    <?php if (count($result3) !== 1) { ?>
                <div class="form-group">
                    <label for="selLanguage"><?php echo xlt('Language'); ?></label>
                    <select class="form-control" id="selLanguage" name="languageChoice">
                        <?php
                        echo "<option selected='selected' value='" . attr($defaultLangID) . "'>" .
                            text(xl('Default') . " - " . xl($defaultLangName)) . "</option>\n";
                        foreach ($result3 as $iter) {
                            /** @var string $transLangDesc */
                            $transLangDesc = $iter['trans_lang_description'];
                            if ($globalsBag->getBoolean('language_menu_showall')) {
                                if (!$globalsBag->getBoolean('allow_debug_language') && $iter['lang_description'] == 'dummy') {
                                    continue; // skip the dummy language
                                }
                                echo "<option value='" . attr($iter['lang_id']) . "'>" .
                                    text($transLangDesc) . "</option>\n";
                            } else {
                                if (in_array($iter['lang_description'], $globalsBag->get('language_menu_show'))) {
                                    if (!$globalsBag->getBoolean('allow_debug_language') && $iter['lang_description'] == 'dummy') {
                                        continue; // skip the dummy language
                                    }
                                    echo "<option value='" . attr($iter['lang_id']) . "'>" .
                                        text($transLangDesc) . "</option>\n";
                                }
                            }
                        }
                        ?>
                    </select>
                    <?php }
                } ?>
                </div>
                <div class="col col-md col-sm">
                    <button class="btn btn-success btn-block" type="submit"><?php echo xlt('Log In'); ?></button>
                    <?php if ($globalsBag->getBoolean('portal_onsite_two_register') && !empty($globalsBag->getString('google_recaptcha_site_key')) && !empty($globalsBag->getString('google_recaptcha_secret_key'))) { ?>
                        <button class="btn btn-secondary btn-block" onclick="location.replace(<?php echo attr_js('./account/verify.php?' . QueryString::buildUntyped(['site' => $session->get('site_id')])); ?>)"><?php echo xlt('Register'); ?></button>
                    <?php } ?>
                    <?php if ($globalsBag->getBoolean('portal_two_pass_reset') && !empty($globalsBag->getString('google_recaptcha_site_key')) && !empty($globalsBag->getString('google_recaptcha_secret_key')) && isset($_GET['w']) && (isset($_GET['u']) || isset($_GET['p']))) { ?>
                        <button class="btn btn-danger btn-block" onclick="location.replace(<?php echo attr_js('./index.php?' . QueryString::buildUntyped(['requestNew' => 1, 'site' => $session->get('site_id')] + $redirectParams)); ?>)"><?php echo xlt('Reset Credentials'); ?></button>
                    <?php } ?>
                </div>
                </fieldset>
                <?php if (!(empty($hiddenLanguageField))) {
                    echo $hiddenLanguageField;
                } ?>
            </form>
        </div>
    </div><!-- div wrapper -->
        <?php } ?> <!--  logon wrapper -->

    <div id="alertStore" class="d-none">
        <div class="h6 alert alert-warning alert-dismissible fade show my-1 py-1" role="alert">
            <button type="button" class="close my-1 py-0" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
    </div>

    <script>
        var tab_mode = true;
        var webroot_url = <?php echo js_escape($globalsBag->get('web_root')) ?>;

        function restoreSession() {
            //dummy functions so the dlgopen function will work in the patient portal
            return true;
        }

        var isPortal = 1;

        $(function () {
            <?php // if something went wrong
            if ($globalsBag->getBoolean('portal_two_pass_reset') && !empty($globalsBag->getString('google_recaptcha_site_key')) && !empty($globalsBag->getString('google_recaptcha_secret_key')) && isset($_GET['requestNew'])) {
                SessionUtil::setSession([
                    'register' => true,
                    'authUser' => 'portal-user',
                    'pid' => true,
                ]);
                ?>
            $('.datepicker').datetimepicker({
                <?php $datetimepicker_timepicker = false; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = false; ?>
                <?php require $globalsBag->get('srcdir') . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
            });
            $(document.body).on('hidden.bs.modal', function () {
                callServer('cleanup');
            });
            $("#resetPass").on('submit', function (e) {
                e.preventDefault();
                callServer('reset_password');
                return false;
            });
            <?php } ?>
            <?php if (isset($_GET['w'])) { ?>
            // mdsupport - Would be good to include some clue about what went wrong!
                <?php // One generic message for every failure so the page never reveals which credential was wrong. ?>
            bsAlert(<?php echo $globalsBag->getBoolean('enforce_signin_email')
                ? xlj('Something went wrong. Please check Username, Password and E-Mail Address and try again.')
                : xlj('Something went wrong. Please check Username and Password and try again.'); ?>);
            <?php } elseif (isset($_GET['session']) && $_GET['session'] === 'expired') { ?>
            bsAlert(<?php echo xlj('Your portal session has ended. Please sign in.'); ?>);
            <?php } ?>
            <?php if (isset($_GET['oe'])) { ?>
            // mdsupport - Would be good to include some clue about what went wrong!
            bsAlert(<?php echo xlj('Something went wrong. Onetime Authentication! Expired.'); ?>);
            <?php } ?>
            <?php if (isset($_GET['oi'])) { ?>
            // mdsupport - Would be good to include some clue about what went wrong!
            bsAlert(<?php echo xlj('Something went wrong. Onetime Authentication! Invalid.'); ?>);
            <?php } ?>
            <?php // if successfully logged out
            if (isset($_GET['logout'])) { ?>
            bsAlert(<?php echo xlj('You have been successfully logged out.'); ?>);
            <?php } ?>

            return false;
        });

        function callServer(action) {
            var data = {};
            if (action === 'reset_password') {
                data = {
                    'action': action,
                    'dob': $("#dob").val(),
                    'last': $("#lname").val(),
                    'first': $("#fname").val(),
                    'email': $("#emailInput").val(),
                    'g-recaptcha-response': grecaptcha.getResponse(),
                    'csrf_token_form': $("#csrf_token_form").val()
                }
            }
            if (action === 'cleanup') {
                data = {
                    'action': action
                }
            }
            $.ajax({
                type: 'GET',
                url: './account/account.php',
                data: data
            }).done(function (rtn) {
                if (action === "cleanup") {
                    let url = <?php echo js_escape('./index.php?' . QueryString::buildUntyped(['site' => $session->get('site_id')])); ?>; // Goto landing page.
                    let redirectUrl = $("#redirect").val();
                    if (redirectUrl) {
                        const params = new URLSearchParams({ redirect: redirectUrl });
                        url += "&" + params;
                    }
                    window.location.href = url;
                } else if (action === "reset_password") {
                    if (JSON.parse(rtn) === 1) {
                        dialog.alert(<?php echo xlj("Check your email inbox (and possibly your spam folder) for further instructions to reset your password. If you have not received an email, then recommend contacting the clinic.") ?>);
                        return false;
                    } else {
                        dialog.alert(<?php echo xlj("Something went wrong. Recommend contacting the clinic.") ?>);
                        return false;
                    }
                }
            }).fail(function (err) {
                var message = <?php echo xlj('Something went wrong.') ?>;
                alert(message);
            });
        }

        function bsAlert(msg) {
            let divAlert = document.getElementById("alertStore").querySelector("div.alert").cloneNode(true);
            document.querySelector("form").prepend(divAlert);
            let strongMsg = document.createElement("strong");
            strongMsg.innerHTML = msg;
            divAlert.prepend(strongMsg);
            setTimeout(() => {
                document.querySelector("div.alert").remove();
            }, 6000);
        }
    </script>
</body>
</html>
