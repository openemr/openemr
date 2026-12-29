<?php

/**
 * CustomClientCredentialsGrantTest.php
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Common\Auth\OpenIDConnect\Grant;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\AccessTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;

final class CustomClientCredentialsGrantTest extends TestCase
{
    const OAUTH_INVALID_CLIENT_MESSAGE = 'Client authentication failed';
    const TEST_CLIENT_ID = 'gCz3kd1r322a8yffyNgVj-nglCBRU4yVwRsXq9ScEvo';
    const ISSUER = 'http://example.com';
    const AUDIENCE = 'http://example.com/oauth2/token';

    private string $systemUserUuid;

    protected function setUp(): void
    {
        $this->systemUserUuid = Uuid::uuid4()->toString();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users (username, uuid, user_token_version) VALUES (?, ?, ?)',
            ['systemuser', UuidRegistry::uuidToBytes($this->systemUserUuid), 0]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM users WHERE username = ?',
            ['systemuser']
        );
        UserTokenVersionGuard::clearCapture($this->systemUserUuid);
    }

    /**
     * Tests that we can get a valid response for the client credentials grant using the json web key set inside the
     * client entity (when they choose not to use a jwks_uri)
     *
     * @throws \Exception
     */
    public function testValidResponseForClientWithRegisteredJwks(): void
    {
        $clientEntity = $this->getClientEntityForTest();
        $jwt = $this->createJWTForKeys(self::TEST_CLIENT_ID, self::AUDIENCE);
        $clientEntity->setJwks($this->loadJSONFile("jwk-public-valid.json"));
        // setup our fake access token & our repo
        $accessToken = new AccessTokenEntity();



        $ttl = new \DateInterval('PT300S');
        $clientRepository = $this->getMockClientRepository($clientEntity);
        $grant = new CustomClientCredentialsGrant($this->createMock(SessionInterface::class));
        $grant->setUserService($this->getMockUserService());
        $grant->setPrivateKey($this->createMock(CryptKey::class));
        $grant->setClientRepository($clientRepository);
        $grant->setAccessTokenRepository($this->getMockAccessTokenRepository($accessToken));
        $grant->setScopeRepository($this->getMockScopeRepository());
        $jwtAuthservice = $this->createJwtAuthService($clientRepository);
        $grant->setJWTAuthenticationService($jwtAuthservice);
        $response = $this->createMock(ResponseTypeInterface::class);

        // make sure we assert that our setAccessToken will be called as this is the final step where we know
        // the system will work fine
        $response->expects($this->once())
            ->method('setAccessToken')
            ->willReturn($accessToken);

        $grant->respondToAccessTokenRequest(
            $this->getMockServerRequestForJWT($jwt),
            $response,
            $ttl
        );
    }

    /**
     * Test that we can get a valid response for a Client Credentials Grant when using a URI for the json web key set
     * to be retrieved from.
     *
     * @throws \Exception
     */
    public function testValidResponseForClientWithJwksUri(): void
    {
        $clientEntity = $this->getClientEntityForTest();
        $jwt = $this->createJWTForKeys(self::TEST_CLIENT_ID, self::AUDIENCE);

        $jwks = $this->loadJSONFile("jwk-public-valid.json");
        $jwkUri = 'https://localhost:9000/some-jwk-uri';
        $clientEntity->setJwksUri($jwkUri);
        // the custom grant will make an external call to the jwkUri which we expect
        // we mock the call and have it return the jwk set here.

        // need to make sure requests to our JWK set returns a valid JWK array
        $mockHttp = new MockHandler([
            new Response(200, [], $jwks)
        ]);
        $httpClient = new Client(['handler' => HandlerStack::create($mockHttp)]);


        // setup our fake access token & our repo
        $accessToken = new AccessTokenEntity();

        $ttl = new \DateInterval('PT300S');
        $clientRepository = $this->getMockClientRepository($clientEntity);
        $grant = new CustomClientCredentialsGrant($this->createMock(SessionInterface::class));
        $grant->setUserService($this->getMockUserService());
        $grant->setPrivateKey($this->createMock(CryptKey::class));
        $grant->setClientRepository($clientRepository);
        $grant->setAccessTokenRepository($this->getMockAccessTokenRepository($accessToken));
        $grant->setScopeRepository($this->getMockScopeRepository());
        $jwtAuthservice = $this->createJwtAuthService($clientRepository, $httpClient);
        // The read-path outbound-URL validator rejects the mock localhost jwks_uri used in this test.
        // Inject a no-op validator so the unit test can exercise the JWT flow without needing
        // a publicly-resolvable URL; the write-path validator (exercised elsewhere) is what
        // enforces the outbound-URL check against real client registrations.
        $permissiveValidator = $this->createMock(SsrfSafeUrlValidator::class);
        $permissiveValidator->method('validate')->willReturn(null);
        // JWTClientAuthenticationService reads pin data (host/port/ips) from
        // validateAndPin to decide whether to swap in a pinned Guzzle client
        // for the JWKS fetch. Empty `ips` keeps the injected mock http client
        // path — the test asserts the JWT flow, not the pinning transport.
        $permissiveValidator->method('validateAndPin')->willReturn([
            'reason' => null,
            'host' => 'localhost',
            'port' => 9000,
            'scheme' => 'https',
            'ips' => [],
        ]);
        $jwtAuthservice->setJwksUriValidator($permissiveValidator);
        $grant->setJWTAuthenticationService($jwtAuthservice);

        $response = $this->createMock(ResponseTypeInterface::class);

        // make sure we assert that our setAccessToken will be called as this is the final step where we know
        // the system will work fine
        $response->expects($this->once())
            ->method('setAccessToken')
            ->willReturn($accessToken);

        $grant->respondToAccessTokenRequest(
            $this->getMockServerRequestForJWT($jwt),
            $response,
            $ttl
        );
    }

    /**
     * Test that we can get a valid response for a Client Credentials Grant when using a URI for the json web key set
     * to be retrieved from.
     *
     * @throws \Exception
     */
    public function testInvalidResponseForClientWithJwksUri(): void
    {
        $clientEntity = $this->getClientEntityForTest();
        $jwt = $this->createJWTForKeys('not_an_issuer', self::AUDIENCE);
        $clientEntity->setJwks($this->loadJSONFile("jwk-public-valid.json"));
        // setup our fake access token & our repo
        $accessToken = new AccessTokenEntity();

        $ttl = new \DateInterval('PT300S');
        $clientRepository = $this->getMockClientRepository($clientEntity);
        $grant = new CustomClientCredentialsGrant($this->createMock(SessionInterface::class));
        $grant->setUserService($this->getMockUserService());
        $grant->setPrivateKey($this->createMock(CryptKey::class));
        $grant->setClientRepository($clientRepository);
        $grant->setAccessTokenRepository($this->getMockAccessTokenRepository($accessToken));
        $grant->setScopeRepository($this->getMockScopeRepository());
        $grant->setJWTAuthenticationService($this->createJwtAuthService($clientRepository));
        $response = $this->createMock(ResponseTypeInterface::class);

        // if the issuer is invalid than we get a client authentication failed message
        $this->expectException(OAuthServerException::class);
        $this->expectExceptionMessage('The request is missing a required parameter, includes an invalid parameter value, includes a parameter more than once, or is otherwise malformed.');

        $grant->respondToAccessTokenRequest($this->getMockServerRequestForJWT($jwt), $response, $ttl);
    }

    /**
     * Tests and makes sure the lobocci library for creating a Jwt works which is what we need in our other tests.
     *
     * @throws \Exception
     */
    public function testCreateJwtForKeys(): void
    {

        $configuration = Configuration::forAsymmetricSigner(
        // You may use RSA or ECDSA and all their variations (256, 384, and 512)
            new Sha384(),
            InMemory::file(__DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-private.key'),
            InMemory::file(__DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-public.pem')
            // You may also override the JOSE encoder/decoder if needed by providing extra arguments here
        );

        $now   = new \DateTimeImmutable();
        $token = $configuration->builder()
            // Configures the issuer (iss claim)
            ->issuedBy(self::ISSUER)
            // Configures the audience (aud claim)
            ->permittedFor(self::AUDIENCE)
            // Configures the id (jti claim)
            ->identifiedBy('4f1g23a12aa')
            // Configures the time that the token was issue (iat claim)
            ->issuedAt($now)
            // Configures the time that the token can be used (nbf claim)
            ->canOnlyBeUsedAfter($now)
            // Configures the expiration time of the token (exp claim)
            ->expiresAt($now->modify('+60 seconds'))
            // Configures a new claim, called "uid"
            ->withClaim('uid', 1)
            // Configures a new header, called "foo"
            ->withHeader('foo', 'bar')
            // Builds a new token
            ->getToken($configuration->signer(), $configuration->signingKey());
        $jwt = $token->toString(); // The string representation of the object is a JWT string
        $this->assertNotEmpty($jwt, "Token failed to create");
    }

    private function getMockScopeRepository(): \PHPUnit\Framework\MockObject\MockObject
    {
        $repo = $this->createMock(ScopeRepositoryInterface::class);
        $repo->method('finalizeScopes')
            ->willReturn([]); // array of our finalized scopes which can be empty for now.
        return $repo;
    }

    public function getMockJwtRepository(): JWTRepository&MockObject
    {
        $repo = $this->createMock(JWTRepository::class);
        $repo->method('saveJwtHistory')->willReturn(true);
        return $repo;
    }

    private function createJwtAuthService(
        ClientRepositoryInterface $clientRepository,
        ?ClientInterface $httpClient = null,
    ): JWTClientAuthenticationService {
        return new JWTClientAuthenticationService(
            self::AUDIENCE,
            $clientRepository,
            $this->getMockJwtRepository(),
            new FrozenClock(new \DateTimeImmutable()),
            new NullLogger(),
            $httpClient,
        );
    }

    private function getMockServerRequestForJWT(string $jwt): \PHPUnit\Framework\MockObject\MockObject
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')
            ->willReturn([
                'client_assertion_type' => CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE
                ,'client_assertion' => $jwt
                ,'redirect_uri' => null
            ]);
        return $request;
    }

    private function getClientEntityForTest(): ClientEntity
    {
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier(self::TEST_CLIENT_ID);
        $clientEntity->setIsConfidential(true);
        $clientEntity->setIsEnabled(true);
        // a backend-services client is registered for client_credentials; clients without it
        // are rejected with unauthorized_client (ClientGrantTypeGuardTrait)
        $clientEntity->setGrantTypes(['client_credentials']);
        return $clientEntity;
    }

    private function getMockAccessTokenRepository(AccessTokenEntity $accessToken): \PHPUnit\Framework\MockObject\MockObject
    {
        $accessTokenRepo = $this->createMock(AccessTokenRepository::class);
        $accessTokenRepo->method('getNewToken')
            ->willReturn($accessToken);
        return $accessTokenRepo;
    }

    private function getMockUserService(): \PHPUnit\Framework\MockObject\MockObject
    {
        $userService = $this->createMock(UserService::class);
        $userService->method('getSystemUser')
            ->willReturn([
                'uuid' => $this->systemUserUuid
            ]);
        return $userService;
    }

    private function getMockClientRepository(ClientEntity $clientEntity): ClientRepositoryInterface&MockObject
    {
        $clientRepo = $this->createMock(ClientRepositoryInterface::class);
        $clientRepo->method('getClientEntity')
            ->willReturn($clientEntity);
        $clientRepo->method('validateClient')
            ->willReturn(true);
        return $clientRepo;
    }

    private function loadJSONFile(string $fileName): string
    {
        return (new Filesystem())->readFile(__DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/' . $fileName);
    }

    /**
     * @param non-empty-string $iss
     * @param non-empty-string $aud
     */
    private function createJWTForKeys(string $iss, string $aud): string
    {
        $configuration = Configuration::forAsymmetricSigner(
        // You may use RSA or ECDSA and all their variations (256, 384, and 512)
            new Sha384(),
            InMemory::file(__DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-private.key'),
            InMemory::file(__DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-public.pem')
            // You may also override the JOSE encoder/decoder if needed by providing extra arguments here
        );

        $now   = new \DateTimeImmutable();
        $token = $configuration->builder()
            // Configures the issuer (iss claim)
            ->issuedBy($iss)
            // Configures the subject (sub claim)
            ->relatedTo($iss)
            // Configures the audience (aud claim)
            ->permittedFor($aud)
            // Configures the id (jti claim)
            ->identifiedBy('4f1g23a12aa')
            // Configures the time that the token was issue (iat claim)
            ->issuedAt($now)
            // Configures the time that the token can be used (nbf claim)
            ->canOnlyBeUsedAfter($now)
            // Configures the expiration time of the token (exp claim)
            ->expiresAt($now->modify('+60 seconds'))
            // Configures a new claim, called "uid"
            ->withClaim('uid', 1)
            // Configures a new header, called "foo"
            ->withHeader('foo', 'bar')
            // Builds a new token
            ->getToken($configuration->signer(), $configuration->signingKey());
        return $token->toString(); // The string representation of the object is a JWT string
    }
}
