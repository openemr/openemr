<?php

/**
 * Dispatched in auth.inc.php before existing Google/password authentication.
 *
 * auth.inc.php dispatches it only for a POST carrying a non-empty
 * `oidc_id_token`. An OIDC module listener validates the token, finds the
 * local user linked to its issuer and subject, and reports that link. Core
 * then loads the user and runs the same account checks as every other
 * sign-in path before starting the session, so a listener only says who
 * signed in, never what their session holds. If no listener handles it, the
 * login fails; it never falls through to password or Google sign-in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Event;

use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use Symfony\Contracts\EventDispatcher\Event;

final class OidcLoginRequestEvent extends Event
{
    public const EVENT_NAME = 'oidc.login.request';

    private ?ExternalIdentityMapping $identity = null;

    /**
     * @param array<mixed> $postData The login form's POST body, unparsed.
     * @param array<mixed> $getData  The request's query parameters, unparsed.
     */
    public function __construct(
        private readonly array $postData,
        private readonly array $getData = [],
    ) {
    }

    /**
     * @return array<mixed>
     */
    public function getPostData(): array
    {
        return $this->postData;
    }

    /**
     * @return array<mixed>
     */
    public function getGetData(): array
    {
        return $this->getData;
    }

    /**
     * Null when the parameter is missing or is not a string (for example `name[]=x`).
     */
    public function getPostParam(string $key): ?string
    {
        $value = $this->postData[$key] ?? null;
        return is_string($value) ? $value : null;
    }


    /**
     * Called by the module listener after it validates the ID token and finds
     * the local user the token's issuer and subject are linked to.
     *
     * The listener reports the whole link, not just the user ID, so that core
     * knows which provider vouched for the sign-in. Core records it in the
     * audit log, and a future authorization check can decide on it.
     */
    public function setAuthenticatedIdentity(ExternalIdentityMapping $identity): void
    {
        $this->identity = $identity;
    }

    public function isHandled(): bool
    {
        return $this->identity instanceof ExternalIdentityMapping;
    }

    /**
     * The identity link a listener reported, or null when no listener handled the event.
     */
    public function getAuthenticatedIdentity(): ?ExternalIdentityMapping
    {
        return $this->identity;
    }
}
