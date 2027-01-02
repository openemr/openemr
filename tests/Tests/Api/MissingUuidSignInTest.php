<?php

/**
 * OAuth sign-ins by staff and patients whose row has no UUID yet. Signing in creates the UUID,
 * and the user's token version has to be captured under that same UUID or no token can be saved.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use DateInterval;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Nyholm\Psr7\ServerRequest;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\AccessTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomPasswordGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\OEHttpKernel;
use OpenEMR\RestControllers\AuthorizationController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;

final class MissingUuidSignInTest extends TestCase
{
    private const PATIENT_PID = 990000212;
    private const PATIENT_LOGIN = 'missing-uuid-patient';
    private const PATIENT_EMAIL = 'missing-uuid-patient@example.org';
    private const PASSWORD = 'pass';

    private mixed $adminUuid;
    private mixed $passwordGrantSetting;

    protected function setUp(): void
    {
        $this->adminUuid = $this->storedUuid('staff');
        $this->passwordGrantSetting = OEGlobalsBag::getInstance()->get('oauth_password_grant');
        OEGlobalsBag::getInstance()->set('oauth_password_grant', 3);
        $password = self::PASSWORD;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, fname, lname, email, allow_patient_portal) VALUES (?, ?, ?, ?, ?)',
            [self::PATIENT_PID, 'Missing', 'Uuid', self::PATIENT_EMAIL, 'YES']
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO patient_access_onsite (
                pid, portal_username, portal_login_username, portal_pwd, portal_pwd_status
            )
            VALUES (?, ?, ?, ?, 1)
            SQL,
            [self::PATIENT_PID, self::PATIENT_LOGIN, self::PATIENT_LOGIN, (new AuthHash())->passwordHash($password)]
        );
    }

    protected function tearDown(): void
    {
        foreach (['staff', 'patient'] as $who) {
            $uuid = $this->storedUuid($who);
            if (is_string($uuid) && $uuid !== $this->adminUuid) {
                UserTokenVersionGuard::clearCapture(UuidRegistry::uuidToString($uuid));
                QueryUtils::sqlStatementThrowException('DELETE FROM uuid_registry WHERE uuid = ?', [$uuid]);
            }
        }
        $this->storeUuid('staff', $this->adminUuid);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_access_onsite WHERE pid = ?', [self::PATIENT_PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PATIENT_PID]);
        OEGlobalsBag::getInstance()->set('oauth_password_grant', $this->passwordGrantSetting);
    }

    /**
     * @return array<string, array{'staff'|'patient', ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingUuidProvider(): array
    {
        $allZero = str_repeat(chr(0), 16);
        return [
            'staff, null' => ['staff', null],
            'staff, all zero' => ['staff', $allZero],
            'patient, null' => ['patient', null],
            'patient, all zero' => ['patient', $allZero],
        ];
    }

    /** @param 'staff'|'patient' $who */
    #[DataProvider('missingUuidProvider')]
    public function testTheBrowserLoginCapturesTheNewUuid(string $who, ?string $missingUuid): void
    {
        $this->storeUuid($who, $missingUuid);
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('site_id', 'default');
        $session->set('client_id', 'missing-uuid-test');
        CsrfUtils::setupCsrfKey($session);
        $request = HttpRestRequest::create('/oauth2/default/provider/login', 'POST', [
            'username' => $who === 'staff' ? 'admin' : self::PATIENT_LOGIN,
            'password' => self::PASSWORD,
            'email' => self::PATIENT_EMAIL,
            'user_role' => $who === 'staff' ? 'api' : 'portal-api',
            'csrf_token_form' => CsrfUtils::collectCsrfToken($session, 'oauth2'),
        ]);
        // AuthUtils reads the superglobals.
        $request->overrideGlobals();

        $response = (new AuthorizationController($session, $this->kernel(), true))->userLogin($request);

        self::assertSame(Response::HTTP_TEMPORARY_REDIRECT, $response->getStatusCode(), strip_tags((string) $response->getBody()));
        self::assertSame($this->createdUuid($who), $session->get('user_uuid'));
        self::assertSame($who, $session->get('user_identity_type'));
        self::assertSame($who === 'staff', is_int($session->get('user_token_version')));
    }

    /** @param 'staff'|'patient' $who */
    #[DataProvider('missingUuidProvider')]
    public function testThePasswordGrantCanSaveATokenForTheNewUuid(string $who, ?string $missingUuid): void
    {
        $this->storeUuid($who, $missingUuid);
        $savedFor = null;
        $tokens = self::createStub(AccessTokenRepositoryInterface::class);
        $tokens->method('getNewToken')->willReturnCallback(
            static function (ClientEntityInterface $client, array $scopes, ?string $userIdentifier): AccessTokenEntity {
                $token = new AccessTokenEntity();
                $token->setClient($client);
                $token->setUserIdentifier($userIdentifier);
                return $token;
            }
        );
        $tokens->method('persistNewAccessToken')->willReturnCallback(
            static function (AccessTokenEntityInterface $token) use (&$savedFor): void {
                $user = $token->getUserIdentifier();
                self::assertIsString($user);
                // Throws when nothing was captured for this user.
                UserTokenVersionGuard::runUnlessRevoked($user, static function () use ($user, &$savedFor): void {
                    $savedFor = $user;
                });
            }
        );
        $client = new ClientEntity();
        $client->setIdentifier('missing-uuid-test');
        $client->setIsConfidential(true);
        $client->setIsEnabled(true);
        $client->setGrantTypes(['password']);
        $client->setTokenVersion(0);
        $clients = self::createStub(ClientRepositoryInterface::class);
        $clients->method('getClientEntity')->willReturn($client);
        $clients->method('validateClient')->willReturn(true);
        $scopes = self::createStub(ScopeRepositoryInterface::class);
        $scopes->method('finalizeScopes')->willReturn([]);
        $refreshTokens = self::createStub(RefreshTokenRepositoryInterface::class);
        $refreshTokens->method('getNewRefreshToken')->willReturn(null);
        $grant = new CustomPasswordGrant(self::createStub(SessionInterface::class), new UserRepository('https://openemr.example/apis/default/fhir'), $refreshTokens, new NullLogger());
        $grant->setAccessTokenRepository($tokens);
        $grant->setClientRepository($clients);
        $grant->setScopeRepository($scopes);
        $grant->setPrivateKey(self::createStub(CryptKey::class));

        $grant->respondToAccessTokenRequest(
            (new ServerRequest('POST', 'https://openemr.example/oauth2/default/token'))->withParsedBody([
                'client_id' => 'missing-uuid-test',
                'client_secret' => 'secret',
                'user_role' => $who === 'staff' ? 'users' : 'patient',
                'username' => $who === 'staff' ? 'admin' : self::PATIENT_LOGIN,
                'password' => self::PASSWORD,
                'email' => self::PATIENT_EMAIL,
            ]),
            self::createStub(ResponseTypeInterface::class),
            new DateInterval('PT1H')
        );

        self::assertSame($this->createdUuid($who), $savedFor);
    }

    private function kernel(): OEHttpKernel
    {
        $dispatcher = new EventDispatcher();
        $kernel = new OEHttpKernel($dispatcher, self::createStub(ControllerResolverInterface::class));
        $globals = OEGlobalsBag::getInstance();
        $kernel->getGlobalsBag()->set('site_addr_oath', 'https://openemr.example');
        $kernel->getGlobalsBag()->set('kernel', new Kernel($globals->getProjectDir(), $globals->getWebRoot(), $dispatcher));
        return $kernel;
    }

    /** @param 'staff'|'patient' $who */
    private function storedUuid(string $who): mixed
    {
        return $who === 'staff'
            ? QueryUtils::fetchSingleValue('SELECT uuid FROM users WHERE username = ?', 'uuid', ['admin'])
            : QueryUtils::fetchSingleValue('SELECT uuid FROM patient_data WHERE pid = ?', 'uuid', [self::PATIENT_PID]);
    }

    /** @param 'staff'|'patient' $who */
    private function storeUuid(string $who, mixed $uuid): void
    {
        $who === 'staff'
            ? QueryUtils::sqlStatementThrowException('UPDATE users SET uuid = ? WHERE username = ?', [$uuid, 'admin'])
            : QueryUtils::sqlStatementThrowException('UPDATE patient_data SET uuid = ? WHERE pid = ?', [$uuid, self::PATIENT_PID]);
    }

    /** @param 'staff'|'patient' $who */
    private function createdUuid(string $who): string
    {
        $uuid = $this->storedUuid($who);
        self::assertIsString($uuid);
        self::assertNotSame(str_repeat(chr(0), 16), $uuid);
        return UuidRegistry::uuidToString($uuid);
    }
}
