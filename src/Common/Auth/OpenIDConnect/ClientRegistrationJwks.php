<?php

/**
 * Validates the inline `jwks` value of an OAuth2 dynamic client registration request.
 *
 * RFC 7591 clients send `jwks` either as a JSON object or as a string holding
 * that object's JSON encoding. Both forms decode to the same key set. A set
 * with no keys can never verify a client assertion, so parse() rejects it
 * before registration can store it.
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
use OpenEMR\Common\Utils\Json;

final class ClientRegistrationJwks
{
    /**
     * @param mixed $jwks the raw `jwks` member of the registration body
     * @return array<mixed> the key set: a JSON object with a non-empty `keys` list
     * @throws OAuthServerException invalid_client_metadata when the value is not a usable key set
     */
    public static function parse(mixed $jwks): array
    {
        if (is_string($jwks)) {
            try {
                $jwks = Json::decode($jwks);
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
