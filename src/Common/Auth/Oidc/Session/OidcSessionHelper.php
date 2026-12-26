<?php

/**
 * Reads and writes the OIDC sign-in state kept in a user session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Session;

use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class OidcSessionHelper
{
    public const REFRESH_COOLDOWN_SECONDS = 30;

    private const KEY_AUTH_METHOD = 'oidc_auth_method';
    private const KEY_TOKEN_EXPIRY = 'oidc_token_expiry';
    private const KEY_ISSUER = 'oidc_issuer';
    private const KEY_AUDIENCE = 'oidc_audience';
    private const KEY_SUBJECT = 'oidc_subject';
    private const KEY_REVOCATION_KEY = 'oidc_jti';
    private const KEY_REPLACED_TOKENS = 'oidc_replaced_tokens';
    private const KEY_LAST_REFRESH = 'oidc_last_refresh';
    private const AUTH_METHOD_OIDC = 'oidc';

    public function __construct(
        private SessionInterface $session,
    ) {
    }

    /**
     * Marks the session as signed in with this token, and forgets any
     * earlier one. Every refresh must present a token for the same issuer,
     * audience and subject.
     *
     * @param non-empty-string $audience the client id the token was issued to
     */
    public function setTokenMetadata(ValidatedToken $token, string $audience): void
    {
        $this->clearTokenMetadata();
        $this->session->set(self::KEY_AUTH_METHOD, self::AUTH_METHOD_OIDC);
        $this->session->set(self::KEY_ISSUER, $token->identity->issuer);
        $this->session->set(self::KEY_AUDIENCE, $audience);
        $this->session->set(self::KEY_SUBJECT, $token->identity->externalId);
        $this->updateTokenExpiry($token);
    }

    /**
     * Moves the session onto a refreshed token for the same identity. Keeps
     * the replaced token's revocation key, so a later revocation of that
     * token, or one recorded while the refresh ran, still ends the session.
     */
    public function updateTokenExpiry(ValidatedToken $token): void
    {
        $replacedKey = $this->getRevocationKey();
        $replacedExpiry = $this->getTokenExpiry();
        if ($replacedKey !== null && $replacedExpiry !== null) {
            $this->session->set(self::KEY_REPLACED_TOKENS, [
                ...$this->replacedTokens(),
                ['key' => $replacedKey, 'expiry' => $replacedExpiry],
            ]);
        }
        $this->session->set(self::KEY_TOKEN_EXPIRY, $token->expiresAt->getTimestamp());
        $this->session->set(self::KEY_REVOCATION_KEY, $token->revocationKey);
    }

    /**
     * Drops the replaced tokens that have expired, whose revocation no longer
     * matters. Without this, the list and its lookups grow with every refresh.
     *
     * @param int $now Unix time
     */
    public function forgetExpiredReplacedTokens(int $now): void
    {
        $this->session->set(self::KEY_REPLACED_TOKENS, array_values(array_filter(
            $this->replacedTokens(),
            static fn (array $token): bool => $token['expiry'] > $now,
        )));
    }

    public function isOidcSession(): bool
    {
        return $this->session->get(self::KEY_AUTH_METHOD) === self::AUTH_METHOD_OIDC;
    }

    /**
     * @return ?int Unix time the session's token expires, or null outside an OIDC session
     */
    public function getTokenExpiry(): ?int
    {
        $expiry = $this->session->get(self::KEY_TOKEN_EXPIRY);
        return is_int($expiry) ? $expiry : null;
    }

    /**
     * @return ?non-empty-string
     */
    public function getIssuer(): ?string
    {
        return $this->nonEmptyString(self::KEY_ISSUER);
    }

    /**
     * @return ?non-empty-string
     */
    public function getAudience(): ?string
    {
        return $this->nonEmptyString(self::KEY_AUDIENCE);
    }

    /**
     * @return ?non-empty-string
     */
    public function getSubject(): ?string
    {
        return $this->nonEmptyString(self::KEY_SUBJECT);
    }

    /**
     * @return ?non-empty-string the revocation key of the token the session rests on
     */
    public function getRevocationKey(): ?string
    {
        return $this->nonEmptyString(self::KEY_REVOCATION_KEY);
    }

    /**
     * Whether the token the session rests on, or one that a refresh replaced,
     * was revoked.
     */
    public function isTokenRevoked(TokenRevocationCheckerInterface $checker): bool
    {
        foreach ([$this->getRevocationKey(), ...array_column($this->replacedTokens(), 'key')] as $key) {
            if ($key !== null && $checker->isRevoked($key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param int $now Unix time
     */
    public function isRefreshOnCooldown(int $now): bool
    {
        $lastRefresh = $this->session->get(self::KEY_LAST_REFRESH);
        return is_int($lastRefresh) && $now - $lastRefresh < self::REFRESH_COOLDOWN_SECONDS;
    }

    /**
     * Starts the cooldown. Call it for failed attempts too, so they are rate limited.
     *
     * @param int $now Unix time
     */
    public function recordRefresh(int $now): void
    {
        $this->session->set(self::KEY_LAST_REFRESH, $now);
    }

    public function clearTokenMetadata(): void
    {
        foreach (
            [
                self::KEY_AUTH_METHOD,
                self::KEY_TOKEN_EXPIRY,
                self::KEY_ISSUER,
                self::KEY_AUDIENCE,
                self::KEY_SUBJECT,
                self::KEY_REVOCATION_KEY,
                self::KEY_REPLACED_TOKENS,
                self::KEY_LAST_REFRESH,
            ] as $key
        ) {
            $this->session->remove($key);
        }
    }

    /**
     * @return list<array{key: non-empty-string, expiry: int}>
     */
    private function replacedTokens(): array
    {
        $stored = $this->session->get(self::KEY_REPLACED_TOKENS);
        $tokens = [];
        foreach (is_array($stored) ? $stored : [] as $token) {
            $key = is_array($token) ? ($token['key'] ?? null) : null;
            $expiry = is_array($token) ? ($token['expiry'] ?? null) : null;
            if (is_string($key) && $key !== '' && is_int($expiry)) {
                $tokens[] = ['key' => $key, 'expiry' => $expiry];
            }
        }
        return $tokens;
    }

    /**
     * @return ?non-empty-string
     */
    private function nonEmptyString(string $key): ?string
    {
        $value = $this->session->get($key);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
