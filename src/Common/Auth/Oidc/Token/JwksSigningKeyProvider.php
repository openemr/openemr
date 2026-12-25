<?php

/**
 * Fetches an OIDC provider's signing keys from its JWKS URI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Token;

use Lcobucci\JWT\Signer\Key\InMemory;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

final readonly class JwksSigningKeyProvider
{
    /**
     * @param ClientInterface $httpClient fetches the key set; pass an SSRF-safe client
     * @param CacheInterface $cache caches fetched key sets
     * @param ClaimStoreInterface $refreshClaims lets one worker refetch a cached key set that lacks a rotated-in kid
     */
    public function __construct(
        private ClientInterface $httpClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private ClaimStoreInterface $refreshClaims,
    ) {
    }

    /**
     * @param non-empty-string $kid
     * @param non-empty-string $alg
     * @throws JWKValidatorException when the key set can't be fetched or has no matching key
     */
    public function getSigningKey(string $jwksUri, string $kid, string $alg): InMemory
    {
        $keySet = new JsonWebKeySet(
            $this->httpClient,
            $jwksUri,
            null,
            $this->logger,
            $this->cache,
            refreshClaims: $this->refreshClaims,
        );

        return $keySet->getSigningKeyAsPem($kid, $alg);
    }
}
