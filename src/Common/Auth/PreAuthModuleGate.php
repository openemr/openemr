<?php

/**
 * Decides whether a request bootstraps modules before authentication.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class PreAuthModuleGate
{
    /**
     * Modules bootstrap before auth.inc.php, so they can handle its sign-in
     * events, unless it will only send the request to the login screen. They
     * load for pages that skip authentication, for a signed-in session, and,
     * on the page that handles the login, for a post that carries a first
     * factor or answers the MFA challenge of a held login.
     * A sign-out loads them only to end an OIDC session at its provider.
     *
     * @param bool $ignoreAuth the page does not run auth.inc.php
     * @param bool $pageHandlesLogin the page may start a login or resume one held for its second factor
     * @param ?ClockInterface $clock defaults to the service container's
     */
    public static function bootstrapsModules(
        Request $request,
        SessionInterface $session,
        OEGlobalsBag $globals,
        bool $ignoreAuth,
        bool $pageHandlesLogin,
        ?ClockInterface $clock = null,
    ): bool {
        if ($ignoreAuth) {
            return true;
        }
        if (self::isSignOut($request, $pageHandlesLogin)) {
            return (new OidcSessionHelper($session))->isOidcSession();
        }
        $authUser = $session->get('authUser');
        if (is_string($authUser) && $authUser !== '') {
            return true;
        }
        if (!$pageHandlesLogin) {
            return false;
        }
        return FirstFactor::ofLoginRequest($request, $globals) instanceof FirstFactor
            || PendingMfaLogin::resumeForChallengeAnswer($request, $session, $clock ?? ServiceContainer::getClock()) instanceof PendingMfaLogin;
    }

    /**
     * Whether auth.inc.php will sign the user out and end the request. Never
     * true on the page that handles the login, where it may sign a user in.
     */
    public static function isSignOut(Request $request, bool $pageHandlesLogin): bool
    {
        return !$pageHandlesLogin && InputString::of($request->query, 'auth') === 'logout';
    }
}
