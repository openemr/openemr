<?php

/**
 * Isolated tests for the OAuth2 endpoints' responses to unexpected failures.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\Authorization;

use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ScopeRepository;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\RestControllers\AuthorizationController;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class AuthorizationControllerErrorResponseTest extends TestCase
{
    private const INTERNAL_DETAIL = 'SQLSTATE[42S02]: Base table or view not found in /var/www/openemr/src/Secret.php';

    private const CLIENT_ID = 'test-client';

    private const REDIRECT_URI = 'https://client.example.com/callback';

    public function testAuthorizeEndpointHidesUnexpectedExceptionMessage(): void
    {
        $session = $this->createSession();
        $exception = new \RuntimeException(self::INTERNAL_DETAIL);
        $controller = $this->createController(
            $session,
            $this->createFailingServer($exception),
            $this->expectUnexpectedExceptionLogged($exception),
        );
        $request = HttpRestRequest::create('/oauth2/default/authorize', 'GET', [
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
        ]);
        $request->setSession($session);

        $response = $controller->oauthAuthorizationFlow($request);

        $this->assertGenericServerError($response);
    }

    public function testTokenEndpointHidesUnexpectedExceptionMessage(): void
    {
        $session = $this->createSession();
        $exception = new \RuntimeException(self::INTERNAL_DETAIL);
        $controller = $this->createController(
            $session,
            $this->createFailingServer($exception),
            $this->expectUnexpectedExceptionLogged($exception),
        );
        $request = HttpRestRequest::create('/oauth2/default/token', 'POST', ['grant_type' => 'client_credentials']);
        $request->setSession($session);

        $response = $controller->oauthAuthorizeToken($request);

        $this->assertGenericServerError($response);
    }

    public function testConsentSubmissionHidesUnexpectedExceptionMessage(): void
    {
        $session = $this->createConsentSession();
        $exception = new \RuntimeException(self::INTERNAL_DETAIL);
        $controller = $this->createController($session, $exception, $this->expectUnexpectedExceptionLogged($exception));

        $response = $controller->authorizeUser($this->createConsentRequest($session));

        $this->assertGenericServerError($response);
        $this->assertFalse($session->has('authRequestSerial'), 'The session must be invalidated');
    }

    public function testConsentSubmissionReturnsOAuthErrorResponse(): void
    {
        $session = $this->createConsentSession();
        $exception = OAuthServerException::accessDenied(self::INTERNAL_DETAIL, self::REDIRECT_URI);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('AuthorizationController->authorizeUser() OAuthServerException', ['exception' => $exception]);
        $controller = $this->createController($session, $exception, $logger);

        $response = $controller->authorizeUser($this->createConsentRequest($session));

        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        $this->assertStringStartsWith(self::REDIRECT_URI . '?', $location);
        $this->assertSame('access_denied', Request::create($location)->query->getString('error'));
        $this->assertFalse($session->has('authRequestSerial'), 'The session must be invalidated');
    }

    private function createSession(): SessionInterface
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('site_id', 'default');
        $session->set('csrf_private_key', 'test-csrf-key');
        return $session;
    }

    private function createConsentSession(): SessionInterface
    {
        $session = $this->createSession();
        $session->set('authRequestSerial', Json::encode([
            'outer' => [
                'grantTypeId' => 'authorization_code',
                'authorizationApproved' => false,
                'redirectUri' => self::REDIRECT_URI,
                'state' => 'state-123',
                'codeChallenge' => null,
                'codeChallengeMethod' => null,
            ],
            'scopes' => [],
            'client' => [
                'name' => 'Test Client',
                'redirectUri' => self::REDIRECT_URI,
                'identifier' => self::CLIENT_ID,
                'isConfidential' => true,
            ],
        ]));
        return $session;
    }

    private function createConsentRequest(SessionInterface $session): HttpRestRequest
    {
        $request = HttpRestRequest::create('/oauth2/default/auth/code', 'POST', [
            'csrf_token_form' => CsrfUtils::collectCsrfToken($session, 'oauth2'),
            'proceed' => '1',
        ]);
        $request->setSession($session);
        return $request;
    }

    /**
     * A server whose authorize and token handling both throw the given exception.
     */
    private function createFailingServer(\Throwable $exception): AuthorizationServer
    {
        $server = $this->createMock(AuthorizationServer::class);
        $server->method('validateAuthorizationRequest')->willThrowException($exception);
        $server->method('respondToAccessTokenRequest')->willThrowException($exception);
        return $server;
    }

    /**
     * @param AuthorizationServer|\Throwable $server what getAuthorizationServer() returns, or throws
     */
    private function createController(
        SessionInterface $session,
        AuthorizationServer|\Throwable $server,
        LoggerInterface $logger,
    ): AuthorizationController {
        $controller = $this->getMockBuilder(AuthorizationController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAuthorizationServer'])
            ->getMock();
        if ($server instanceof AuthorizationServer) {
            $controller->method('getAuthorizationServer')->willReturn($server);
        } else {
            $controller->method('getAuthorizationServer')->willThrowException($server);
        }

        $reflection = new \ReflectionClass(AuthorizationController::class);
        $reflection->getProperty('session')->setValue($controller, $session);
        $reflection->getProperty('logger')->setValue($controller, $logger);
        $serial = $session->get('authRequestSerial', '');
        $reflection->getProperty('authRequestSerial')->setValue($controller, is_string($serial) ? $serial : '');

        $client = new ClientEntity();
        $client->setIdentifier(self::CLIENT_ID);
        $client->setRedirectUri(self::REDIRECT_URI);
        $client->setIsEnabled(true);
        $clientRepository = $this->createMock(ClientRepository::class);
        $clientRepository->method('getClientEntity')->willReturn($client);
        $controller->setClientRepository($clientRepository);

        $scopeRepository = $this->createMock(ScopeRepository::class);
        $scopeRepository->method('buildScopeValidatorArray')->willReturn([]);
        $controller->setScopeRepository($scopeRepository);

        return $controller;
    }

    private function expectUnexpectedExceptionLogged(\Throwable $exception): LoggerInterface&MockObject
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('unexpected exception'), ['exception' => $exception]);
        return $logger;
    }

    private function assertGenericServerError(ResponseInterface $response): void
    {
        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('Secret.php', $body);
        $this->assertSame([
            'error' => 'server_error',
            'error_description' => 'An unexpected server error occurred processing the request.',
        ], Json::decode($body));
    }
}
