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

use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class PasswordChangeGate
{
    public const SESSION_KEY = 'password_change_required';

    /** The page a held user is sent to, relative to the web root. */
    public const CHANGE_PATH = '/interface/usergroup/user_info.php';

    /**
     * Hold the user when a change is required, and release them otherwise.
     * The gate holds only a password sign-in: a user who signed in with Google
     * never typed the password, and may have no local one for the form to confirm.
     */
    public static function holdIfRequired(SessionInterface $session, LoginPasswordStatus $status): void
    {
        $recorded = $session->get(MfaEnrollmentGate::SIGNED_IN_WITH_KEY);
        $firstFactor = is_string($recorded) ? FirstFactor::tryFrom($recorded) : null;
        if ($status->mustChange && ($firstFactor ?? FirstFactor::Password) === FirstFactor::Password) {
            $session->set(self::SESSION_KEY, true);
            return;
        }
        self::release($session);
    }

    /**
     * Hold the session, read its password status, then hold or release it by
     * that status. A read that throws leaves the session held, not free.
     *
     * @param \Closure(): LoginPasswordStatus $readStatus
     */
    public static function holdUntilDecided(SessionInterface $session, \Closure $readStatus): LoginPasswordStatus
    {
        $session->set(self::SESSION_KEY, true);
        $status = $readStatus();
        self::holdIfRequired($session, $status);
        return $status;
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
        return '../logout.php?site=' . urlencode(is_string($siteId) ? $siteId : '');
    }
}
