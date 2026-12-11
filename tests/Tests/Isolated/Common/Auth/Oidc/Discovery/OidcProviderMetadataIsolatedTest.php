<?php

/**
 * Isolated tests for OidcProviderMetadata::fromDiscoveryDocument().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Discovery;

use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryException;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcProviderMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OidcProviderMetadataIsolatedTest extends TestCase
{
    public function testParsesIssuerAndJwksUri(): void
    {
        // Firebase and Google Cloud Identity Platform publish no authorization endpoint.
        $metadata = OidcProviderMetadata::fromDiscoveryDocument([
            'issuer' => 'https://securetoken.google.com/project',
            'jwks_uri' => 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com',
            'id_token_signing_alg_values_supported' => ['RS256'],
        ]);

        $this->assertSame('https://securetoken.google.com/project', $metadata->issuer);
        $this->assertSame(
            'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com',
            $metadata->jwksUri,
        );
    }

    /**
     * @return array<string, array{array<mixed>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidDocumentProvider(): array
    {
        return [
            'empty document' => [[], 'issuer, jwks_uri'],
            'list' => [['https://issuer.example.com'], 'issuer, jwks_uri'],
            'missing jwks_uri' => [['issuer' => 'https://issuer.example.com'], 'jwks_uri'],
            'empty issuer' => [['issuer' => '', 'jwks_uri' => 'https://issuer.example.com/jwks'], 'issuer'],
            'non-string issuer' => [
                ['issuer' => ['https://issuer.example.com'], 'jwks_uri' => 'https://issuer.example.com/jwks'],
                'issuer',
            ],
            'non-string jwks_uri' => [['issuer' => 'https://issuer.example.com', 'jwks_uri' => 42], 'jwks_uri'],
        ];
    }

    /**
     * @param array<mixed> $document
     */
    #[DataProvider('invalidDocumentProvider')]
    public function testRejectsAMissingOrInvalidRequiredField(array $document, string $missing): void
    {
        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('Discovery document missing required fields: ' . $missing);

        OidcProviderMetadata::fromDiscoveryDocument($document);
    }
}
