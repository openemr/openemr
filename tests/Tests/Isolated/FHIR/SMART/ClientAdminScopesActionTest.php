<?php

/**
 * Isolated tests for the client admin screen's scope edit: what it saves, revokes, and audits.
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
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\SMART\ActionUrlBuilder;
use OpenEMR\FHIR\SMART\ClientAdminController;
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

final class ClientAdminScopesActionTest extends TestCase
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
                ], json_decode(\OpenEMR\Common\Utils\LenientBase64::decode($event->comments), true, 512, JSON_THROW_ON_ERROR));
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
                $comments = json_decode(\OpenEMR\Common\Utils\LenientBase64::decode($event->comments), true, 512, JSON_THROW_ON_ERROR);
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
        $repository->method('saveScopes')->willThrowException(new SqlQueryException('UPDATE oauth_clients', 'Save failed'));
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
        $controller->method('notFoundAction')->willReturn($notFound);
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

    private function invoke(ClientAdminController $controller, Request $request): Response
    {
        $result = (new ReflectionMethod(ClientAdminController::class, 'scopesAction'))->invoke($controller, 'test-client', $request);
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
