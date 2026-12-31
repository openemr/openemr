<?php

/**
 * The outside frame that holds all of the OpenEMR User Interface.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ranganath Pathak <pathak@scrs1.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2018 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Ranganath Pathak <pathak@scrs1.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Set $sessionAllowWrite to true to prevent session concurrency issues during authorization and app setup related code
$sessionAllowWrite = true;
// This page checks the second factor, so auth.inc.php may start a login here or resume one held for it
$resumesPendingMfaLogin = true;
// It decides whether a user is held at MFA enrollment (force_mfa), so it must run while one is
$allowedDuringMfaEnrollment = true;
// It decides the same for a required password change
$allowedDuringPasswordChange = true;
require_once('../globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthEvent;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\LoginFacility;
use OpenEMR\Common\Auth\LoginPasswordStatus;
use OpenEMR\Common\Auth\MfaChallengeUser;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Common\Auth\MfaUtils;
use OpenEMR\Common\Auth\PasswordChangeGate;
use OpenEMR\Common\Auth\PendingMfaLogin;
use OpenEMR\Common\Auth\SignedInUser;
use OpenEMR\Common\Auth\U2fAnswer;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\RandomGenUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FacilityService;
use OpenEMR\Services\ListService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

///////////////////////////////////////////////////////////////////////
// Functions to support MFA.
///////////////////////////////////////////////////////////////////////

function generate_html_start(): void
{
    ?>
    <html>
    <head>
    <?php Header::setupHeader(); ?>
    <title><?php echo xlt("MFA Authorization"); ?></title>
    <style>
    .alert-msg {
        font-size:100%;
        font-weight:700;
    }
    </style>
    <?php
}

function generate_html_u2f(): void
{
    global $appId;
    ?>
    <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/library/js/u2f-api.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
    <script>
        function doAuth() {
            var f = document.getElementById("u2fform");
            var requests = JSON.parse(f.form_requests.value);
            // The server's getAuthenticateData() repeats the same challenge in all requests.
            var challenge = requests[0].challenge;
            var registeredKeys = new Array();
            for (var i = 0; i < requests.length; ++i) {
                registeredKeys[i] = {"version": requests[i].version, "keyHandle": requests[i].keyHandle};
            }
            u2f.sign(
                <?php echo js_escape($appId); ?>,
                challenge,
                registeredKeys,
                function (data) {
                    if (data.errorCode && data.errorCode != 0) {
                        alert(<?php echo xlj("Key access failed with error"); ?> +' ' + data.errorCode);
                        return;
                    }
                    f.form_response.value = JSON.stringify(data);
                    f.submit();
                },
                60
            );
        }

    </script>
    <?php
}
function input_focus(): void
{
    ?>
    <script>
        $(function () {
                $('#totp').focus();
        });
    </script>

    <?php
}

function generate_html_top(): void
{
    echo '</head>';
    echo '<body>';
}

// The challenge form sends back only what marks it as a login and which
// challenge it answers. The session remembers who passed the first factor
// (PendingMfaLogin), so the password and any external sign-in token never
// travel through the form.
function generate_html_middle(PendingMfaLogin $pendingMfaLogin): void
{
    echo '<input type="hidden" name="new_login_session_management" value="1" />'
        . '<input type="hidden" name="' . attr(PendingMfaLogin::CHALLENGE_ID_FIELD) . '" value="' . attr($pendingMfaLogin->challengeId) . '" />';
}

function generate_html_end(): int
{
    echo "</div></body></html>\n";
    return 0;
}

if (isset($_POST['new_login_session_management'])) {
///////////////////////////////////////////////////////////////////////
// Begin code to support U2F and APP Based TOTP logic.
///////////////////////////////////////////////////////////////////////
    $pendingMfaLogin = PendingMfaLogin::resumeForChallengeAnswer(CurrentRequest::get(), $session, ServiceContainer::getClock());
    $mfaUser = MfaChallengeUser::of($pendingMfaLogin, $session);
    if (!$mfaUser instanceof MfaChallengeUser) {
        // As when the held login expired between auth.inc.php and here
        authCloseSession();
        authLoginScreen();
    }

    $errormsg = '';
    $regs = [];          // for mapping device handles to their names
    $registrations = []; // the array of stored registration objects
    $res1 = sqlStatement(
        "SELECT a.name, a.method, a.var1 FROM login_mfa_registrations AS a " .
        "WHERE a.user_id = ? AND (a.method = 'TOTP' OR a.method = 'U2F') ORDER BY a.name",
        [$mfaUser->id]
    );

    $registrationAttempt = false;
    $isU2F = false;
    $isTOTP = false;
    while ($row1 = sqlFetchArray($res1)) {
        $registrationAttempt = true;
        if ($row1['method'] === 'U2F') {
            $isU2F = true;
            $regobj = json_decode((string) $row1['var1']);
            $regs[json_encode($regobj->keyHandle)] = $row1['name'];
            $registrations[] = $regobj;
        } else { // $row1['method'] == 'TOTP'
            $isTOTP = true;
        }
    }

    if (!$registrationAttempt && $pendingMfaLogin instanceof PendingMfaLogin) {
        // The user's second factors were removed while the challenge was
        // open. Only a second factor may complete a held login.
        PendingMfaLogin::discard($session);
        authCloseSession();
        authLoginScreen();
    }

    if ($registrationAttempt) {
        $requests = '';
        $errortype = '';
        if ($isU2F) {
            // There is at least one U2F key registered so we have to request or verify key data.
            // https is required, and with a proxy the server might not see it.
            $scheme = "https://";
            $appId = $scheme . $_SERVER['HTTP_HOST'];
            $u2f = new u2flib_server\U2F($appId);
        }
        $userid = $mfaUser->id;
        $mfaPost = CurrentRequest::get()->request;
        $form_response = InputString::of($mfaPost, 'form_response') ?? '';
        if ($form_response) {
            // TOTP METHOD enabled if TOTP is visible in post request
            $totp = InputString::of($mfaPost, 'totp') ?? '';
            // Null for anything but a U2F answer, such as a TOTP field posted as an array
            $u2fAnswer = $isU2F ? U2fAnswer::decode($form_response) : null;
            if (trim($totp) !== '' && $isTOTP) {
                $errormsg = false;

                // Delegate TOTP verification to MfaUtils::check so both the
                // web login (this file) and the OAuth2 password grant
                // (UserRepository::getAccountByPassword) share one
                // implementation. That gives web login the same TOTP
                // replay protection MfaUtils::checkTOTP enforces (rejecting
                // the same 6-digit code within its 90s acceptance window)
                // for free — a code observed via shoulder-surfing or a
                // screenshot can no longer be replayed on the web form.
                $mfa = new MfaUtils($userid);
                $form_response = $mfa->check($totp, MfaUtils::TOTP);

                if ($form_response) {
                    // Keep track of when challenges were last answered correctly.
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE users_secure SET last_challenge_response = NOW() WHERE id = ?",
                        [$mfaUser->id],
                        noLog: true
                    );
                    // Full auth (password + MFA) succeeded — zero the
                    // MFA-specific counters so the next login session
                    // starts fresh.
                    $ip = collectIpAddresses();
                    AuthUtils::resetMfaChallengeCounters(
                        $mfaUser->username,
                        $ip['ip']
                    );
                } else {
                    EventAuditLogger::getInstance()->logAuthFailure(
                        AuthEvent::mfa(),
                        $mfaUser->username,
                        $mfaUser->authGroup,
                        'TOTP code incorrect'
                    );
                    // MfaUtils::checkTOTP / checkU2F both bump the
                    // mfa_fail_counter / mfa_login_fail_counter and
                    // enforce the block gate; no additional counter
                    // work required here.
                    $errormsg = xl("The code you entered was not valid");
                    $errortype = "TOTP";
                }
            } elseif ($u2fAnswer instanceof \stdClass) { // Otherwise use U2F METHOD
                // We have key data, check if it matches what was registered.
                $tmprow = sqlQuery("SELECT login_work_area FROM users_secure WHERE id = ?", [$userid]);
                try {
                    $registration = $u2f->doAuthenticate(
                        json_decode((string) $tmprow['login_work_area']), // these are the original challenge requests
                        $registrations,
                        $u2fAnswer
                    );
                    // Stored registration data needs to be updated because the usage count has changed.
                    // We have to use the matching registered key.
                    $strhandle = json_encode($registration->keyHandle);
                    if (isset($regs[$strhandle])) {
                        sqlStatement(
                            "UPDATE login_mfa_registrations SET `var1` = ? WHERE " .
                            "`user_id` = ? AND `method` = 'U2F' AND `name` = ?",
                            [json_encode($registration), $userid, $regs[$strhandle]]
                        );
                    } else {
                        error_log("Unexpected keyHandle returned from doAuthenticate(): '" . errorLogEscape($strhandle) . "'");
                    }
                    // Keep track of when challenges were last answered correctly.
                    sqlStatement(
                        "UPDATE users_secure SET last_challenge_response = NOW() WHERE id = ?",
                        [$mfaUser->id]
                    );
                } catch (\u2flib_server\Error $e) {
                    // Authentication failed so we will build the U2F form again.
                    $form_response = '';
                    EventAuditLogger::getInstance()->logAuthFailure(
                        AuthEvent::mfa(),
                        $mfaUser->username,
                        $mfaUser->authGroup,
                        'U2F authentication error: ' . $e->getMessage()
                    );
                    $errormsg = xl('U2F Key Authentication error') . ": " . $e->getMessage();
                    $errortype = "U2F";
                }
            } else {
                // No answer this user can give, so ask again
                $form_response = '';
            }
        }
        if (!$form_response) {
            if (!$pendingMfaLogin instanceof PendingMfaLogin) {
                $firstFactor = FirstFactor::ofLoginPost($mfaPost, OEGlobalsBag::getInstance());
                if (!$firstFactor instanceof FirstFactor) {
                    // Only a first factor this request proved may start a challenge.
                    authCloseSession();
                    authLoginScreen();
                }
                // Hold the first factor until the second passes, so the
                // session does not count as signed in meanwhile.
                $pendingMfaLogin = PendingMfaLogin::hold(
                    $session,
                    InputString::of($mfaPost, 'facility') ?? '',
                    $firstFactor,
                    ServiceContainer::getClock()
                );
            }
            generate_html_start();
            if ($isU2F) {
                generate_html_u2f();
            }
            if ($isTOTP) {
                input_focus();
            }
            generate_html_top();
            if ($isTOTP) {
                echo '<div class="container">';
                echo '<div class="row">';
                echo '    <div class="col-sm-12">';
                echo '        <h2>' . xlt('TOTP Verification') . '</h2>';
                echo '    </div>';
                echo '</div>';
                if ($errormsg && $errortype === "TOTP") {
                    echo '<div class="row"><div class="col-sm-12"><div class="alert alert-danger alert-msg">' . text($errormsg) . '</div></div></div>';
                }

                echo '<div class="row">';
                echo '  <div class="col-sm-12">';
                echo '      <form method="post" action="' . attr('main_screen.php?' . QueryString::build(['auth' => 'login', 'site' => CurrentRequest::get()->query->getString('site')])) . '" target="_top" name="challenge_form" id="challenge_form">';
                echo '              <fieldset>';
                echo '                  <legend>' . xlt('Provide TOTP code') . '</legend>';
                echo '                  <div class="form-group">';
                echo '                      <div class="col-sm-6 offset-sm-3">';
                echo '                          <label for="totp">' . xlt('Enter the code from your authentication application on your device') . ':</label>';
                echo '                          <input type="text" name="totp" class="form-control input-lg" id="totp" maxlength="12" required>';
                echo '                          <input type="hidden" name="form_response" value="true" />';
                generate_html_middle($pendingMfaLogin);
                echo '                  </div>';
                echo '              </fieldset>';
                echo '                  <div class="form-group clearfix">';
                echo '                      <div class="col-sm-12 text-left position-override">';
                echo '                          <button type="submit" class="btn btn-secondary btn-save">' . xlt('Authenticate TOTP') . '</button>';
                echo '                  </div>';
                echo '              </div>';
                echo '          </div>';
                echo '      </form>';
                echo '  </div>';
                echo '</div>';
            }
            if ($isU2F) {
                // There is no key data yet or authentication failed, so we need to solicit it.
                $requests = json_encode($u2f->getAuthenticateData($registrations));
                // Persist the challenge also in the database because the browser is untrusted.
                sqlStatement(
                    "UPDATE users_secure SET login_work_area = ? WHERE id = ?",
                    [$requests, $userid]
                );

                echo '<div class="container">';
                echo '<div class="row">';
                echo '    <div class="col-sm-12">';
                echo '        <h2>' . xlt('U2F Key Verification') . '</h2>';
                echo '    </div>';
                echo '</div>';
                if ($errormsg && $errortype === "U2F") {
                    echo '<div class="row"><div class="col-sm-12"><div class="alert alert-danger  alert-msg">' . text($errormsg) . '</div></div></div>';
                }
                echo '<div class="row">';
                echo '  <div class="col-sm-12">';
                echo '          <form method="post" name="u2fform" id="u2fform" action="' . attr('main_screen.php?' . QueryString::build(['auth' => 'login', 'site' => CurrentRequest::get()->query->getString('site')])) . '" target="_top">';
                echo '              <fieldset>';
                echo '                  <legend>' . xlt('Insert U2F Key') . '</legend>';
                echo '                  <div class="form-group">';
                echo '                      <div class="col-sm-6 offset-sm-3">';
                echo '                          <ul>';
                echo '                              <li>' . xlt('Insert your key into a USB port and click the Authenticate button below.') . '</li>';
                echo '                              <li>' . xlt('Then press the flashing button on your key within 1 minute.') . '</li>';
                echo '                          </ul>';
                echo '                  </div>';
                echo '              </fieldset>';
                echo '                  <div class="form-group clearfix">';
                echo '                      <div class="col-sm-12 text-left position-override">';
                echo '                          <button type="button"  id="authutf" class="btn btn-secondary btn-save" onclick="doAuth()">' . xlt('Authenticate U2F') . '</button>';
                echo '                          <input type="hidden" name="form_requests" value="' . attr($requests) . '" />';
                echo '                          <input type="hidden" name="form_response" value="" />';
                generate_html_middle($pendingMfaLogin);
                echo '                      </div>';
                echo '                  </div>';
                echo '          </form>';
                echo '  </div>';
                echo '</div>';
            }
            exit(generate_html_end());
        }

        if ($pendingMfaLogin instanceof PendingMfaLogin) {
            $pendingMfaLogin->complete($session);
            // The first factor passed up to TIMEOUT_SECONDS ago. Refuse an account
            // disabled, or a password changed, since then.
            if (!AuthUtils::authCheckSession()) {
                EventAuditLogger::getInstance()->logAuthFailure(
                    AuthEvent::mfa(),
                    $mfaUser->username,
                    $mfaUser->authGroup,
                    'account disabled or password changed while the challenge was open'
                );
                authCloseSession();
                authLoginScreen();
            }
        }
    }
    ///////////////////////////////////////////////////////////////////////
    // End of U2F and APP Based TOTP logic.
    ///////////////////////////////////////////////////////////////////////


    // Creates a new session id when load this outer frame
    // (allows creations of separate OpenEMR frames to view patients concurrently
    //  on different browser frame/windows)
    // This session id is used below in the restoreSession.php include to create a
    // session cookie for this specific OpenEMR instance that is then maintained
    // within the OpenEMR instance by calling top.restoreSession() whenever
    // refreshing or starting a new script.

    // This is a new login, so create a new session id and remove the old session
    $session->migrate(true);
    // Set up the csrf private_key
    //  Note this key always remains private and never leaves server session. It is used to create
    //  the csrf tokens.
    //  Generated only on the new-login path. Rotating it on every main_screen.php load
    //  invalidates CSRF tokens already embedded in long-lived iframes (e.g. dated_reminders,
    //  which polls every 60s with the token captured at render time).
    CsrfUtils::setupCsrfKey($session);
    // Only a new login picks the facility. Other posts here (a patient opened in a new
    // window) keep the facility the session already has.
    if (OEGlobalsBag::getInstance()->getBoolean('login_into_facility')) {
        $authUserId = $session->get('authUserID');
        $session->set('facilityId', (new LoginFacility(new FacilityService()))->chosen(
            $pendingMfaLogin instanceof PendingMfaLogin
                ? $pendingMfaLogin->facility
                : InputString::of(CurrentRequest::get()->request, 'facility') ?? '',
            is_numeric($authUserId) ? (int) $authUserId : 0,
        ));
        if (OEGlobalsBag::getInstance()->getBoolean('set_facility_cookie')) {
            // set cookie with facility for the calendar screens
            setcookie("pc_facility", (string) $session->get('facilityId'), ['expires' => time() + (3600 * 365), 'path' => OEGlobalsBag::getInstance()->getWebRoot()]);
        }
    }
} else {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    $session->migrate(false);
}
// Set up the session uuid. This will be used for mapping session setting to database.
//  At this time only used for lastupdate tracking
SessionTracker::setupSessionDatabaseTracker();

$session->set("encounter", '');

// Record a required change before the MFA enrollment exit below, so the hold outlasts force_mfa.
// LDAP users keep their password in the directory, so neither expiry nor a required change applies.
$passwordStatus = PasswordChangeGate::holdUntilDecided($session, fn(): LoginPasswordStatus => LoginPasswordStatus::forUser(
    AuthUtils::useActiveDirectory() ? null : SignedInUser::id($session),
    OEGlobalsBag::getInstance()->getInt('password_expiration_days'),
    ServiceContainer::getClock()->now(),
    ServiceContainer::getLogger(),
));
$is_expired = $passwordStatus->expired;

// When the site requires MFA for how this user signed in (force_mfa, and
// force_mfa_google_signin for a Google sign-in), a user with no registered
// second factor is held at TOTP enrollment: auth.inc.php sends every other page
// there until a factor is registered. A user who already has a second factor
// was challenged for it above.
$mfaUtils = new MfaUtils($session->get('authUserID'));
// A held session never answered a second factor. If the user has one by now
// (registered from another session), or the site no longer holds this
// sign-in, sign the held session out to sign in again; only a session that
// was never held is released below.
if (MfaEnrollmentGate::mustSignInAgain($session, OEGlobalsBag::getInstance(), $mfaUtils->isMfaRequired(...))) {
    MfaEnrollmentGate::release($session);
    $signInAgainUrl = MfaEnrollmentGate::signInAgainUrl(OEGlobalsBag::getInstance(), $session);
    authCloseSession();
    header('Location: ' . $signInAgainUrl);
    exit();
}
if (MfaEnrollmentGate::enrollmentRequired($session, OEGlobalsBag::getInstance()) && $mfaUtils->mustEnrollMfa(true)) {
    // A hold starts only in the request whose login verified a first factor.
    // Any other session that needs enrollment (one that signed in before the
    // site required MFA for it, reaching here by opening a patient in a new
    // window or by posting login fields) signs in again, since a Google hold
    // waives the password.
    if (!MfaEnrollmentGate::signedInNow(CurrentRequest::get())) {
        $signInAgainUrl = MfaEnrollmentGate::signInAgainUrl(OEGlobalsBag::getInstance(), $session);
        authCloseSession();
        header('Location: ' . $signInAgainUrl);
        exit();
    }
    MfaEnrollmentGate::hold($session);
    header('Location: ' . OEGlobalsBag::getInstance()->getWebRoot() . MfaEnrollmentGate::ENROLLMENT_PATH);
    exit();
}
MfaEnrollmentGate::release($session);

if (PasswordChangeGate::isHeld($session)) {
    header('Location: ' . OEGlobalsBag::getInstance()->getWebRoot() . PasswordChangeGate::CHANGE_PATH);
    exit();
}

$listSvc = new ListService();
$_tabs = $listSvc->getOptionsByListName('default_open_tabs', ['activity' => 1]);
// Set below when a patient opens in a new window; main.php shows it once.
$session->remove('open_patient_tab');

if ($is_expired) {
    // display the php file containing the password expiration message.
    array_unshift($_tabs, [
        'notes' => "interface/main/pwd_expires_alert.php?" . QueryString::build(['csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)]),
        'id' => "adm",
        "label" => xl("Password Reset"),
    ]);
} elseif (!empty($_POST['patientID'])) {
    // A patient opened in a new window, as from the Patient Finder or Patient Tracker:
    // main.php shows this Dashboard first, and only on the window's first load. It is kept
    // out of default_open_tabs, which main.php reloads from: a reload would otherwise run
    // set_pid again and switch the window back to this patient.
    $patientID = (int) $_POST['patientID'];
    $dashboardQuery = ['set_pid' => $patientID];
    if (!empty($_POST['encounterID'])) {
        $dashboardQuery['set_encounterid'] = (int) $_POST['encounterID'];
    }
    $dashboardQuery['csrf_token_form'] = CsrfUtils::collectCsrfToken(session: $session);
    // Tab paths start at the project root: main.php puts the web root in front of them
    // and drops any that DefaultTabsFilter cannot find under the root.
    $_notes = 'interface/patient_file/summary/demographics.php?' . http_build_query($dashboardQuery);
    $session->set('open_patient_tab', [
        'notes' => $_notes,
        'id' => "pat",
        'label' => xl("Dashboard"),
    ]);
} elseif (isset($_GET['mode']) && $_GET['mode'] == "loadcalendar") {
    // Load the calendar, at the end
    $query = CurrentRequest::get()->query;
    $calendarParams = ['pid' => $query->getString('pid')];
    if ($query->has('date')) {
        $calendarParams['date'] = $query->getString('date');
    }
    $_tabs[] = [
        'notes' => 'calendar/index.php?' . QueryString::build($calendarParams),
        'id' => "cal",
        "label" => xl("Calendar"),
    ];
}

// Will set Session variables to communicate settings to tab layout
$session->set('default_open_tabs', $_tabs);
// mdsupport - Apps processing invoked for valid app selections from list
if ((isset($_POST['appChoice'])) && ($_POST['appChoice'] !== '*OpenEMR')) {
    $session->set('app1', $_POST['appChoice']);
}

// Pass a unique token, so main.php script can not be run on its own
$tokenMainPhp = RandomGenUtils::createUniqueToken();
$session->set('token_main_php', $tokenMainPhp);
// The previous acceptance time belongs to the previous token.
SessionUtil::unsetSession('token_main_php_at');
$siteId = $session->get('site_id');
header(
    'Location: ' . OEGlobalsBag::getInstance()->getWebRoot() . "/interface/main/tabs/main.php?" . QueryString::build(['token_main' => $tokenMainPhp, 'site' => is_string($siteId) ? $siteId : ''])
);
exit();
?>
