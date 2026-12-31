<?php

/**
 * Isolated tests for the client admin screen and its audit events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\FHIR\SMART;

use DateTimeImmutable;
use DomainException;
use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use OpenEMR\Common\Auth\OpenIDConnect\ClientGrantTypePolicy;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ScopeRepository;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Utils\LenientBase64;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\SMART\ActionUrlBuilder;
use OpenEMR\FHIR\SMART\ClientAdminController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require_once dirname(__DIR__, 5) . '/library/translation.inc.php';

final class ClientAdminActionTest extends TestCase
{
    private const SERVER_SCOPES = ['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'];

    private bool $hadTranslationSetting;
    private bool $previousTranslationSetting;

    protected function setUp(): void
    {
        // xl() would otherwise look up translations in the database.
        $bag = OEGlobalsBag::getInstance();
        $this->hadTranslationSetting = $bag->has('disable_translation');
        $this->previousTranslationSetting = $bag->getBoolean('disable_translation');
        $bag->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        $bag = OEGlobalsBag::getInstance();
        if ($this->hadTranslationSetting) {
            $bag->set('disable_translation', $this->previousTranslationSetting);
        } else {
            // OEGlobalsBag::set() also wrote the flag into $GLOBALS, which remove() leaves behind.
            $bag->remove('disable_translation');
            unset($GLOBALS['disable_translation']);
        }
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function postOnlyActions(): array
    {
        return [
            'grants' => ['grantTypesAction'],
            'connection' => ['connectionSettingsAction'],
            'secret' => ['clientSecretAction'],
        ];
    }

    #[DataProvider('postOnlyActions')]
    public function testAdminActionRequiresPost(string $action): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->expects($this->never())->method('getClientEntity');
        $repository->expects($this->never())->method('readClientSecret');
        $response = $this->invoke($this->controller($repository, $this->noAudit()), Request::create('/', 'GET'), $action);
        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
        self::assertSame('POST', $response->headers->get('Allow'));
    }

    public function testGrantSelectionIsSavedAndAudited(): void
    {
        $client = self::client(['openid']);
        $version = ClientGrantTypePolicy::selectionVersion($client->getGrantTypes());
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveAdminGrantTypes')
            ->with($client, $version, ['authorization_code'])->willReturn(true);
        $request = Request::create('/', 'POST', ['grantTypesVersion' => $version, 'grantTypes' => ['authorization_code']]);
        $controller = $this->controller($repository, $this->audit('update_client_grant_types', [
            'previous_grant_types' => ['authorization_code', 'refresh_token'],
            'grant_types' => ['authorization_code'],
        ]));
        self::assertEditMessage($this->invoke($controller, $request, 'grantTypesAction'), 'Saved the allowed grant types');
    }

    public function testStaleGrantSelectionIsRefusedWithoutAudit(): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn(self::client(['openid']));
        $repository->expects($this->never())->method('saveAdminGrantTypes');
        $request = Request::create('/', 'POST', ['grantTypesVersion' => 'old', 'grantTypes' => ['password']]);
        $response = $this->invoke($this->controller($repository, $this->noAudit()), $request, 'grantTypesAction');
        self::assertEditMessage($response, 'grant types changed');
    }

    public function testConcurrentGrantChangePreventsSuccessAudit(): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn(self::client(['openid']));
        $repository->expects($this->once())->method('saveAdminGrantTypes')->willReturn(false);
        $request = Request::create('/', 'POST', [
            'grantTypesVersion' => ClientGrantTypePolicy::selectionVersion([]),
            'grantTypes' => ['password'],
        ]);
        $response = $this->invoke($this->controller($repository, $this->noAudit()), $request, 'grantTypesAction');
        self::assertEditMessage($response, 'grant types changed');
    }

    public function testMissingClientCredentialsRequirementsAreReportedWithoutAudit(): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn(self::client(['openid']));
        $repository->expects($this->once())->method('saveAdminGrantTypes')->willThrowException(new DomainException());
        $request = Request::create('/', 'POST', [
            'grantTypesVersion' => ClientGrantTypePolicy::selectionVersion([]),
            'grantTypes' => ['client_credentials'],
        ]);
        $response = $this->invoke($this->controller($repository, $this->noAudit()), $request, 'grantTypesAction');
        self::assertEditMessage($response, 'requires a confidential client');
    }

    #[TestWith(['https://app.example/old-launch', 'https://app.example/launch', 'https://app.example/old-launch'])]
    #[TestWith([
        'https://app.example/launch#access_token=secret',
        'https://app.example/launch#access_token=secret',
        'https://app.example/launch',
    ])]
    public function testConnectionSettingsAreSavedAndAudited(string $oldLaunch, string $newLaunch, string $auditedOldLaunch): void
    {
        $client = self::client(['openid']);
        $client->setRedirectUri('https://app.example/old?tenant=1&client_secret=private|https://app.example/other');
        $client->setLaunchUri($oldLaunch);
        $client->setJwksUri('https://user:private@app.example/keys');
        $legacyKeys = '{"keys":[{"kty":"oct","k":"private-material"}]}';
        $client->setJwks($legacyKeys);
        $version = ClientConnectionSettings::fromClient($client)->version();
        $settings = new ClientConnectionSettings('https://app.example/new', $newLaunch, '', '');
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveConnectionSettings')->with($client, $version, $settings)->willReturn(true);
        $request = Request::create('/', 'POST', [
            'connectionVersion' => $version,
            'redirectUri' => ' ' . $settings->redirectUri . ' ',
            'client_secret' => 'must-not-be-logged',
            'launchUri' => $settings->launchUri,
            'jwksUri' => '',
            'jwks' => '',
        ]);
        $controller = $this->controller($repository, $this->audit('update_client_connection_settings', [
            'previous_connection_settings' => [
                'redirect_uri' => 'https://app.example/old?tenant=1&client_secret=[redacted]|https://app.example/other',
                'initiate_login_uri' => $auditedOldLaunch,
                'jwks_uri' => '[redacted]',
                'jwks_sha256' => hash('sha256', $legacyKeys),
            ],
            'connection_settings' => [
                'redirect_uri' => 'https://app.example/new',
                'initiate_login_uri' => 'https://app.example/launch',
                'jwks_uri' => '',
                'jwks_sha256' => null,
            ],
        ]));
        self::assertEditMessage($this->invoke($controller, $request, 'connectionSettingsAction'), 'Saved the client connection settings');
    }

    public function testStaleConnectionSettingsNeverReachTheWrite(): void
    {
        $client = self::client(['openid']);
        $client->setRedirectUri('https://app.example/current');
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->never())->method('saveConnectionSettings');
        $request = Request::create('/', 'POST', [
            'connectionVersion' => 'stale',
            'redirectUri' => 'https://app.example/new',
            'launchUri' => '',
            'jwksUri' => '',
            'jwks' => '',
        ]);
        $response = $this->invoke($this->controller($repository, $this->noAudit()), $request, 'connectionSettingsAction');
        self::assertEditMessage($response, 'connection settings changed');
    }

    #[TestWith(['myapp://launch ', 'myapp://launch '])]
    #[TestWith(["myapp://launch\n", 'myapp://launch'])]
    #[TestWith(["myapp://launch\r\n", 'myapp://launch'])]
    public function testUntouchedLaunchUriDoesNotBlockAnotherEdit(string $stored, string $submitted): void
    {
        $client = self::client(['openid']);
        $client->setRedirectUri('https://app.example/old');
        // Registration stores the launch URI without trimming it or checking its scheme.
        $client->setLaunchUri($stored);
        $version = ClientConnectionSettings::fromClient($client)->version();
        $settings = new ClientConnectionSettings('https://app.example/new', $stored, '', '');
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveConnectionSettings')->with($client, $version, $settings)->willReturn(true);
        $request = Request::create('/', 'POST', [
            'connectionVersion' => $version,
            'redirectUri' => $settings->redirectUri,
            'launchUri' => $submitted,
            'jwksUri' => '',
            'jwks' => '',
        ]);
        $response = $this->invoke($this->controller($repository, $this->createStub(SinkInterface::class)), $request, 'connectionSettingsAction');
        self::assertEditMessage($response, 'Saved the client connection settings');
    }

    public function testClearingTheKeySetUriValidatesTheInlineKeysItActivates(): void
    {
        $client = self::client(['openid']);
        $client->setRedirectUri('https://app.example/callback');
        $client->setJwksUri('https://app.example/keys');
        // Registration accepts this set, but it holds no key that can verify an RS384 signature.
        $jwks = '{"keys":[{"kty":"OKP","crv":"Ed25519","x":"11qYAYKxCrfVS_7TyWQHOg7hcvPapiMlrwIaaPcHURo"}]}';
        $client->setJwks($jwks);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->never())->method('saveConnectionSettings');
        $request = Request::create('/', 'POST', [
            'connectionVersion' => ClientConnectionSettings::fromClient($client)->version(),
            'redirectUri' => 'https://app.example/callback',
            'launchUri' => '',
            'jwksUri' => '',
            'jwks' => $jwks,
        ]);
        $response = $this->invoke($this->controller($repository, $this->noAudit()), $request, 'connectionSettingsAction');
        self::assertEditMessage($response, 'at least one RSA key usable for RS384 verification');
    }

    public function testUnusedInlineKeysDoNotBlockAnotherEdit(): void
    {
        $client = self::client(['openid']);
        $client->setRedirectUri('https://app.example/old');
        $client->setJwksUri('https://app.example/keys');
        $jwks = '{"keys":[{"kty":"oct","k":"legacy"}]}';
        $client->setJwks($jwks);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveConnectionSettings')->willReturn(true);
        $request = Request::create('/', 'POST', [
            'connectionVersion' => ClientConnectionSettings::fromClient($client)->version(),
            'redirectUri' => 'https://app.example/new',
            'launchUri' => '',
            'jwksUri' => 'https://app.example/keys',
            'jwks' => $jwks,
        ]);
        $response = $this->invoke($this->controller($repository, $this->createStub(SinkInterface::class)), $request, 'connectionSettingsAction');
        self::assertEditMessage($response, 'Saved the client connection settings');
    }

    public function testSecretReadIsNotCachedAndAuditOmitsSecret(): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->expects($this->once())->method('readClientSecret')->with('test-client')->willReturn('test-secret');
        $controller = $this->controller($repository, $this->audit('read_client_secret'));
        self::assertPrivateValue($this->invoke($controller, Request::create('/', 'POST'), 'clientSecretAction'), 'test-secret');
    }

    private static function assertPrivateValue(Response $response, string $value): void
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertJsonStringEqualsJsonString(Json::encode(['value' => $value]), (string) $response->getContent());
    }

    private static function assertEditMessage(Response $response, string $message): void
    {
        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertStringContainsString($message, urldecode($response->headers->get('Location') ?? ''));
    }

    private function noAudit(): SinkInterface
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        return $sink;
    }

    /** @param array<string, list<string>|array<string, string|null>> $changes */
    private function audit(string $action, array $changes = []): SinkInterface
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->with(self::callback(
            static function (Event $event) use ($action, $changes): bool {
                self::assertSame([
                    'action' => $action,
                    'client_id' => 'test-client',
                    'admin_user_id' => 42,
                    ...$changes,
                ], Json::decode(LenientBase64::decode($event->comments)));
                return true;
            }
        ));
        return $sink;
    }

    public function testAddingAScopeSavesItWithoutRevokingAndAuditsTheChange(): void
    {
        $client = self::client(['openid', 'api:oemr', 'user/Patient.read']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveScopes')
            ->with($client, ['openid', 'api:oemr', 'user/Patient.read'], ['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'], false)
            ->willReturn(true);
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->with(self::callback(
            static function (Event $event): bool {
                self::assertSame('oauth2', $event->event);
                self::assertSame('admin-test', $event->user);
                self::assertSame(1, $event->success);
                self::assertSame([
                    'action' => 'update_client_scopes',
                    'client_id' => 'test-client',
                    'client_name' => 'Test client',
                    'admin_user_id' => 42,
                    'previous_scopes' => ['openid', 'api:oemr', 'user/Patient.read'],
                    'scopes' => ['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'],
                    'added_scopes' => ['user/messagetemplaterender.read'],
                    'removed_scopes' => [],
                    'tokens_revoked' => false,
                ], Json::decode(LenientBase64::decode($event->comments)));
                return true;
            }
        ));

        $response = $this->post($this->controller($repository, $sink), [
            'scopes' => ['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'],
            'expected_scopes' => ['openid', 'api:oemr', 'user/Patient.read'],
        ]);

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertStringContainsString(urlencode('next authorizes'), $response->headers->get('Location') ?? '');
    }

    public function testRemovingAScopeRevokesTheClientsTokens(): void
    {
        $client = self::client(['openid', 'api:oemr', 'user/Patient.read']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveScopes')
            ->with($client, ['openid', 'api:oemr', 'user/Patient.read'], ['openid', 'api:oemr'], true)
            ->willReturn(true);
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->with(self::callback(
            static function (Event $event): bool {
                $comments = Json::decode(LenientBase64::decode($event->comments));
                self::assertIsArray($comments);
                self::assertSame(['user/Patient.read'], $comments['removed_scopes']);
                self::assertTrue($comments['tokens_revoked']);
                return true;
            }
        ));

        $response = $this->post($this->controller($repository, $sink), [
            'scopes' => ['openid', 'api:oemr'],
            'expected_scopes' => ['openid', 'api:oemr', 'user/Patient.read'],
        ]);

        self::assertStringContainsString(urlencode('authorize it again'), $response->headers->get('Location') ?? '');
    }

    public function testARefusedEditSavesAndAuditsNothing(): void
    {
        $client = self::client(['openid']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->never())->method('saveScopes');
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');

        $response = $this->post($this->controller($repository, $sink), ['scopes' => ['openid', 'user/notareal.read'], 'expected_scopes' => ['openid']]);

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertStringContainsString(urlencode('user/notareal.read'), $response->headers->get('Location') ?? '');
    }

    public function testPostingNoScopesIsRefused(): void
    {
        $client = self::client(['openid']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->never())->method('saveScopes');

        $response = $this->post($this->controller($repository, $this->createStub(SinkInterface::class)), ['scopes' => 'openid', 'expected_scopes' => ['openid']]);

        self::assertStringContainsString(urlencode('at least one scope'), $response->headers->get('Location') ?? '');
    }

    public function testAnUnchangedListSavesNothing(): void
    {
        $client = self::client(['openid', 'api:oemr']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->never())->method('saveScopes');
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');

        $response = $this->post($this->controller($repository, $sink), ['scopes' => ['api:oemr', 'openid'], 'expected_scopes' => ['openid', 'api:oemr']]);

        self::assertStringContainsString(urlencode('unchanged'), $response->headers->get('Location') ?? '');
    }

    public function testAFailedSaveAuditsNothing(): void
    {
        $client = self::client(['openid']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveScopes')->willThrowException(new SqlQueryException('UPDATE oauth_clients', 'Save failed'));
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');

        $response = $this->post($this->controller($repository, $sink), ['scopes' => ['openid', 'api:oemr'], 'expected_scopes' => ['openid']]);

        self::assertStringContainsString(urlencode('Client failed to save'), $response->headers->get('Location') ?? '');
    }

    public function testAPageShowingOtherScopesSavesAndAuditsNothing(): void
    {
        $client = self::client(['openid']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->never())->method('saveScopes');
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');

        $response = $this->post($this->controller($repository, $sink), [
            'scopes' => ['openid', 'user/Patient.read', 'api:oemr'],
            'expected_scopes' => ['openid', 'user/Patient.read'],
        ]);

        self::assertStringContainsString(urlencode('after this page loaded'), $response->headers->get('Location') ?? '');
    }

    public function testAnEditRacedByAnotherSaveAuditsNothing(): void
    {
        $client = self::client(['openid']);
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn($client);
        $repository->expects($this->once())->method('saveScopes')->willReturn(false);
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');

        $response = $this->post($this->controller($repository, $sink), ['scopes' => ['openid', 'api:oemr'], 'expected_scopes' => ['openid']]);

        self::assertStringContainsString(urlencode('after this page loaded'), $response->headers->get('Location') ?? '');
    }

    public function testOnlyAPostChangesScopes(): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn(self::client(['openid']));
        $repository->expects($this->never())->method('saveScopes');

        $response = $this->invoke($this->controller($repository, $this->createStub(SinkInterface::class)), Request::create('/', 'GET', ['scopes' => ['openid', 'api:oemr']]));

        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
        self::assertSame('POST', $response->headers->get('Allow'));
    }

    public function testAnUnknownClientIsNotFound(): void
    {
        $repository = $this->createMock(ClientRepository::class);
        $repository->method('getClientEntity')->willReturn(false);
        $repository->expects($this->never())->method('saveScopes');
        $notFound = new Response('', Response::HTTP_NOT_FOUND);
        $controller = $this->getMockBuilder(ClientAdminController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['notFoundAction'])
            ->getMock();
        $controller->expects($this->once())->method('notFoundAction')->willReturn($notFound);
        $this->wire($controller, $repository, $this->createStub(SinkInterface::class));

        $response = $this->invoke($controller, Request::create('/', 'POST', ['scopes' => ['openid']]));

        self::assertSame($notFound, $response);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(ClientAdminController $controller, array $body): Response
    {
        return $this->invoke($controller, Request::create('/', 'POST', $body));
    }

    private function invoke(ClientAdminController $controller, Request $request, string $action = 'scopesAction'): Response
    {
        $result = (new ReflectionMethod(ClientAdminController::class, $action))->invoke($controller, 'test-client', $request);
        self::assertInstanceOf(Response::class, $result);
        return $result;
    }

    /**
     * @param list<string> $scopes
     */
    private static function client(array $scopes): ClientEntity
    {
        $client = new ClientEntity();
        $client->setIdentifier('test-client');
        $client->setName('Test client');
        $client->setScopes($scopes);
        $client->setIsConfidential(true);
        return $client;
    }

    private function controller(ClientRepository $repository, SinkInterface $sink): ClientAdminController
    {
        // Isolate the action from the constructor's template and kernel setup.
        $controller = (new ReflectionClass(ClientAdminController::class))->newInstanceWithoutConstructor();
        $this->wire($controller, $repository, $sink);
        return $controller;
    }

    private function wire(ClientAdminController $controller, ClientRepository $repository, SinkInterface $sink): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', 'admin-test');
        $session->set('authProvider', 'Default');
        $session->set('authUserID', 42);
        CsrfUtils::setupCsrfKey($session);
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-11-30 12:00:00'));
        $auditLogger = new EventAuditLogger(
            $sink,
            $session,
            new AuditConfig(true, false, false, false, []),
            $this->createStub(BreakglassCheckerInterface::class),
            $clock
        );
        foreach (['session' => $session, 'clientRepo' => $repository, 'actionURL' => 'admin-client.php', 'actionUrlBuilder' => new ActionUrlBuilder($session, 'admin-client.php')] as $property => $value) {
            (new ReflectionProperty(ClientAdminController::class, $property))->setValue($controller, $value);
        }
        $scopeRepository = $this->createStub(ScopeRepository::class);
        $scopeRepository->method('getScopeEntityByIdentifier')->willReturnCallback(
            static fn (string $scope): ?ScopeEntity => in_array($scope, self::SERVER_SCOPES, true) ? ScopeEntity::createFromString($scope) : null
        );
        $controller->setScopeRepository($scopeRepository);
        $controller->setEventAuditLogger($auditLogger);
    }
}
