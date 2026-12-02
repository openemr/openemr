<?php

/**
 * Validates the inline `jwks` value of an OAuth2 dynamic client registration request.
 *
 * RFC 7591 clients send `jwks` either as a JSON object or as a string holding
 * that object's JSON encoding. Both forms decode to the same key set. A key
 * set counts as signing material for the system-scope gate only when it has
 * at least one key, so an empty set is rejected rather than stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use JsonException;
use League\OAuth2\Server\Exception\OAuthServerException;

final class ClientRegistrationJwks
{
    /**
     * Decode and validate a registration request's `jwks` value.
     *
     * @param mixed $jwks the raw `jwks` member of the registration body
     * @return array<mixed> the key set, a JSON object with a non-empty `keys` list
     * @throws OAuthServerException invalid_client_metadata when the value is not a usable key set
     */
    public static function parse(mixed $jwks): array
    {
        if (is_string($jwks)) {
            try {
                $jwks = json_decode($jwks, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw self::invalid('jwks is not valid JSON');
            }
        }
        if (
            !is_array($jwks)
            || array_is_list($jwks)
            || !isset($jwks['keys'])
            || !is_array($jwks['keys'])
            || !array_is_list($jwks['keys'])
        ) {
            throw self::invalid('jwks must be a JSON object containing a keys array');
        }
        if ($jwks['keys'] === []) {
            throw self::invalid('jwks must contain at least one key');
        }
        foreach ($jwks['keys'] as $jwk) {
            if (
                !is_array($jwk)
                || array_is_list($jwk)
                || !isset($jwk['kty'])
                || !is_string($jwk['kty'])
                || $jwk['kty'] === ''
            ) {
                throw self::invalid('jwks contains an invalid JSON Web Key');
            }
        }
        return $jwks;
    }

    private static function invalid(string $message): OAuthServerException
    {
        return new OAuthServerException($message, 0, 'invalid_client_metadata');
    }
}
