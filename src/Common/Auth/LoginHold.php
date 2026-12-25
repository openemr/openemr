<?php

/**
 * Where auth.inc.php sends a request from a user held at sign-in: at MFA
 * enrollment (MfaEnrollmentGate) or at a required password change
 * (PasswordChangeGate). A page reachable while held opts in before it
 * includes globals.php, with $allowedDuringMfaEnrollment or
 * $allowedDuringPasswordChange.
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

final class LoginHold
{
    /**
     * The path, relative to the web root, to send this request to, or null
     * when the user is not held or the page opted in to the hold. An
     * enrollment hold applies whatever the site's MFA policy is now: the
     * enrollment page signs out a session the site no longer holds.
     */
    public static function redirectPath(
        SessionInterface $session,
        bool $allowedDuringMfaEnrollment,
        bool $allowedDuringPasswordChange,
    ): ?string {
        if (MfaEnrollmentGate::isHeld($session)) {
            // Enrollment comes first. A page that serves it stays reachable even
            // when a password change is also pending, or the two holds would
            // redirect to each other.
            return $allowedDuringMfaEnrollment ? null : MfaEnrollmentGate::ENROLLMENT_PATH;
        }
        if (!$allowedDuringPasswordChange && PasswordChangeGate::isHeld($session)) {
            return PasswordChangeGate::CHANGE_PATH;
        }
        return null;
    }
}
