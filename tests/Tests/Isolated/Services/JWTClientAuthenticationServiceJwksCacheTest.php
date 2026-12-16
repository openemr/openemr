<?php

/**
 * Isolated tests for when JWTClientAuthenticationService reuses a cached jwks_uri key set.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class JWTClientAuthenticationServiceJwksCacheTest extends TestCase
{
    private const CLIENT_ID = 'jwks-cache-test-client';
    private const AUDIENCE = 'https://openemr.example/oauth2/default/token';
    private const JWKS_URI = 'https://client.example/jwks.json';
    private const KID = 'current-key';
    private const NOW = '2026-06-01T12:00:00+00:00';

    private static RsaTestKeyPair $signingKey;

    private int $requestCount = 0;

    public static function setUpBeforeClass(): void
    {
        self::$signingKey = RsaTestKeyPair::generate();
    }

    public function testAssertionsWithAKidShareOneFetchThroughTheCache(): void
    {
        $service = $this->service(new Psr16Cache(new ArrayAdapter()));

        $service->validateJWTClientAssertion($this->request(self::KID), $this->client());
        $service->validateJWTClientAssertion($this->request(self::KID), $this->client());

        self::assertSame(1, $this->requestCount);
    }

    public function testAssertionsWithoutAKidFetchAFreshSetEveryTime(): void
    {
        // Nothing would refetch a cached set for a kid-less assertion, so a
        // rotated key would stay hidden until the entry expired.
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method($this->anything());
        $service = $this->service($cache);

        $service->validateJWTClientAssertion($this->request(null), $this->client());
        $service->validateJWTClientAssertion($this->request(null), $this->client());

        self::assertSame(2, $this->requestCount);
    }

    public function testACachedSetNeedsNoOutboundUrlCheck(): void
    {
        // The check resolves the client's host, so running it for a cached set
        // would let a DNS outage fail assertions the cached keys can verify.
        $validator = $this->createMock(SsrfSafeUrlValidator::class);
        $validator->expects($this->once())->method('validateAndPin')->willReturn(
            ['reason' => null, 'host' => 'client.example', 'port' => 443, 'scheme' => 'https', 'ips' => []],
        );
        $service = $this->service(new Psr16Cache(new ArrayAdapter()), $validator);

        $service->validateJWTClientAssertion($this->request(self::KID), $this->client());
        $service->validateJWTClientAssertion($this->request(self::KID), $this->client());

        self::assertSame(1, $this->requestCount);
    }

    public function testAnUnknownKidRefetchesOnlyWithTheInjectedClaim(): void
    {
        $claims = $this->createMock(ClaimStoreInterface::class);
        $claims->expects($this->once())->method('claim')->willReturn(false);
        $cache = new Psr16Cache(new ArrayAdapter());
        $this->service($cache)->validateJWTClientAssertion($this->request(self::KID), $this->client());
        $service = $this->service($cache, claims: $claims);

        $this->expectException(OAuthServerException::class);
        try {
            $service->validateJWTClientAssertion($this->request('unknown-kid'), $this->client());
        } finally {
            self::assertSame(1, $this->requestCount, 'The refused claim allows no refetch');
        }
    }

    private function service(
        CacheInterface $cache,
        ?SsrfSafeUrlValidator $validator = null,
        ?ClaimStoreInterface $claims = null,
    ): JWTClientAuthenticationService {
        $jwtRepository = $this->createStub(JWTRepository::class);
        // Every assertion carries a fresh jti, so recording it always succeeds.
        $jwtRepository->method('saveJwtHistory')->willReturn(true);

        $service = new JWTClientAuthenticationService(
            self::AUDIENCE,
            $this->createStub(ClientRepositoryInterface::class),
            $jwtRepository,
            new FrozenClock(new DateTimeImmutable(self::NOW)),
            new NullLogger(),
            jwksCache: $cache,
            jwksRefreshClaims: $claims,
        );

        // No resolved addresses, so the service fetches through the client set below.
        if (!$validator instanceof SsrfSafeUrlValidator) {
            $validator = $this->createStub(SsrfSafeUrlValidator::class);
            $validator->method('validateAndPin')->willReturn(
                ['reason' => null, 'host' => 'client.example', 'port' => 443, 'scheme' => 'https', 'ips' => []],
            );
        }
        $service->setJwksUriValidator($validator);

        $jwks = Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => self::KID, 'n' => self::$signingKey->modulus, 'e' => self::$signingKey->exponent],
        ]]);
        $httpClient = $this->createStub(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturnCallback(function () use ($jwks): ResponseInterface {
            $this->requestCount++;
            return new Response(200, [], $jwks);
        });
        $service->setHttpClient($httpClient);

        return $service;
    }

    private function client(): ClientEntity
    {
        $client = new ClientEntity();
        $client->setIdentifier(self::CLIENT_ID);
        $client->setIsConfidential(true);
        $client->setIsEnabled(true);
        $client->setJwksUri(self::JWKS_URI);
        return $client;
    }

    private function request(?string $kid): ServerRequestInterface
    {
        $configuration = Configuration::forAsymmetricSigner(
            new Sha384(),
            InMemory::plainText(self::$signingKey->privateKeyPem),
            InMemory::plainText(self::$signingKey->publicKeyPem),
        );
        $now = new DateTimeImmutable(self::NOW);
        $builder = $configuration->builder()
            ->issuedBy(self::CLIENT_ID)
            ->relatedTo(self::CLIENT_ID)
            ->permittedFor(self::AUDIENCE)
            ->identifiedBy('jti-' . bin2hex(random_bytes(8)))
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+60 seconds'));
        if ($kid !== null) {
            $builder = $builder->withHeader('kid', $kid);
        }
        $assertion = $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'client_assertion_type' => CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE,
            'client_assertion' => $assertion,
        ]);
        return $request;
    }
}
