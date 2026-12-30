<?php

/**
 * Holds a signed-in user at the Change Password page while an administrator
 * requires them to choose a new password (users_secure.force_new_password).
 * main_screen.php marks the session at sign-in. While the mark is set,
 * auth.inc.php sends every page that has not opted in to the change page.
 * A successful change clears the flag and the mark and signs the user out,
 * so they sign in again with the new password.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Http\QueryString;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class PasswordChangeGate
{
    public const SESSION_KEY = 'password_change_required';

    /** The page a held user is sent to, relative to the web root. */
    public const CHANGE_PATH = '/interface/usergroup/user_info.php';

    /**
     * Hold the user when a change is required, and release them otherwise.
     * The gate holds only a password sign-in: a user who signed in with Google
     * or OIDC never typed the password, and may have no local one for the form
     * to confirm.
     */
    public static function holdIfRequired(SessionInterface $session, LoginPasswordStatus $status): void
    {
        if ($status->mustChange && self::isPasswordSignIn($session)) {
            $session->set(self::SESSION_KEY, true);
            return;
        }
        self::release($session);
    }

    /**
     * Hold a password sign-in, read its password status, then hold or release
     * it by that status. A read that throws leaves a password sign-in held, not
     * free. An external sign-in uses no local password, so neither a required
     * change nor expiry applies: skip the read, so nothing can throw before
     * main_screen.php decides the MFA enrollment hold.
     *
     * @param \Closure(): LoginPasswordStatus $readStatus
     */
    public static function holdUntilDecided(SessionInterface $session, \Closure $readStatus): LoginPasswordStatus
    {
        if (!self::isPasswordSignIn($session)) {
            return LoginPasswordStatus::none();
        }
        $session->set(self::SESSION_KEY, true);
        $status = $readStatus();
        self::holdIfRequired($session, $status);
        return $status;
    }

    /**
     * At sign-in, hold a password sign-in until main_screen.php decides its hold,
     * so a failure before that decision leaves it held, and drop any hold an
     * earlier sign-in left on an external sign-in. The login form posts to
     * main_screen.php, which is reachable while held.
     */
    public static function holdNewSignIn(SessionInterface $session): void
    {
        if (self::isPasswordSignIn($session)) {
            $session->set(self::SESSION_KEY, true);
            return;
        }
        self::release($session);
    }

    /** A session with no recorded first factor counts as a password sign-in. */
    public static function isPasswordSignIn(SessionInterface $session): bool
    {
        $recorded = $session->get(MfaEnrollmentGate::SIGNED_IN_WITH_KEY);
        $firstFactor = is_string($recorded) ? FirstFactor::tryFrom($recorded) : null;
        return ($firstFactor ?? FirstFactor::Password) === FirstFactor::Password;
    }

    public static function release(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }

    public static function isHeld(SessionInterface $session): bool
    {
        return $session->get(self::SESSION_KEY) === true;
    }

    /**
     * The link back to sign-in after a held user's change succeeds, or null when
     * the user isn't held. It names the site, which the session loses when it ends.
     */
    public static function signInUrlAfterChange(SessionInterface $session): ?string
    {
        if (!self::isHeld($session)) {
            return null;
        }
        $siteId = $session->get('site_id');
        return '../logout.php?' . QueryString::build(['site' => is_string($siteId) ? $siteId : '']);
    }
}
