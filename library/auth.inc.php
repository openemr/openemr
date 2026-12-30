<?php

/**
 * Authorization functions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    ViCarePlus <visolve_emr@visolve.com>
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    cfapress
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\GoogleIdentity;
use OpenEMR\Common\Auth\LoginHold;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionGuard;
use OpenEMR\Common\Auth\Oidc\Session\OidcSignIn;
use OpenEMR\Common\Auth\PendingMfaLogin;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

$incoming_site_id = '';
$firstFactor = FirstFactor::ofLoginRequest(CurrentRequest::get(), OEGlobalsBag::getInstance());
$oidcSessionGuard = new OidcSessionGuard();
// Only the page that checks the second factor (main_screen.php) may start a
// login or resume one held for it; every other page treats both as signed out.
$pageHandlesLogin = ($resumesPendingMfaLogin ?? false) === true;
$pendingMfaLogin = $pageHandlesLogin
    ? PendingMfaLogin::resumeForChallengeAnswer(CurrentRequest::get(), $session, ServiceContainer::getClock())
    : null;
if (
    $pendingMfaLogin instanceof PendingMfaLogin
    && !(new AuthUtils('login'))->mayResumeHeldLogin($pendingMfaLogin, $oidcSessionGuard->endReason($session))
) {
    // The first factor's checks would now refuse this login, so resuming must too.
    PendingMfaLogin::discard($session);
    $session->set('loginfailure', 1);
    authLoginScreen();
}

if ($pendingMfaLogin instanceof PendingMfaLogin) {
    // main_screen.php checks the second factor and completes the login.
    // Skip the session expiration check below since the entry in session_tracker is not ready yet
    $skipSessionExpirationCheck = true;
} elseif ($pageHandlesLogin && $firstFactor instanceof FirstFactor) {
    // Attempt login. A new first factor replaces any login still waiting on its second.
    PendingMfaLogin::discard($session);

    // set the language
    $session->set('language_choice', (!empty($_POST['languageChoice']) ? $_POST['languageChoice'] : 1));

    // set language direction according to language choice. Later in globals.php we'll override main theme name if needed.
    $session->set('language_direction', getLanguageDir($session->get('language_choice')));

    $loginPost = CurrentRequest::get()->request;
    $passTemp = InputString::of($loginPost, 'clearPass') ?? '';
    $googleIdentity = $firstFactor === FirstFactor::GoogleSignIn
        ? AuthUtils::signInWithGoogle(InputString::of($loginPost, 'google_signin_token') ?? '')
        : null;
    $login_success = match ($firstFactor) {
        FirstFactor::Oidc => (new OidcSignIn())->attempt(CurrentRequest::get(), $session),
        FirstFactor::GoogleSignIn => $googleIdentity instanceof GoogleIdentity,
        FirstFactor::Password => (new AuthUtils('login'))->confirmPassword(InputString::of($loginPost, 'authUser') ?? '', $passTemp),
    };

    if ($login_success !== true) {
        // login attempt failed
        $session->set('loginfailure', 1);
        if (is_string($_POST['clearPass'] ?? null)) {
            sodium_memzero($_POST["clearPass"]);
        }
        authLoginScreen();
    }

    // login attempt success
    $session->remove('loginfailure');
    $oidcSessionGuard->loginSucceeded($session, $firstFactor);
    MfaEnrollmentGate::recordSignIn($session, $firstFactor, $googleIdentity?->hostedDomain);
    MfaEnrollmentGate::markSignedInNow(CurrentRequest::get());

    // skip the session expiration check below since the entry in session_tracker is not ready yet
    $skipSessionExpirationCheck = true;
} elseif ((isset($_GET['auth'])) && ($_GET['auth'] == "logout")) {
    // Logout
    // If session has timed out / been destroyed, logout record for null user/provider will be invalid.
    $authUser = $session->get('authUser');
    $authProvider = $session->get('authProvider');
    if (!empty($authUser) && !empty($authProvider)) {
        if ((isset($_GET['timeout'])) && ($_GET['timeout'] == "1")) {
            EventAuditLogger::getInstance()->newEvent("logout", $authUser, $authProvider, 0, "timeout, so force logout");
        } else {
            EventAuditLogger::getInstance()->newEvent("logout", $authUser, $authProvider, 1, "success");
        }
    }
    $oidcSessionGuard->signOut($session, authCloseSession(...));
    authLoginScreen(true);
} else {
    // Check if session is valid (already logged in user)
    if (!AuthUtils::authCheckSession()) {
        if (PendingMfaLogin::resume($session, ServiceContainer::getClock()) instanceof PendingMfaLogin) {
            // A login is waiting on its second factor. Refuse this request, which
            // could come from a stale tab or a polling frame, but keep the session
            // so the open challenge can still be answered.
            authLoginScreen(true);
        }
        // Session is not valid (this should only happen if a user's password is changed via another session while the user is logged in)
        EventAuditLogger::getInstance()->newEvent("logout", $session->get('authUser') ?? '', $session->get('authProvider') ?? '', 0, "authCheckSession() check failed, so force logout");
        authCloseSession();
        authLoginScreen(true);
    }
}

// Ensure user has not timed out, if applicable.
// Skip on login since the session_tracker entry is not ready yet.
if (empty($skipSessionExpirationCheck)) {
    $logoutReason = match (true) {
        MfaEnrollmentGate::isUndecided($session) => 'sign-in did not finish',
        SessionTracker::isSessionExpired() => 'timeout',
        default => $oidcSessionGuard->endReason($session),
    };
    if ($logoutReason !== null) {
        // The login failed partway, the user timed out, or the session's OIDC token lapsed.
        EventAuditLogger::getInstance()->newEvent("logout", $session->get('authUser'), $session->get('authProvider'), 0, $logoutReason . ', so force logout');
        authCloseSession();
        authLoginScreen(true);
    } elseif (empty($_REQUEST['skip_timeout_reset'])) {
        // Reset the session expiration timer unless the request opts out (e.g. background
        // polling from Messages, Reminders, or the Flow Board).
        SessionTracker::updateSessionExpiration();
    }
}

// A user held at MFA enrollment or at a required password change reaches only
// the pages that opt in; every other request goes to the hold page. An
// enrollment hold outlasts a policy change: the enrollment page signs it out.
$heldAt = LoginHold::redirectPath(
    $session,
    ($allowedDuringMfaEnrollment ?? false) === true,
    ($allowedDuringPasswordChange ?? false) === true,
);
if ($heldAt !== null) {
    header('Location: ' . OEGlobalsBag::getInstance()->getWebRoot() . $heldAt);
    exit();
}

// below 2 function calls are only completed when environment setting 'THROTTLE_DOWN_WAIT_MILLISECONDS' is set
//  used predominantly by demo farm to prevent abuse of demo farm
$throttleDownWaitMilliseconds = getenv('THROTTLE_DOWN_WAIT_MILLISECONDS', true) ?? 0;
if (empty($skipSessionExpirationCheck) && $throttleDownWaitMilliseconds > 0) {
    SessionTracker::updateSessionThrottleDown();
    SessionTracker::processSessionThrottleDown($throttleDownWaitMilliseconds);
}

function authCloseSession(): void
{
  // Before destroying the session, save its site_id so that the next
  // login will default to that same site.
    global $incoming_site_id;
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $incoming_site_id = $session->get('site_id') ?? '';
    SessionWrapperFactory::getInstance()->destroyCoreSession();
}

function authLoginScreen($timed_out = false): never
{
  // See comment in authCloseSession().
    global $incoming_site_id;
    ?>
<script>
 // Find the top level window for this instance of OpenEMR, set a flag indicating
 // session timeout has occurred, and reload the login page into it.  This is so
 // that beforeunload event handlers will not obstruct the process in this case.
 var w = window;
 while (w.opener) { // in case we are in a dialog window
  var wtmp = w;
  w = w.opener;
  wtmp.close();
 }
    <?php if ($timed_out) { ?>
 w.top.timed_out = true;
    <?php } ?>
 w.top.location.href = <?php echo js_escape(OEGlobalsBag::getInstance()->getString('login_screen') . '?' . QueryString::buildUntyped(['error' => '1', 'site' => $incoming_site_id])); ?>;
</script>
    <?php
    exit;
}

?>
