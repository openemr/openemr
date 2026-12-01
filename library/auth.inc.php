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
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Auth\Oidc\Event\OidcLogoutEvent;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationService;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// An OIDC sign-in posts a non-empty ID token string. Any other shape,
// such as an array, is not an OIDC attempt.
$loginPost = CurrentRequest::get()->request->all();
$oidcIdToken = $loginPost['oidc_id_token'] ?? null;
$isOidcAttempt = is_string($oidcIdToken) && $oidcIdToken !== '';

$incoming_site_id = '';
// This is the conditional that ensures that the submission has the required parameters to attempt a login
if (
    isset($_GET['auth'])
    && ($_GET['auth'] == "login")
    && isset($_POST['new_login_session_management'])
    && (
        // Either normal login, google sign-in, or OIDC module authentication
        (isset($_POST['authUser']) && isset($_POST['clearPass']))
        || (OEGlobalsBag::getInstance()->getBoolean('google_signin_enabled') && !empty(OEGlobalsBag::getInstance()->getString('google_signin_client_id')) && !empty($_POST['used_google_signin']) && !empty($_POST['google_signin_token']))
        || $isOidcAttempt
    )
) {
    // Attempt login

    // set the language
    $session->set('language_choice', (!empty($_POST['languageChoice']) ? $_POST['languageChoice'] : 1));

    // set language direction according to language choice. Later in globals.php we'll override main theme name if needed.
    $session->set('language_direction', getLanguageDir($session->get('language_choice')));

    // Note we are purposefully keeping $_POST['clearPass'], which is needed for MFA to work. It is cleared from memory after a
    //  unsuccessful or successful login
    $passTemp = $_POST['clearPass'] ?? '';

    // Dispatch OIDC login event — if a module handles it, skip password/Google auth
    $login_success = false;
    $oidcUnhandled = false;

    // An IP blocked by the per-IP failed-login counter cannot sign in
    // through OIDC either. OIDC failures do not add to that counter: an ID
    // token is signed by the identity provider and cannot be guessed, so a
    // failure is not a brute-force signal, and counting misconfiguration or
    // provider outages would lock everyone behind a shared IP out of the
    // password fallback.
    $oidcAuthUtils = new AuthUtils('login');
    $ip = collectIpAddresses();

    if ($isOidcAttempt) {
        // Check IP block status before OIDC dispatch
        if (!$oidcAuthUtils->isExternalLoginAllowed('OIDC failure')) {
            $session->set('loginfailure', 1);
            authLoginScreen();
        }

        // Validate CSRF token on OIDC token POST to prevent login CSRF attacks.
        // The OIDC module generates the token when it renders the login form,
        // and CsrfUtils verifies it here with the same HMAC mechanism.
        //
        // `verifyCsrfToken` throws RuntimeException when the session lacks
        // `csrf_private_key`, which happens when a pre-auth POST comes from a
        // session that never rendered the login form. Treat the throw as a
        // CSRF failure so the request fails closed through the same audit
        // and re-render path as a bad token (CWE-248).
        $oidcCsrfToken = $loginPost['oidc_csrf_token'] ?? '';
        try {
            $oidcCsrfOk = CsrfUtils::verifyCsrfToken(is_string($oidcCsrfToken) ? $oidcCsrfToken : '', $session, 'oidc_login');
        } catch (\RuntimeException) {
            $oidcCsrfOk = false;
        }
        if (!$oidcCsrfOk) {
            EventAuditLogger::getInstance()->newEvent('login', '', '', 0, 'OIDC failure: ' . $ip['ip_string'] . '. CSRF token validation failed');
            $session->set('loginfailure', 1);
            authLoginScreen();
        }

        // The dispatch is gated on $isOidcAttempt so a misregistered or buggy
        // listener cannot authenticate a password/Google submission, which would
        // bypass the IP block + CSRF checks above.
        $oidcLoginEvent = new OidcLoginRequestEvent($loginPost, CurrentRequest::get()->query->all());
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()
            ->dispatch($oidcLoginEvent, OidcLoginRequestEvent::EVENT_NAME);

        // The listener only names the user. startOidcSession() loads the
        // account and applies the active, group and login checks itself.
        $oidcIdentity = $oidcLoginEvent->getAuthenticatedIdentity();
        $oidcUnhandled = $oidcIdentity === null;
        if ($oidcIdentity !== null && AuthUtils::startOidcSession($oidcIdentity)) {
            $oidcAuthUtils->recordSuccessfulExternalLogin();
            $login_success = true;
        }
        // If $oidcIdToken was POSTed but no listener handled it, or the
        // account checks failed, $login_success stays false and the failure
        // handler below runs. An OIDC submission never falls through to
        // password auth.
    } elseif (
        OEGlobalsBag::getInstance()->getBoolean('google_signin_enabled') &&
        !empty(OEGlobalsBag::getInstance()->getString('google_signin_client_id')) &&
        !empty($_POST['used_google_signin']) &&
        !empty($_POST['google_signin_token'])
    ) {
        // google sign-in
        $login_success = AuthUtils::verifyGoogleSignIn($_POST['google_signin_token']);
    } else {
        // normal login
        $login_success = (new AuthUtils('login'))->confirmPassword($_POST['authUser'] ?? '', $passTemp);
    }

    if ($login_success !== true) {
        // login attempt failed
        if ($oidcUnhandled) {
            // The handling module audits its own token rejections, and
            // startOidcSession() audits account-check failures. Record the
            // outcome here when no listener accepted the token at all, so
            // that case still leaves a row.
            EventAuditLogger::getInstance()->newEvent('login', '', '', 0, 'OIDC failure: ' . $ip['ip_string'] . '. ID token was not accepted');
        }
        $session->set('loginfailure', 1);
        if (isset($loginPost['clearPass'])) {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($_POST["clearPass"]); // @phpstan-ignore openemr.forbiddenRequestGlobals
            } else {
                $_POST["clearPass"] = ''; // @phpstan-ignore openemr.forbiddenRequestGlobals
            }
        }
        authLoginScreen();
    }

    // login attempt success
    $session->remove('loginfailure');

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

    // Dispatch OIDC logout event so module can perform RP-Initiated Logout
    if (OidcSessionHelper::isOidcSession()) {
        $oidcLogoutEvent = new OidcLogoutEvent(
            issuer: OidcSessionHelper::getIssuer() ?? '',
            username: is_string($authUser) ? $authUser : '',
            jti: OidcSessionHelper::getJti(),
        );
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()
            ->dispatch($oidcLogoutEvent, OidcLogoutEvent::EVENT_NAME);
        OidcSessionHelper::clearTokenMetadata();
    }

    authCloseSession();
    authLoginScreen(true);
} else {
    // Check if session is valid (already logged in user)
    if (!AuthUtils::authCheckSession()) {
        // Session is not valid (this should only happen if a user's password is changed via another session while the user is logged in)
        EventAuditLogger::getInstance()->newEvent("logout", $session->get('authUser') ?? '', $session->get('authProvider') ?? '', 0, "authCheckSession() check failed, so force logout");
        authCloseSession();
        authLoginScreen(true);
    }
}

