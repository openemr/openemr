<?php

/**
 * Holds a signed-in user at MFA enrollment while the site requires it.
 *
 * main_screen.php marks the session when a user with no second factor signs
 * in while enrollmentRequired() is true. While the mark is set, auth.inc.php
 * sends every page that has not opted in to the TOTP enrollment page, so the user can do
 * nothing else until a factor is registered. Registering clears the mark and
 * signs the user out, so the next login is challenged for the new factor. A
 * held session the site stops holding is signed out the same way.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class MfaEnrollmentGate
{
    public const SESSION_KEY = 'mfa_enrollment_required';

    /** The global that requires enrollment of every staff sign-in. */
    public const FORCE_MFA_GLOBAL = 'force_mfa';

    /** The global that decides whether FORCE_MFA_GLOBAL also covers Google sign-ins. */
    public const FORCE_MFA_GOOGLE_SIGNIN_GLOBAL = 'force_mfa_google_signin';

    /**
     * The global naming the one Google Workspace domain whose sign-ins
     * FORCE_MFA_GOOGLE_SIGNIN_GLOBAL may exempt. With it empty, no Google
     * sign-in is exempt.
     */
    public const FORCE_MFA_GOOGLE_SIGNIN_DOMAIN_GLOBAL = 'force_mfa_google_signin_domain';

    /** The first factor the login verified, recorded by auth.inc.php. */
    public const SIGNED_IN_WITH_KEY = 'mfa_signed_in_with';

    /** The Workspace domain (the ID token's hd claim) of a Google sign-in, recorded by auth.inc.php. */
    public const GOOGLE_DOMAIN_KEY = 'mfa_google_signin_domain';

    /** Set from a login's first factor until main_screen.php decides whether to hold the user. */
    public const UNDECIDED_KEY = 'mfa_enrollment_undecided';

    /** The request attribute markSignedInNow() sets. */
    public const SIGNED_IN_NOW_ATTRIBUTE = 'mfa_signed_in_now';

    /** The page a held user is sent to, relative to the web root. */
    public const ENROLLMENT_PATH = '/interface/usergroup/mfa_totp.php?action=reg1';

    /**
     * Mark the sign-in unfinished, and end any hold left from an earlier one.
     * A login calls this before it writes the user to the session, so a
     * request that fails before main_screen.php decides on MFA leaves a
     * session that auth.inc.php and the in-EHR app launch refuse. hold() and
     * release() record the decision and remove the mark.
     */
    public static function awaitDecision(SessionInterface $session): void
    {
        $session->set(self::UNDECIDED_KEY, true);
        $session->remove(self::SESSION_KEY);
    }

    /**
     * Whether a sign-in stopped before main_screen.php decided on MFA. A
     * session from before this mark existed counts as decided.
     */
    public static function isUndecided(SessionInterface $session): bool
    {
        return $session->has(self::UNDECIDED_KEY);
    }

    /**
     * Record the first factor a login verified. Only the login itself may
     * call this: the hold trusts it, not anything a later request posts.
     *
     * A new sign-in also ends any hold left from an earlier one in the same
     * session: main_screen.php challenges a user who has a factor and holds
     * one who still has none.
     *
     * @param ?string $googleDomain the hd claim of the verified Google ID
     *        token; null for a password sign-in or a Google account outside
     *        any Workspace
     */
    public static function recordSignIn(
        SessionInterface $session,
        FirstFactor $firstFactor,
        ?string $googleDomain = null,
    ): void {
        $session->set(self::SIGNED_IN_WITH_KEY, $firstFactor->value);
        if ($firstFactor === FirstFactor::GoogleSignIn && $googleDomain !== null) {
            $session->set(self::GOOGLE_DOMAIN_KEY, $googleDomain);
        } else {
            $session->remove(self::GOOGLE_DOMAIN_KEY);
        }
        self::awaitDecision($session);
        PasswordChangeGate::holdNewSignIn($session);
    }

    /**
     * Mark the request in which the login verified a first factor. Only
     * auth.inc.php may call this, right after recordSignIn(). Request
     * attributes never come from the client, so a later request cannot claim
     * to be a sign-in by posting a field.
     */
    public static function markSignedInNow(Request $request): void
    {
        $request->attributes->set(self::SIGNED_IN_NOW_ATTRIBUTE, true);
    }

    /**
     * Whether this request verified a first factor. Only such a request may
     * start a hold; any other session that needs enrollment signs in again.
     */
    public static function signedInNow(Request $request): bool
    {
        return $request->attributes->get(self::SIGNED_IN_NOW_ATTRIBUTE) === true;
    }

    /**
     * Hold the user, keeping how they signed in: a user who signed in through
     * an identity provider may have no local password for enrollment to
     * confirm. A session with no recorded sign-in is held as a password sign-in.
     */
    public static function hold(SessionInterface $session): void
    {
        $session->set(self::SESSION_KEY, self::signedInWith($session)->value);
        $session->remove(self::UNDECIDED_KEY);
    }

    /**
     * Whether the site requires this session's user to enroll, by how they
     * signed in. A Google sign-in is exempt only when the site turned the
     * Google setting off and the account belongs to the Workspace domain the
     * site names. A site that has not saved the Google setting yet, as before
     * its upgrade runs, keeps holding Google sign-ins. An OIDC sign-in is never
     * exempt.
     */
    public static function enrollmentRequired(SessionInterface $session, OEGlobalsBag $globals): bool
    {
        if (!$globals->getBoolean(self::FORCE_MFA_GLOBAL)) {
            return false;
        }
        return match (self::signedInWith($session)) {
            FirstFactor::Password, FirstFactor::Oidc => true,
            FirstFactor::GoogleSignIn => $globals->getBoolean(self::FORCE_MFA_GOOGLE_SIGNIN_GLOBAL, true)
                || !self::fromExemptDomain($session, $globals),
        };
    }

    public static function release(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
        $session->remove(self::UNDECIDED_KEY);
    }

    /**
     * Whether the session is held. A held session never answered a second
     * factor, so it stays held whatever the site's policy is now: see
     * mustSignInAgain().
     */
    public static function isHeld(SessionInterface $session): bool
    {
        return self::heldAfter($session) instanceof FirstFactor;
    }

    /** How the held user signed in, or null when the user is not held. */
    public static function heldAfter(SessionInterface $session): ?FirstFactor
    {
        $value = $session->get(self::SESSION_KEY);
        return is_string($value) ? FirstFactor::tryFrom($value) : null;
    }

    /**
     * Where to send a session the enrollment gate signs out, read before the
     * session closes. A redirect to the login screen moves only the current
     * window; logout.php and authLoginScreen() also move a patient window's
     * opener, which may hold unsaved edits.
     */
    public static function signInAgainUrl(OEGlobalsBag $globals, SessionInterface $session): string
    {
        $siteId = $session->get('site_id');
        return $globals->getString('login_screen') . '?' . QueryString::build(['error' => '1', 'site' => is_string($siteId) ? $siteId : '']);
    }

    /**
     * Whether a held session must now sign out and sign in again, under the
     * site's current policy: the user has a second factor to answer, or the
     * site no longer requires this sign-in to enroll.
     *
     * @param \Closure(): bool $hasSecondFactor called only for a held session
     */
    public static function mustSignInAgain(
        SessionInterface $session,
        OEGlobalsBag $globals,
        \Closure $hasSecondFactor,
    ): bool {
        if (!self::isHeld($session)) {
            return false;
        }
        return !self::enrollmentRequired($session, $globals) || $hasSecondFactor();
    }

    /** Whether the Google sign-in came from the Workspace domain the site exempts. */
    private static function fromExemptDomain(SessionInterface $session, OEGlobalsBag $globals): bool
    {
        $exempt = strtolower(trim($globals->getString(self::FORCE_MFA_GOOGLE_SIGNIN_DOMAIN_GLOBAL)));
        $recorded = $session->get(self::GOOGLE_DOMAIN_KEY);
        return $exempt !== '' && is_string($recorded) && strtolower($recorded) === $exempt;
    }

    /** The first factor the login recorded; a session with none counts as a password sign-in. */
    private static function signedInWith(SessionInterface $session): FirstFactor
    {
        $recorded = $session->get(self::SIGNED_IN_WITH_KEY);
        $firstFactor = is_string($recorded) ? FirstFactor::tryFrom($recorded) : null;
        return $firstFactor ?? FirstFactor::Password;
    }
}
