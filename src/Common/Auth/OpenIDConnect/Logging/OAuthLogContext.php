<?php

/**
 * Redacted log context for the OAuth2 / SMART authorization flow.
 *
 * Debug lines in the authorization and token endpoints used to dump the
 * whole session, the raw /authorize query string, and the parsed client
 * assertion. Those carry the CSRF state, OIDC nonce, SMART launch token,
 * PKCE challenge, the user's claims, and attacker-supplied JWT content.
 * The builders here keep the operational signal (which keys arrived,
 * which slots were filled, which client asked) and drop the values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Logging;

use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class OAuthLogContext
{
    /** Session slots the OAuth flow fills. Logged as presence flags, never by value. */
    private const SESSION_FLAG_KEYS = [
        'csrf',
        'nonce',
        'launch',
        'redirect_uri',
        'scopes',
        'authRequestSerial',
        'user_id',
        'claims',
    ];

    /** /authorize parameters that are public by design and safe to log by value. */
    private const QUERY_VALUE_KEYS = [
        'client_id',
        'response_type',
        'scope',
        'code_challenge_method',
    ];

    /** /authorize parameters that bind or replay the request. Logged as presence flags only. */
    private const QUERY_FLAG_KEYS = [
        'state',
        'nonce',
        'code_challenge',
        'launch',
        'redirect_uri',
        'id_token_hint',
    ];

    /** Longest sanitized scalar kept; well above any real kid, alg or jti. */
    private const MAX_SCALAR_LEN = 64;

    /** Bytes a sanitized scalar keeps; every other byte becomes `_`. */
    private const SAFE_SCALAR_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-';

    /** Most key names kept from a request-supplied key list. */
    private const MAX_KEY_LIST_LEN = 50;

    private function __construct()
    {
    }

    /**
     * Session key names, the client id, and a has_* flag per OAuth slot.
     *
     * @return array<string, list<string>|string|bool|null>
     */
    public static function forSession(SessionInterface $session): array
    {
        $all = $session->all();
        $clientId = $session->get('client_id');

        $context = [
            'session_keys' => array_keys($all),
            'client_id' => is_string($clientId) ? $clientId : null,
        ];
        foreach (self::SESSION_FLAG_KEYS as $key) {
            $context['has_' . $key] = self::hasNonEmptyValue($all, $key);
        }

        return $context;
    }

    /**
     * Query key names, the public OAuth parameters by value, and a has_* flag per sensitive parameter.
     *
     * @param array<array-key, mixed> $queryParams
     * @return array<string, list<string>|string|bool|null>
     */
    public static function forAuthorizeQueryParams(array $queryParams): array
    {
        $context = ['query_keys' => self::sanitizeKeyList(array_keys($queryParams))];
        foreach (self::QUERY_VALUE_KEYS as $key) {
            $value = $queryParams[$key] ?? null;
            $context[$key] = is_string($value) ? $value : null;
        }
        foreach (self::QUERY_FLAG_KEYS as $key) {
            $context['has_' . $key] = self::hasNonEmptyValue($queryParams, $key);
        }

        return $context;
    }

    /**
     * Fingerprint of a client assertion JWT. The token is attacker-supplied, so only
     * kid, alg and jti survive, sanitized and capped, plus the claim and header names.
     *
     * @return array{
     *     client_id: string,
     *     kid: string,
     *     alg: string,
     *     jti: string,
     *     claim_keys: list<string>,
     *     header_keys: list<string>,
     * }
     */
    public static function forJwtAssertion(UnencryptedToken $token, string $clientId): array
    {
        return [
            'client_id' => $clientId,
            'kid' => self::sanitizeScalar($token->headers()->get('kid')),
            'alg' => self::sanitizeScalar($token->headers()->get('alg')),
            'jti' => self::sanitizeScalar($token->claims()->get('jti')),
            'claim_keys' => self::sanitizeKeyList(array_keys($token->claims()->all())),
            'header_keys' => self::sanitizeKeyList(array_keys($token->headers()->all())),
        ];
    }

    /**
     * Reads a missing key, null, '', '0', 0, false or [] as "not populated",
     * matching the empty() guards the OAuth flow applies to these slots.
     *
     * @param array<array-key, mixed> $haystack
     */
    private static function hasNonEmptyValue(array $haystack, string $key): bool
    {
        $value = $haystack[$key] ?? null;
        return $value !== null
            && $value !== ''
            && $value !== '0'
            && $value !== false
            && $value !== 0
            && $value !== [];
    }

    /**
     * Returns '' for anything but a non-empty string; otherwise caps the length and
     * replaces bytes outside [A-Za-z0-9._-] so the value cannot forge log lines.
     */
    private static function sanitizeScalar(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }
        $sanitized = '';
        foreach (str_split(substr($value, 0, self::MAX_SCALAR_LEN)) as $byte) {
            $sanitized .= str_contains(self::SAFE_SCALAR_BYTES, $byte) ? $byte : '_';
        }
        return $sanitized;
    }

    /**
     * @param list<int|string> $keys
     * @return list<string>
     */
    private static function sanitizeKeyList(array $keys): array
    {
        $sanitized = [];
        foreach (array_slice($keys, 0, self::MAX_KEY_LIST_LEN) as $key) {
            $sanitized[] = self::sanitizeScalar((string) $key);
        }
        return $sanitized;
    }
}
