<?php

/**
 * Reads the signed-in user's id from the session as an int.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use Composer\Pcre\Preg;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class SignedInUser
{
    /** The session's authUserID, or null when it holds no positive integer id. */
    public static function id(SessionInterface $session): ?int
    {
        $id = $session->get('authUserID');
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }
        // The exact digit match leaves the conversion nothing to coerce.
        return is_string($id) && Preg::isMatch('/^[1-9][0-9]{0,17}$/', $id) ? (int) $id : null;
    }
}
