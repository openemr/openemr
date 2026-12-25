<?php

/**
 * Dispatched by the login for a post that carries an OIDC ID token. Only
 * interface/main/main_screen.php?auth=login handles such a post.
 *
 * A module listener validates the token, finds the local user linked to its
 * issuer and subject, and reports both. Core then runs the account checks
 * every external sign-in applies before it starts the session, so a
 * listener says who signed in, never what the session holds. When no
 * listener reports a user, the login fails: an OIDC post never falls back
 * to a password or Google sign-in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Event;

use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

final class OidcLoginRequestEvent extends Event
{
    public const EVENT_NAME = 'oidc.login.request';

    /** The login form field that carries the ID token. */
    public const ID_TOKEN_FIELD = 'oidc_id_token';

    /** The login form field that carries the CSRF token for CSRF_SUBJECT. */
    public const CSRF_TOKEN_FIELD = 'oidc_csrf_token';

    /** The CsrfUtils subject a module signs its login form's CSRF token with. */
    public const CSRF_SUBJECT = 'oidc_login';

    private ?ExternalIdentityMapping $identity = null;

    private ?ValidatedToken $token = null;

    /** @var ?non-empty-string */
    private ?string $audience = null;

    /**
     * @param non-empty-string $idToken the posted ID token, not yet validated
     */
    public function __construct(
        public readonly string $idToken,
        public readonly Request $request,
    ) {
    }

    /**
     * Report the sign-in, once the token is valid and linked to a local user.
     *
     * @param non-empty-string $audience the client id the token was issued to
     * @throws \DomainException when the link names another identity than the token
     */
    public function authenticate(ExternalIdentityMapping $identity, ValidatedToken $token, string $audience): void
    {
        if (
            $identity->issuer !== $token->identity->issuer
            || $identity->externalId !== $token->identity->externalId
        ) {
            throw new \DomainException('The identity link does not belong to the token');
        }
        $this->identity = $identity;
        $this->token = $token;
        $this->audience = $audience;
        $this->stopPropagation();
    }

    /** The reported identity link, or null when no listener reported one. */
    public function getIdentity(): ?ExternalIdentityMapping
    {
        return $this->identity;
    }

    public function getToken(): ?ValidatedToken
    {
        return $this->token;
    }

    /**
     * @return ?non-empty-string
     */
    public function getAudience(): ?string
    {
        return $this->audience;
    }
}
