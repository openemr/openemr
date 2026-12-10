<?php

/**
 * The fields of an OIDC provider's discovery document that token validation needs.
 *
 * @see https://openid.net/specs/openid-connect-discovery-1_0.html#ProviderMetadata
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Discovery;

final readonly class OidcProviderMetadata
{
    /**
     * @param non-empty-string $issuer
     * @param non-empty-string $jwksUri
     */
    public function __construct(
        public string $issuer,
        public string $jwksUri,
    ) {
    }

    /**
     * @param array<mixed> $document the decoded discovery document
     * @throws OidcDiscoveryException when issuer or jwks_uri is missing or not a non-empty string
     */
    public static function fromDiscoveryDocument(array $document): self
    {
        $issuer = self::nonEmptyString($document, 'issuer');
        $jwksUri = self::nonEmptyString($document, 'jwks_uri');
        if ($issuer === null || $jwksUri === null) {
            $missing = array_keys(array_filter(
                ['issuer' => $issuer, 'jwks_uri' => $jwksUri],
                static fn(?string $value): bool => $value === null,
            ));
            throw new OidcDiscoveryException(
                'Discovery document missing required fields: ' . implode(', ', $missing),
            );
        }

        return new self($issuer, $jwksUri);
    }

    /**
     * @param array<mixed> $document
     * @return non-empty-string|null
     */
    private static function nonEmptyString(array $document, string $key): ?string
    {
        $value = $document[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
