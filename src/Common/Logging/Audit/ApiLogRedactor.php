<?php

/**
 * Replaces transient OAuth2 field values with a stable placeholder before
 * they are written to the api_log table.
 *
 * Scoped to the two OAuth2 endpoints whose payloads carry high-churn
 * runtime values that are not useful in a long-lived audit row:
 * - /oauth2/*\/token (RFC 6749)
 * - /oauth2/*\/registration (RFC 7591 Dynamic Client Registration)
 *
 * The listed field values are replaced with "[REDACTED]" rather than
 * removed, so an audit reader can still see which fields were present.
 *
 * Every other /oauth2/ request body (login, MFA, introspection, logout,
 * consent) carries passwords, one-time codes, tokens, or client secrets
 * with no field policy here, so the whole body is replaced with the
 * sentinel. A token or registration body that looks like JSON but does
 * not decode is replaced whole too, because it cannot be redacted field
 * by field. The query string of an /oauth2/ URL is replaced with the
 * sentinel too. Non-OAuth2 endpoints pass through unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\Common\Utils\Json;

final class ApiLogRedactor
{
    public const SENTINEL = '[REDACTED]';

    /**
     * Fields whose values are replaced on the OAuth2 token endpoint request
     * body (both JSON and form-encoded forms are handled the same way).
     * Each one either is a credential or can be exchanged for a token.
     *
     * @var list<string>
     */
    private const TOKEN_REQUEST_FIELDS = [
        'client_assertion',
        'client_secret',
        'code',
        'code_verifier',
        'device_code',
        'password',
        'refresh_token',
    ];

    /**
     * Fields whose values are replaced on the OAuth2 token endpoint response.
     *
     * @var list<string>
     */
    private const TOKEN_RESPONSE_FIELDS = ['access_token', 'refresh_token', 'id_token'];

    /**
     * Fields whose values are replaced on the OAuth2 Dynamic Client
     * Registration endpoint, in both directions. The request body only
     * carries descriptive metadata (redirect_uris, scopes, client_name)
     * under normal use — the keys are present here as a defensive measure
     * against unusual client payloads that nest them inside echoed fields
     * such as jwks.keys[*].
     *
     * @var list<string>
     */
    private const REGISTRATION_FIELDS = ['client_secret', 'registration_access_token'];

    public function redactRequest(string $url, string $body): string
    {
        if ($body === '') {
            return '';
        }
        if (self::isTokenUrl($url)) {
            return self::redactKeys($body, self::TOKEN_REQUEST_FIELDS);
        }
        if (self::isRegistrationUrl($url)) {
            return self::redactKeys($body, self::REGISTRATION_FIELDS);
        }
        if (self::isOAuth2Url($url)) {
            return self::SENTINEL;
        }
        return $body;
    }

    public function redactResponse(string $url, string $body): string
    {
        if ($body === '') {
            return '';
        }
        if (self::isTokenUrl($url)) {
            return self::redactKeys($body, self::TOKEN_RESPONSE_FIELDS);
        }
        if (self::isRegistrationUrl($url)) {
            return self::redactKeys($body, self::REGISTRATION_FIELDS);
        }
        return $body;
    }

    /**
     * Replaces the query string of an /oauth2/ URL with SENTINEL. Other URLs
     * pass through unchanged.
     */
    public function redactUrl(string $url): string
    {
        if (!self::isOAuth2Url($url)) {
            return $url;
        }
        $parts = explode('?', $url, 2);
        if (count($parts) === 1 || $parts[1] === '') {
            return $url;
        }
        return $parts[0] . '?' . self::SENTINEL;
    }

    private static function isOAuth2Url(string $url): bool
    {
        return str_contains(self::stripQuery($url), '/oauth2/');
    }

    private static function isTokenUrl(string $url): bool
    {
        $path = rtrim(self::stripQuery($url), '/');
        return str_contains($path, '/oauth2/')
            && str_ends_with($path, '/token');
    }

    private static function isRegistrationUrl(string $url): bool
    {
        $path = rtrim(self::stripQuery($url), '/');
        return str_contains($path, '/oauth2/')
            && str_ends_with($path, '/registration');
    }

    private static function stripQuery(string $url): string
    {
        $queryStart = strpos($url, '?');
        return $queryStart === false ? $url : substr($url, 0, $queryStart);
    }

    /**
     * Replaces the value of every listed key with SENTINEL, recursing into
     * nested arrays. Handles both JSON object bodies and
     * application/x-www-form-urlencoded bodies — a token endpoint accepts
     * either per RFC 6749 and we may be asked to redact whichever shape
     * was actually sent. A body that opens like JSON but fails to decode or
     * re-encode comes back as SENTINEL, never as the original text: the
     * form parser below would not find its keys, so returning it would log
     * them in the clear.
     *
     * @param list<string> $keys
     */
    private static function redactKeys(string $body, array $keys): string
    {
        $trimmed = ltrim($body);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            try {
                $decoded = Json::decode($body);
            } catch (\JsonException) {
                return self::SENTINEL;
            }
            if (!is_array($decoded)) {
                return self::SENTINEL;
            }
            $redactedAny = false;
            $decoded = self::redactNested($decoded, $keys, $redactedAny);
            if (!$redactedAny) {
                return $body;
            }
            try {
                return Json::encode($decoded);
            } catch (\JsonException) {
                return self::SENTINEL;
            }
        }

        // parse_str is permissive — it will produce a non-empty array for any
        // non-empty string, including plain prose. Only re-encode via
        // http_build_query when we actually need to redact something, so that
        // bodies with no sensitive keys round-trip unchanged.
        parse_str($body, $parsed);
        $redactedAny = false;
        $parsed = self::redactNested($parsed, $keys, $redactedAny);
        return $redactedAny ? http_build_query($parsed) : $body;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $keys
     * @return array<array-key, mixed>
     */
    private static function redactNested(array $data, array $keys, bool &$redactedAny): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, $keys, true)) {
                $data[$key] = self::SENTINEL;
                $redactedAny = true;
            } elseif (is_array($value)) {
                $data[$key] = self::redactNested($value, $keys, $redactedAny);
            }
        }
        return $data;
    }
}
