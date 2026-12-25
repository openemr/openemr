<?php

/**
 * Signs a user in with an OIDC ID token posted to the login.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Session;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class OidcSignIn
{
    private const FAILURE_LOG = 'OIDC failure';

    private EventDispatcherInterface $dispatcher;

    private AuthUtils $authUtils;

    /**
     * Collaborators left null default to the kernel's dispatcher and a login AuthUtils.
     */
    public function __construct(
        ?EventDispatcherInterface $dispatcher = null,
        ?AuthUtils $authUtils = null,
    ) {
        $this->dispatcher = $dispatcher ?? OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $this->authUtils = $authUtils ?? new AuthUtils('login');
    }

    /**
     * Sign in the user a module listener vouches for, when the caller's IP
     * address is not blocked, the CSRF token is valid, and the account may
     * sign in. Writes an audit row for every refusal. OIDC failures do not
     * add to the IP address's failed-login count: an ID token is signed by
     * the provider and cannot be guessed, and counting provider outages
     * would lock everyone behind a shared address out of their passwords.
     */
    public function attempt(Request $request, SessionInterface $session): bool
    {
        $idToken = InputString::of($request->request, OidcLoginRequestEvent::ID_TOKEN_FIELD);
        if ($idToken === null || $idToken === '') {
            return false;
        }
        if (!$this->authUtils->isExternalLoginAllowed(self::FAILURE_LOG)) {
            return false;
        }
        if (!self::isCsrfTokenValid($request, $session)) {
            $this->authUtils->logExternalLoginFailure(self::FAILURE_LOG, 'CSRF token validation failed');
            return false;
        }

        $event = new OidcLoginRequestEvent($idToken, $request);
        $this->dispatcher->dispatch($event, OidcLoginRequestEvent::EVENT_NAME);
        $identity = $event->getIdentity();
        $token = $event->getToken();
        $audience = $event->getAudience();
        if (!$identity instanceof ExternalIdentityMapping || !$token instanceof ValidatedToken || $audience === null) {
            // A module audits the tokens it rejects. This row covers a token no module took.
            $this->authUtils->logExternalLoginFailure(self::FAILURE_LOG, 'ID token was not accepted');
            return false;
        }

        if (!$this->authUtils->startOidcSession($identity)) {
            return false;
        }
        // Nothing that can fail may come between these: a session without the token would never expire with it.
        $helper = new OidcSessionHelper($session);
        $helper->clearTokenMetadata();
        $helper->setTokenMetadata($token, $audience);
        return true;
    }

    /**
     * A session that never rendered a CSRF token has no key, so
     * collectCsrfToken() throws. That counts as a failed check.
     */
    private static function isCsrfTokenValid(Request $request, SessionInterface $session): bool
    {
        $csrfToken = InputString::of($request->request, OidcLoginRequestEvent::CSRF_TOKEN_FIELD) ?? '';
        try {
            return CsrfUtils::verifyCsrfToken($csrfToken, $session, OidcLoginRequestEvent::CSRF_SUBJECT);
        } catch (\RuntimeException) {
            return false;
        }
    }
}
