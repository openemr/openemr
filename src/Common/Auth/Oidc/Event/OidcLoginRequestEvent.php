<?php

/**
 * Dispatched in auth.inc.php before existing Google/password authentication.
 *
 * auth.inc.php dispatches it only for a POST carrying a non-empty
 * `oidc_id_token`. An OIDC module listener validates the token, resolves the
 * local user, and marks the event as handled. If no listener handles it, the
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

use Symfony\Contracts\EventDispatcher\Event;

final class OidcLoginRequestEvent extends Event
{
    public const EVENT_NAME = 'oidc.login.request';

    private bool $handled = false;

    /** @var array<string, mixed> Authenticated user info (set by listener) */
    private array $userInfo = [];

    private string $username = '';

    private string $authGroup = '';

    private string $passwordHash = '';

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
     * Called by the module listener after successful OIDC authentication.
     *
     * @param string               $username     The local OpenEMR username.
     * @param string               $passwordHash The user's password hash (for session verification).
     * @param array<string, mixed> $userInfo     User record from the users table.
     * @param string               $authGroup    The user's auth/ACL group.
     */
    public function setAuthenticatedUser(
        string $username,
        string $passwordHash,
        array $userInfo,
        string $authGroup,
    ): void {
        $this->handled = true;
        $this->username = $username;
        $this->passwordHash = $passwordHash;
        $this->userInfo = $userInfo;
        $this->authGroup = $authGroup;
    }

    public function isHandled(): bool
    {
        return $this->handled;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserInfo(): array
    {
        return $this->userInfo;
    }

    public function getAuthGroup(): string
    {
        return $this->authGroup;
    }
}
