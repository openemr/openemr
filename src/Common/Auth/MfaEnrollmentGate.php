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

    /** The first factor the login verified, recorded by auth.inc.php. */
    public const SIGNED_IN_WITH_KEY = 'mfa_signed_in_with';

    /** The page a held user is sent to, relative to the web root. */
    public const ENROLLMENT_PATH = '/interface/usergroup/mfa_totp.php?action=reg1';

    /**
     * Record the first factor a login verified. Only the login itself may
     * call this: the hold trusts it, not anything a later request posts.
     *
     * A new sign-in also ends any hold left from an earlier one in the same
     * session: main_screen.php challenges a user who has a factor and holds
     * one who still has none.
     */
    public static function recordSignIn(SessionInterface $session, FirstFactor $firstFactor): void
    {
        $session->set(self::SIGNED_IN_WITH_KEY, $firstFactor->value);
        self::release($session);
        // main_screen.php decides the password-change hold again for this sign-in.
        PasswordChangeGate::release($session);
    }

    /**
     * Hold the user, keeping how they signed in: a user who signed in with
     * Google may have no local password for enrollment to confirm. A session
     * with no recorded sign-in is held as a password sign-in.
     */
    public static function hold(SessionInterface $session): void
    {
        $recorded = $session->get(self::SIGNED_IN_WITH_KEY);
        $firstFactor = is_string($recorded) ? FirstFactor::tryFrom($recorded) : null;
        $session->set(self::SESSION_KEY, ($firstFactor ?? FirstFactor::Password)->value);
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
        return self::heldAfter($session, $forceMfa) instanceof FirstFactor;
    }

    /** How the held user signed in, or null when the user is not held. */
    public static function heldAfter(SessionInterface $session, bool $forceMfa): ?FirstFactor
    {
        $value = $session->get(self::SESSION_KEY);
        return $forceMfa && is_string($value) ? FirstFactor::tryFrom($value) : null;
    }
}
