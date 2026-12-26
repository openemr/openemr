<?php

/**
 * How a web login proved its first factor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Backed because PendingMfaLogin stores it in the session.
 */
enum FirstFactor: string
{
    case Password = 'password';
    case GoogleSignIn = 'google';

    /**
     * The first factor a login post carries, or null when it carries none.
     * A Google sign-in wins over a password posted with it, as the login has
     * always checked it first.
     *
     * @param InputBag<string> $post
     */
    public static function ofLoginPost(InputBag $post, OEGlobalsBag $globals): ?self
    {
        if (
            $globals->getBoolean('google_signin_enabled')
            && $globals->getString('google_signin_client_id') !== ''
            && !in_array(InputString::of($post, 'used_google_signin'), [null, '', '0'], true)
            && !in_array(InputString::of($post, 'google_signin_token'), [null, ''], true)
        ) {
            return self::GoogleSignIn;
        }
        if (InputString::of($post, 'authUser') !== null && InputString::of($post, 'clearPass') !== null) {
            return self::Password;
        }
        return null;
    }
}
