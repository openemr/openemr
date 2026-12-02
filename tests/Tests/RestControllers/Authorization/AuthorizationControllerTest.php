<?php

/**
 * AuthorizationController tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2025 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\RestControllers\Authorization;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\OEHttpKernel;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\RestControllers\AuthorizationController;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorageFactory;

class AuthorizationControllerTest extends TestCase
{
    private function getMockRequest(): HttpRestRequest
    {
        return HttpRestRequest::create('/test');
    }
    private function getMockSessionForRequest(HttpRestRequest $request): SessionInterface
    {
        $sessionFactory = new MockFileSessionStorageFactory();
        $sessionStorage = $sessionFactory->createStorage($request);
        $session = new Session($sessionStorage);
        $session->start();
        $session->set("site_id", "default");
        return $session;
    }

    /**
     * @param HttpRestRequest $request
     * @param array $globalValues
     * @return AuthorizationController
     * @throws \League\OAuth2\Server\Exception\OAuthServerException
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    public function getDefaultAuthorizationControllerForRequest(HttpRestRequest $request, array $globalValues = []): AuthorizationController
    {
        // Reuse the session the caller already attached to the request.
        // The previous shape created a throwaway session and passed it
        // to the controller constructor — controller writes to
        // `$this->session` then went to that throwaway, invisible to
        // tests that assert on session state. The status-code-only
        // tests above didn't notice because the response object
        // doesn't depend on session writes.
        $session = $request->getSession();
        $coreKernel = $this->createMock(Kernel::class);
        $coreKernel->method('getEventDispatcher')
            ->willReturn(new EventDispatcher());
        $coreKernel->method('getProjectDir')->willReturn(dirname(__DIR__, 4));
        $coreKernel->method('getWebRoot')->willReturn('');
        /** @var array<string, mixed> $globalParams */
        $globalParams = array_merge([
            'kernel' => $coreKernel,
        ], $globalValues);
        $globalsBag = new OEGlobalsBag($globalParams);
        $kernel = $this->createMock(OEHttpKernel::class);
        $kernel->method("getEventDispatcher")->willReturn(new EventDispatcher());
        $kernel->method("getGlobalsBag")->willReturn($globalsBag);$authorizationController = new AuthorizationController(
        session: $session,
        kernel: $kernel,
        logger: $this->createMock(LoggerInterface::class)
        );
        return $authorizationController;
    }
    public function testOauthAuthorizationFlowMissingResponseType(): void
    {
        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $response = $authorizationController->oauthAuthorizationFlow($request);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), "Expected 400 Bad Request response");
    }

    public function testOauthAuthorizationFlowMissingClientId(): void
    {
        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->query->set('response_type', 'code');
        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $response = $authorizationController->oauthAuthorizationFlow($request);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), "Expected 400 Bad Request response");
    }

    public function testOauthAuthorizationFlowWithInvalidClientId(): void
    {
        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->query->set('response_type', 'code');
        $request->query->set('client_id', 'test_client_id');
        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $response = $authorizationController->oauthAuthorizationFlow($request);
        $this->assertEquals(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), "Expected 401 Unauthorized response for invalid client id");
    }
    public function testOauthAuthorizationFlowWithConfidentialClientWillRedirect(): void
    {
        $clientId = 'test_client_id';
        $redirect_uri = 'https://example.com/fhir';
        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->query->set('response_type', 'code');
        $request->query->set('client_id', $clientId);
        $request->query->set('redirect_uri', $redirect_uri);
        $request->query->set('scope', 'openid api:fhir user/Patient.rs');
        $clientRepository = $this->createMock(ClientRepository::class);
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $clientEntity->setRedirectUri($redirect_uri);
        $clientEntity->setIsEnabled(true);
        $clientEntity->setIsConfidential(true);
        $clientRepository->method('getClientEntity')->willReturn($clientEntity);
        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $authorizationController->setClientRepository($clientRepository);
        $response = $authorizationController->oauthAuthorizationFlow($request);
        $this->assertEquals(Response::HTTP_TEMPORARY_REDIRECT, $response->getStatusCode(), "Expected 407 location redirect");
    }

    public function testOauthAuthorizationFlowWithPostData(): void {
        $clientId = 'test_client_id';
        $redirect_uri = 'https://example.com/fhir';
        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->request->set('response_type', 'code');
        $request->request->set('client_id', $clientId);
        $request->request->set('redirect_uri', $redirect_uri);
        $request->request->set('scope', 'openid api:fhir user/Patient.rs');
        $clientRepository = $this->createMock(ClientRepository::class);
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $clientEntity->setRedirectUri($redirect_uri);
        $clientEntity->setIsEnabled(true);
        $clientEntity->setIsConfidential(true);
        $clientRepository->method('getClientEntity')->willReturn($clientEntity);
        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $authorizationController->setClientRepository($clientRepository);
        $response = $authorizationController->oauthAuthorizationFlow($request);
        $this->assertEquals(Response::HTTP_TEMPORARY_REDIRECT, $response->getStatusCode(), "Expected 407 location redirect");
    }

    /**
     * Critical OAuth2 security check: the request's redirect_uri must
     * match exactly what the client registered. A mismatch is an
     * open-redirect attempt — the League library rejects via
     * OAuthServerException::invalidClient and the controller's catch
     * converts that to an HTTP error response. Currently uncovered by
     * the existing tests, which only exercise no-client / no-redirect_uri.
     */
    public function testOauthAuthorizationFlowRejectsMismatchedRedirectUri(): void
    {
        $clientId = 'test_client_id';
        $registeredRedirectUri = 'https://registered.example.com/callback';
        $attackerRedirectUri = 'https://attacker.example/steal';

        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->query->set('response_type', 'code');
        $request->query->set('client_id', $clientId);
        $request->query->set('redirect_uri', $attackerRedirectUri);
        $request->query->set('scope', 'openid api:fhir user/Patient.rs');

        $clientRepository = $this->createMock(ClientRepository::class);
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $clientEntity->setRedirectUri($registeredRedirectUri);
        $clientEntity->setIsEnabled(true);
        $clientEntity->setIsConfidential(true);
        $clientRepository->method('getClientEntity')->willReturn($clientEntity);

        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $authorizationController->setClientRepository($clientRepository);

        $response = $authorizationController->oauthAuthorizationFlow($request);

        // 401 Unauthorized — same shape as invalid_client_id, since
        // the League library's RedirectUri::validate() throws
        // invalidClient on a mismatch. The point is: not 307 (no
        // login form rendered), not 200 (no consent shown).
        $this->assertEquals(
            Response::HTTP_UNAUTHORIZED,
            $response->getStatusCode(),
            'Expected 401 — open-redirect attempt must be rejected before any auth flow',
        );
    }

    /**
     * OpenID Connect Core §3 limits the authorize endpoint's
     * `response_type` to `code` (authorization code flow) and `id_token`
     * variants. The deprecated implicit grant (`response_type=token`)
     * must not be accepted. The League library's grant configuration
     * rejects unsupported response types via
     * OAuthServerException::unsupportedResponseType.
     */
    public function testOauthAuthorizationFlowRejectsUnsupportedResponseType(): void
    {
        $clientId = 'test_client_id';
        $redirect_uri = 'https://example.com/fhir';

        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        // `token` is the deprecated implicit-grant response_type. We
        // never enable the implicit grant; the League library should
        // reject before it even consults the client.
        $request->query->set('response_type', 'token');
        $request->query->set('client_id', $clientId);
        $request->query->set('redirect_uri', $redirect_uri);
        $request->query->set('scope', 'openid');

        $clientRepository = $this->createMock(ClientRepository::class);
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $clientEntity->setRedirectUri($redirect_uri);
        $clientEntity->setIsEnabled(true);
        $clientEntity->setIsConfidential(true);
        $clientRepository->method('getClientEntity')->willReturn($clientEntity);

        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $authorizationController->setClientRepository($clientRepository);

        $response = $authorizationController->oauthAuthorizationFlow($request);

        // Anything in the 4xx family proves rejection — not 307 (login
        // form) and not 200 (consent screen).
        $this->assertGreaterThanOrEqual(
            400,
            $response->getStatusCode(),
            'Implicit-grant response_type must be rejected with a 4xx error',
        );
        $this->assertLessThan(500, $response->getStatusCode());
    }

    /**
     * CWE-532 regression. The authorize-flow log now uses
     * `OAuthLogContext::forSession()`, which reads the csrf, scopes and
     * client_id session keys. If a refactor stopped writing them, its
     * `has_csrf:false` flags would mislead. After a successful
     * authorize-flow validation, all three keys must be in the session.
     */
    public function testOauthAuthorizationFlowSetsExpectedSessionKeysOnSuccess(): void
    {
        $clientId = 'test_client_id';
        $redirect_uri = 'https://example.com/fhir';
        $scope = 'openid api:fhir user/Patient.rs';

        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->query->set('response_type', 'code');
        $request->query->set('client_id', $clientId);
        $request->query->set('redirect_uri', $redirect_uri);
        $request->query->set('scope', $scope);
        $request->query->set('state', 'csrf-token-from-client');

        $clientRepository = $this->createMock(ClientRepository::class);
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $clientEntity->setRedirectUri($redirect_uri);
        $clientEntity->setIsEnabled(true);
        $clientEntity->setIsConfidential(true);
        $clientRepository->method('getClientEntity')->willReturn($clientEntity);

        $authorizationController = $this->getDefaultAuthorizationControllerForRequest($request);
        $authorizationController->setClientRepository($clientRepository);

        $authorizationController->oauthAuthorizationFlow($request);

        // The controller writes these three slots after
        // validateAuthorizationRequest succeeds. OAuthLogContext::forSession()
        // checks `has_*` flags on each — emptying any of them makes the
        // log redaction misleading without the test suite noticing.
        $this->assertSame('csrf-token-from-client', $session->get('csrf'), 'csrf populated from request state');
        $this->assertSame($scope, $session->get('scopes'), 'scopes populated from request');
        $this->assertSame($clientId, $session->get('client_id'), 'client_id populated from request');
    }

    /**
     * CWE-20 regression. Pre-fix, `$data->has('jwks_uri')`
     * returned true for *any* value — including non-string scalars
     * — so a registration body of `{"jwks_uri": 1, "scope":
     * "system/Patient.read"}` would (a) satisfy the system-scope
     * gate and (b) skip the SSRF validator's `is_string` guard,
     * landing the bogus value in `oauth_clients.jwks_uri`.
     */
    public function testClientRegistrationRejectsNumericJwksUri(): void
    {
        $request = $this->buildClientRegistrationRequest([
            'application_type' => 'private',
            'redirect_uris' => ['https://example.com/callback'],
            'scope' => 'system/Patient.read',
            'jwks_uri' => 1, // intentionally not a string
        ]);
        $controller = $this->buildClientRegistrationController($request);

        $response = $controller->clientRegistration($request);

        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'Numeric jwks_uri must be rejected at the type gate',
        );
    }

    /**
     * Boundary case for the jwks shape check: empty string is also invalid,
     * even though `is_string('') === true`. The new gate combines
     * type + non-empty so empty strings fall through to the throw.
     */
    public function testClientRegistrationRejectsEmptyStringJwksUri(): void
    {
        $request = $this->buildClientRegistrationRequest([
            'application_type' => 'private',
            'redirect_uris' => ['https://example.com/callback'],
            'scope' => 'system/Patient.read',
            'jwks_uri' => '',
        ]);
        $controller = $this->buildClientRegistrationController($request);

        $response = $controller->clientRegistration($request);

        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'Empty-string jwks_uri must be rejected — `has()` true is not enough',
        );
    }

    /**
     * Pre-existing system-scope policy: confidential clients
     * requesting `system/*` must supply usable JWKS material. The
     * jwks shape check tightened the *shape* of "supplied" but the
     * gate itself is older — pin it so a future refactor doesn't
     * relax the policy along with the type check.
     */
    public function testClientRegistrationRejectsSystemScopeWithoutAnyJwksMaterial(): void
    {
        $request = $this->buildClientRegistrationRequest([
            'application_type' => 'private',
            'redirect_uris' => ['https://example.com/callback'],
            'scope' => 'system/Patient.read',
            // jwks_uri and jwks deliberately omitted
        ]);
        $controller = $this->buildClientRegistrationController($request);

        $response = $controller->clientRegistration($request);

        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'Confidential client with system scope must require JWKS material',
        );
    }

    /**
     * InputBag::get() throws BadRequestException for an array value, so
     * reading jwks_uri through it turned this body into a 500.
     */
    public function testClientRegistrationRejectsArrayJwksUriAsClientMetadata(): void
    {
        $request = $this->buildClientRegistrationRequest([
            'application_type' => 'private',
            'redirect_uris' => ['https://example.com/callback'],
            'scope' => 'system/Patient.read',
            'jwks_uri' => ['https://example.com/jwks'],
        ]);
        $controller = $this->buildClientRegistrationController($request);

        $response = $controller->clientRegistration($request);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertStringContainsString('invalid_client_metadata', (string) $response->getBody());
    }

    /**
     * An inline key set with no keys gives the client nothing to sign
     * with, so it must not satisfy the system-scope gate.
     */
    public function testClientRegistrationRejectsSystemScopeWithEmptyInlineJwks(): void
    {
        $request = $this->buildClientRegistrationRequest([
            'application_type' => 'private',
            'redirect_uris' => ['https://example.com/callback'],
            'scope' => 'system/Patient.read',
            'jwks' => ['keys' => []],
        ]);
        $controller = $this->buildClientRegistrationController($request);

        $response = $controller->clientRegistration($request);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertStringContainsString('invalid_client_metadata', (string) $response->getBody());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function buildClientRegistrationRequest(array $body): HttpRestRequest
    {
        $request = HttpRestRequest::create(
            '/oauth/registration',
            'POST',
            [], // params
            [], // cookies
            [], // files
            ['CONTENT_TYPE' => 'application/json'],
            Json::encode($body),
        );
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        return $request;
    }

    private function buildClientRegistrationController(HttpRestRequest $request): AuthorizationController
    {
        $controller = $this->getDefaultAuthorizationControllerForRequest($request);

        // The controller calls these generators *before* the
        // jwks_uri shape gate. Stub them so the test reaches the
        // gate it's supposed to exercise rather than NPE'ing on a
        // null return from createMock's default behavior.
        $clientRepository = $this->createMock(ClientRepository::class);
        $clientRepository->method('generateClientId')->willReturn('test-client-id');
        $clientRepository->method('generateClientSecret')->willReturn('test-client-secret');
        $clientRepository->method('generateRegistrationAccessToken')->willReturn('test-reg-token');
        $clientRepository->method('generateRegistrationClientUriPath')->willReturn('test-uri-path');
        $controller->setClientRepository($clientRepository);

        return $controller;
    }

    /**
     * CWE-209 regression: oauthAuthorizationFlow.
     *
     * `getAuthorizationServer()` throws on missing config such as an
     * empty token URL. That call sat outside the try/catch, and the
     * exception message reached the 500 response body. With an empty
     * token URL, the response must be a 500 carrying the generic
     * sentinel, not "OAuth2 token URL is not configured".
     */
    public function testOauthAuthorizationFlowReturnsGenericMessageOnRuntimeException(): void
    {
        $request = $this->getMockRequest();
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);
        $request->query->set('response_type', 'code');
        $request->query->set('client_id', 'test_client_id');
        $request->query->set('redirect_uri', 'https://example.com/cb');
        $request->query->set('scope', 'openid');

        $emptyTokenUrlConfig = $this->createMock(ServerConfig::class);
        $emptyTokenUrlConfig->method('getTokenUrl')->willReturn('');

        $controller = $this->getDefaultAuthorizationControllerForRequest($request);
        $controller->setServerConfig($emptyTokenUrlConfig);

        $response = $controller->oauthAuthorizationFlow($request);

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('unexpected server error', $body);
        $this->assertStringNotContainsString(
            'OAuth2 token URL is not configured',
            $body,
            'Raw exception message must not be reflected to the client',
        );
    }

    /**
     * CWE-209 regression: oauthAuthorizeToken.
     *
     * Same shape as oauthAuthorizationFlow: the construction of
     * the auth server moved inside the try block, and the
     * Throwable catch now emits a generic message rather than
     * reflecting `$exception->getMessage()`.
     */
    public function testOauthAuthorizeTokenReturnsGenericMessageOnRuntimeException(): void
    {
        $request = HttpRestRequest::create(
            '/test',
            'POST',
            // grant_type is read from getParsedBody() before the
            // server construction; supply something benign so flow
            // reaches getAuthorizationServer() and the throw.
            ['grant_type' => 'client_credentials'],
        );
        $session = $this->getMockSessionForRequest($request);
        $request->setSession($session);

        $emptyTokenUrlConfig = $this->createMock(ServerConfig::class);
        $emptyTokenUrlConfig->method('getTokenUrl')->willReturn('');

        $controller = $this->getDefaultAuthorizationControllerForRequest($request);
        $controller->setServerConfig($emptyTokenUrlConfig);

        $response = $controller->oauthAuthorizeToken($request);

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('unexpected server error', $body);
        $this->assertStringNotContainsString(
            'OAuth2 token URL is not configured',
            $body,
            'Raw exception message must not be reflected to the client',
        );
    }
}
