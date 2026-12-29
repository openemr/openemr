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

use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Backed because PendingMfaLogin stores it in the session.
 */
enum FirstFactor: string
{
    case Password = 'password';
    case GoogleSignIn = 'google';
    case Oidc = 'oidc';

    /**
     * Whether an identity provider proved the first factor. Such a user may
     * have no local password to confirm.
     */
    public function isExternal(): bool
    {
        return match ($this) {
            self::Password => false,
            self::GoogleSignIn, self::Oidc => true,
        };
    }

    /**
     * The first factor a login submission carries: a request to
     * `?auth=login` from the login form, or null for any other request.
     */
    public static function ofLoginRequest(Request $request, OEGlobalsBag $globals): ?self
    {
        if (
            InputString::of($request->query, 'auth') !== 'login'
            || !$request->request->has('new_login_session_management')
        ) {
            return null;
        }
        return self::ofLoginPost($request->request, $globals);
    }

    /**
     * The first factor a login post carries, or null when it carries none.
     * An OIDC ID token wins over anything posted with it, so an OIDC sign-in
     * never falls back to another factor. A Google sign-in wins over a
     * password, as the login has always checked it first.
     *
     * @param InputBag<string> $post
     */
    public static function ofLoginPost(InputBag $post, OEGlobalsBag $globals): ?self
    {
        if (!in_array(InputString::of($post, OidcLoginRequestEvent::ID_TOKEN_FIELD), [null, ''], true)) {
            return self::Oidc;
        }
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
