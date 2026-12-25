<?php

/**
 * Builds signed JWT client assertions for OAuth2 client authentication.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025-2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tools\OAuth2;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Utils\Json;

class ClientCredentialsAssertionGenerator
{
    /**
     * @param non-empty-string $oauthTokenUrl
     * @param non-empty-string $clientId
     * @param ?non-empty-string $kid The JWK kid to put in the JWT header, so the server can pick the key; omitted when null.
     * @return non-empty-string
     */
    public static function generateAssertion(
        Key $privateKey,
        Key $publicKey,
        string $oauthTokenUrl,
        string $clientId,
        ?string $kid = null,
    ): string {
        $configuration = Configuration::forAsymmetricSigner(
        // You may use RSA or ECDSA and all their variations (256, 384, and 512)
            new Sha384(),
            $privateKey,
            $publicKey
            // You may also override the JOSE encoder/decoder if needed by providing extra arguments here
        );

        $jti = ServiceContainer::getUuidFactory()->uuid4()->toString();

        $now   = new \DateTimeImmutable();
        $builder = $configuration->builder()
            // Configures the issuer (iss claim)
            ->issuedBy($clientId)
            // Configures the audience (aud claim)
            ->permittedFor($oauthTokenUrl)
            // Configures the id (jti claim)
            ->identifiedBy($jti)
            // Configures the time that the token was issue (iat claim)
            ->issuedAt($now)
            // Configures the time that the token can be used (nbf claim)
            ->canOnlyBeUsedAfter($now)
            // Configures the expiration time of the token (exp claim)
            ->expiresAt($now->modify('+60 seconds'))
            ->relatedTo($clientId);
        if ($kid !== null) {
            $builder = $builder->withHeader('kid', $kid);
        }

        // The string representation of the token is a JWT string
        return $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();
    }

    /**
     * Read the kid of the first key in a JWKS document.
     *
     * @return non-empty-string
     * @throws \JsonException When the document is not valid JSON.
     * @throws \InvalidArgumentException When the first key has no non-empty string kid.
     */
    public static function firstKid(string $jwksJson): string
    {
        $jwks = Json::decode($jwksJson);
        $keys = is_array($jwks) ? ($jwks['keys'] ?? null) : null;
        $first = is_array($keys) ? ($keys[0] ?? null) : null;
        $kid = is_array($first) ? ($first['kid'] ?? null) : null;
        if (!is_string($kid) || $kid === '') {
            throw new \InvalidArgumentException('The first key in the JWKS has no kid');
        }
        return $kid;
    }
}
