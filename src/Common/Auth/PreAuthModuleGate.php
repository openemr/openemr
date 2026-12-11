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
use OpenEMR\Core\OEGlobalsBag;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class PreAuthModuleGate
{
    /**
     * Modules bootstrap before auth.inc.php, so a module can handle the
     * sign-in events it dispatches. Bootstrapping is expensive, so a request
     * auth.inc.php will only send to the login screen skips it. Modules load
     * for pages that skip authentication, for a session with a signed-in
     * user, for a login post that carries a first factor, and for an answer
     * to the MFA challenge of a login held for its second factor.
     *
     * @param bool $ignoreAuth the page does not run auth.inc.php
     * @param bool $resumesPendingMfaLogin the page checks the second factor of a held login
     * @param ?ClockInterface $clock defaults to the service container's
     */
    public static function bootstrapsModules(
        Request $request,
        SessionInterface $session,
        OEGlobalsBag $globals,
        bool $ignoreAuth,
        bool $resumesPendingMfaLogin,
        ?ClockInterface $clock = null,
    ): bool {
        if ($ignoreAuth) {
            return true;
        }
        $authUser = $session->get('authUser');
        if (is_string($authUser) && $authUser !== '') {
            return true;
        }
        if (FirstFactor::ofLoginRequest($request, $globals) instanceof FirstFactor) {
            return true;
        }
        return $resumesPendingMfaLogin
            && PendingMfaLogin::resumeForChallengeAnswer($request, $session, $clock ?? ServiceContainer::getClock()) instanceof PendingMfaLogin;
    }
}
