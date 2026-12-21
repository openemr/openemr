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
     * when the user is not held or the page opted in to the hold.
     */
    public static function redirectPath(
        SessionInterface $session,
        bool $forceMfa,
        bool $allowedDuringMfaEnrollment,
        bool $allowedDuringPasswordChange,
    ): ?string {
        if (!$allowedDuringMfaEnrollment && MfaEnrollmentGate::isHeld($session, $forceMfa)) {
            return MfaEnrollmentGate::ENROLLMENT_PATH;
        }
        if (!$allowedDuringPasswordChange && PasswordChangeGate::isHeld($session)) {
            return PasswordChangeGate::CHANGE_PATH;
        }
        return null;
    }
}
