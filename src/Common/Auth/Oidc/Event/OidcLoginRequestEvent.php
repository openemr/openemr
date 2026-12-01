<?php

/**
 * Dispatched in auth.inc.php before existing Google/password authentication.
 *
 * auth.inc.php dispatches it only for a POST carrying a non-empty
 * `oidc_id_token`. An OIDC module listener validates the token, resolves the
 * local user, and reports that user's ID. Core then loads the user and runs
 * the same account checks as every other sign-in path before starting the
 * session, so a listener only says who signed in, never what their session
 * holds. If no listener handles it, the login fails; it never falls through
 * to password or Google sign-in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class OidcLoginRequestEvent extends Event
{
    public const EVENT_NAME = 'oidc.login.request';

    private ?int $userId = null;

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
     * Called by the module listener after it validates the ID token and
     * resolves the local user it is linked to.
     *
     * @param positive-int $userId users.id of the local user.
     */
    public function setAuthenticatedUserId(int $userId): void
    {
        $this->userId = $userId;
    }

    public function isHandled(): bool
    {
        return $this->userId !== null;
    }

    /**
     * The local user a listener resolved, or null when no listener handled the event.
     */
    public function getUserId(): ?int
    {
        return $this->userId;
    }
}
