<?php

/**
 * Client-authentication branches of TokenIntrospectionRestController.
 *
 * The JWT auth service and the raw oauth_clients lookup are injected
 * through setJWTClientAuthenticationService() and the ClientRepository,
 * so each gate runs without a database. The response body is always
 * active:false (RFC 7662), so the logged message shows which gate fired.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers;

use Lcobucci\Clock\FrozenClock;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeyParser;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\RestControllers\TokenIntrospectionRestController;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Services\TrustedUserService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorageFactory;

final class TokenIntrospectionRestControllerClientAuthTest extends TestCase
{
    private const TEST_CLIENT_ID = 'test-client-abc';
    private const TEST_TOKEN = 'opaque-bearer-token';
    private const JWT_BEARER = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';

    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    public function testValidateInitialRequestParametersAcceptsJwtClientAssertionWithoutClientId(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_assertion' => 'fake.jwt.signature',
            'client_assertion_type' => self::JWT_BEARER,
        ]);

        self::assertTrue($this->buildController()->validateInitialRequestParameters($request));
    }

    public function testRejectsClientIdThatDiffersFromTheAssertion(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => 'bob',
            'client_assertion' => 'fake.jwt.signature',
            'client_assertion_type' => self::JWT_BEARER,
        ]);
        $controller = $this->buildController();
        $controller->setJWTClientAuthenticationService($this->buildJwtAuthService('alice'));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Client ID mismatch');
    }

    public function testRejectsAssertionWithTheWrongAssertionType(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => self::TEST_CLIENT_ID,
            'client_assertion' => 'attacker-supplied-non-empty',
            'client_assertion_type' => 'urn:wrong:type',
        ]);
        $controller = $this->buildController();
        // A public client that the client-secret branch would let through,
        // so only the assertion-type check can reject this request.
        $controller->setClientRepository($this->buildClientRepo([
            'client_id' => self::TEST_CLIENT_ID,
            'is_enabled' => 1,
            'is_confidential' => 0,
            'client_secret' => null,
        ]));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Client assertion must be a JWT');
    }

    public function testRejectsAssertionFromAnUnregisteredClient(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_assertion' => 'fake.jwt.signature',
            'client_assertion_type' => self::JWT_BEARER,
        ]);
        $controller = $this->buildController();
        $controller->setJWTClientAuthenticationService($this->buildJwtAuthService(self::TEST_CLIENT_ID));
        $controller->setClientRepository($this->buildClientRepo(null));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Not a registered client');
    }

    public function testRejectsAssertionFromADisabledClient(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_assertion' => 'fake.jwt.signature',
            'client_assertion_type' => self::JWT_BEARER,
        ]);
        $controller = $this->buildController();
        $controller->setJWTClientAuthenticationService($this->buildJwtAuthService(self::TEST_CLIENT_ID));
        $controller->setClientRepository($this->buildClientRepo([
            'client_id' => self::TEST_CLIENT_ID,
            'is_enabled' => 0,
        ]));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Client failed security');
    }

    public function testRejectsUnregisteredClientWithoutAssertion(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => self::TEST_CLIENT_ID,
        ]);
        $controller = $this->buildController();
        $controller->setClientRepository($this->buildClientRepo(null));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Not a registered client');
    }

    public function testConfidentialClientWithoutAssertionNeedsASecret(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => self::TEST_CLIENT_ID,
        ]);
        $controller = $this->buildController();
        $controller->setClientRepository($this->buildClientRepo([
            'client_id' => self::TEST_CLIENT_ID,
            'is_enabled' => 1,
            'is_confidential' => 1,
            'client_secret' => 'encrypted-secret-blob',
        ]));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Invalid client app type');
    }

    public function testEnabledClientStoredAsStringPassesTheEnabledCheck(): void
    {
        // The database returns tinyint columns as strings. Reaching the
        // token parser shows the '1' row got past the enabled check.
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => self::TEST_CLIENT_ID,
            'token_type_hint' => 'access_token',
        ]);
        $controller = $this->buildController();
        $controller->setClientRepository($this->buildClientRepo([
            'client_id' => self::TEST_CLIENT_ID,
            'is_enabled' => '1',
            'is_confidential' => 0,
            'client_secret' => null,
        ]));
        $parser = $this->createMock(JsonWebKeyParser::class);
        $parser->expects($this->once())
            ->method('parseAccessToken')
            ->with(self::TEST_TOKEN)
            ->willThrowException(new \RuntimeException('reached the token parser'));
        $controller->setJsonWebKeyParser($parser);

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('reached the token parser');
        $this->assertLogDoesNotContain('Client failed security');
    }

    public function testRejectsAWrongClientSecret(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => self::TEST_CLIENT_ID,
            'client_secret' => 'wrong-secret',
        ]);
        $controller = $this->buildController();
        $controller->setClientRepository($this->buildClientRepo([
            'client_id' => self::TEST_CLIENT_ID,
            'is_enabled' => 1,
            'is_confidential' => 1,
            'client_secret' => 'encrypted-secret-blob',
        ]));
        $crypto = $this->createMock(CryptoInterface::class);
        $crypto->method('decryptFromDatabase')->willReturn('actual-secret');
        $controller->setCryptoGen($crypto);

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('Client failed security');
    }

    public function testInternalErrorAfterClientAuthenticationIsInactive(): void
    {
        $request = $this->buildRequest([
            'token' => self::TEST_TOKEN,
            'client_id' => self::TEST_CLIENT_ID,
            'token_type_hint' => 'access_token',
            'client_assertion' => 'fake.jwt.signature',
            'client_assertion_type' => self::JWT_BEARER,
        ]);
        $controller = $this->buildController();
        $jwtAuthService = $this->buildJwtAuthService(self::TEST_CLIENT_ID);
        $jwtAuthService->expects($this->once())
            ->method('validateJWTClientAssertion')
            ->with(
                $this->callback(static function (ServerRequestInterface $psrRequest): bool {
                    $body = $psrRequest->getParsedBody();
                    return is_array($body) && ($body['client_assertion'] ?? null) === 'fake.jwt.signature';
                }),
                $this->callback(static fn(ClientEntity $client): bool
                    => $client->getIdentifier() === self::TEST_CLIENT_ID),
            );
        $controller->setJWTClientAuthenticationService($jwtAuthService);
        $controller->setClientRepository($this->buildClientRepo([
            'client_id' => self::TEST_CLIENT_ID,
            'is_enabled' => 1,
            'is_confidential' => 1,
        ]));
        $parser = $this->createMock(JsonWebKeyParser::class);
        $parser->method('parseAccessToken')->willThrowException(new \RuntimeException('parse exploded'));
        $controller->setJsonWebKeyParser($parser);
        $controller->setAccessTokenRepository($this->createMock(AccessTokenRepository::class));
        $controller->setRefreshTokenRepository($this->createMock(RefreshTokenRepository::class));
        $controller->setTrustedUserService($this->createMock(TrustedUserService::class));

        self::assertActiveFalse($controller->postAction($request));
        $this->assertLogContains('parse exploded');
    }

    public function testJwtClientAuthenticationServiceIsBuiltOnce(): void
    {
        $controller = $this->buildController();

        $service = $controller->getJWTClientAuthenticationService();

        self::assertSame($service, $controller->getJWTClientAuthenticationService());
    }

    public function testInjectedJwtClientAuthenticationServiceIsUsed(): void
    {
        $controller = $this->buildController();
        $injected = $this->buildJwtAuthService();
        $controller->setJWTClientAuthenticationService($injected);

        self::assertSame($injected, $controller->getJWTClientAuthenticationService());
    }

    /**
     * @param array<string, scalar|null> $body
     */
    private function buildRequest(array $body): HttpRestRequest
    {
        $request = HttpRestRequest::create('https://example.test/oauth2/introspection', 'POST', $body);
        $session = new Session((new MockFileSessionStorageFactory())->createStorage($request));
        $session->start();
        $request->setSession($session);
        return $request;
    }

    private function buildController(): TokenIntrospectionRestController
    {
        $kernel = $this->createMock(Kernel::class);
        $kernel->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $kernel->method('isDev')->willReturn(true);

        $controller = new TokenIntrospectionRestController(
            new OEGlobalsBag(['kernel' => $kernel]),
            new FrozenClock(new \DateTimeImmutable()),
        );
        $controller->setLogger(new Logger('test', [$this->log]));

        // ServerConfig reads the ambient session, globals and $_SERVER.
        $serverConfig = $this->createMock(ServerConfig::class);
        $serverConfig->method('getTokenUrl')->willReturn('https://example.test/oauth2/token');
        $serverConfig->method('getFhirUrl')->willReturn('https://example.test/fhir');
        $controller->setServerConfig($serverConfig);

        return $controller;
    }

    private function buildJwtAuthService(?string $extractedClientId = null): JWTClientAuthenticationService&MockObject
    {
        $service = $this->createMock(JWTClientAuthenticationService::class);
        $service->method('hasJWTClientAssertion')->willReturn(true);
        if ($extractedClientId !== null) {
            $service->method('extractClientIdFromJWT')->willReturn($extractedClientId);
        }
        return $service;
    }

    /**
     * @param array<string, mixed>|null $rawRow what getRawClientRow() returns
     */
    private function buildClientRepo(?array $rawRow): ClientRepository&MockObject
    {
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier(self::TEST_CLIENT_ID);
        $clientEntity->setIsEnabled(true);

        $repo = $this->createMock(ClientRepository::class);
        $repo->method('getRawClientRow')->willReturn($rawRow);
        $repo->method('getClientEntity')->willReturn($clientEntity);
        return $repo;
    }

    private static function assertActiveFalse(ResponseInterface $response): void
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $body = $response->getBody();
        $body->rewind();
        $decoded = Json::decode($body->getContents());
        self::assertIsArray($decoded);
        self::assertArrayHasKey('active', $decoded);
        self::assertFalse($decoded['active']);
    }

    private function assertLogContains(string $needle): void
    {
        self::assertTrue($this->logged($needle), sprintf(
            'Expected a logged message containing "%s"; logged: %s',
            $needle,
            implode(' | ', array_map(static fn(LogRecord $record): string => $record->message, $this->log->getRecords())),
        ));
    }

    private function assertLogDoesNotContain(string $needle): void
    {
        self::assertFalse($this->logged($needle));
    }

    private function logged(string $needle): bool
    {
        foreach ($this->log->getRecords() as $record) {
            if (str_contains($record->message, $needle)) {
                return true;
            }
        }
        return false;
    }
}