// Ensure user has not timed out, if applicable.
// Skip on login since the session_tracker entry is not ready yet.
if (empty($skipSessionExpirationCheck)) {
    if (SessionTracker::isSessionExpired()) {
        // User has timed out.
        EventAuditLogger::getInstance()->newEvent("logout", $session->get('authUser'), $session->get('authProvider'), 0, "timeout, so force logout");
        authCloseSession();
        authLoginScreen(true);
    } elseif (
        OidcSessionHelper::isOidcSession()
        && OidcSessionHelper::isTokenRevoked(new TokenRevocationService())
    ) {
        // The token this session rests on was revoked, for example by an
        // administrator locking the user out. End the session now rather than
        // at the next refresh or token expiry.
        EventAuditLogger::getInstance()->newEvent('logout', $session->get('authUser'), $session->get('authProvider'), 0, 'OIDC token revoked, so force logout');
        OidcSessionHelper::clearTokenMetadata();
        authCloseSession();
        authLoginScreen(true);
    } elseif (
        OidcSessionHelper::isOidcSession()
        && OidcSessionHelper::isTokenExpired(ServiceContainer::getClock()->now()->getTimestamp())
    ) {
        // OIDC token has expired and no silent refresh occurred — force re-authentication.
        EventAuditLogger::getInstance()->newEvent('logout', $session->get('authUser'), $session->get('authProvider'), 0, 'OIDC token expired, so force logout');
        OidcSessionHelper::clearTokenMetadata();
        authCloseSession();
        authLoginScreen(true);
    } elseif (empty($_REQUEST['skip_timeout_reset'])) {
        // Reset the session expiration timer unless the request opts out (e.g. background
        // polling from Messages, Reminders, or the Flow Board).
        SessionTracker::updateSessionExpiration();
    }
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

function authLoginScreen($timed_out = false): void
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
 w.top.location.href = '<?php echo OEGlobalsBag::getInstance()->get('login_screen') . "?error=1&site=" . $incoming_site_id; ?>';
</script>
    <?php
    exit;
}

?>
