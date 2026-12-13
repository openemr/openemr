<?php

/**
 * Holds a signed-in user at MFA enrollment while the force_mfa global is on.
 *
 * main_screen.php marks the session when a user with no second factor signs
 * in under force_mfa. While the mark is set, auth.inc.php sends every page
 * that has not opted in to the TOTP enrollment page, so the user can do
 * nothing else until a factor is registered. Registering clears the mark and
 * signs the user out, so the next login is challenged for the new factor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class MfaEnrollmentGate
{
    public const SESSION_KEY = 'mfa_enrollment_required';

    /** The page a held user is sent to, relative to the web root. */
    public const ENROLLMENT_PATH = '/interface/usergroup/mfa_totp.php?action=reg1';

    public static function hold(SessionInterface $session): void
    {
        $session->set(self::SESSION_KEY, true);
    }

    public static function release(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }

    /**
     * Whether the user must still enroll before using anything else. A site
     * that turns force_mfa off releases users already held.
     */
    public static function isHeld(SessionInterface $session, bool $forceMfa): bool
    {
        return $forceMfa && $session->get(self::SESSION_KEY) === true;
    }
}
