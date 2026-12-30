<?php

/**
 * Every grant issues tokens under the token version stored before the client authenticated.
 *
 * Each case revokes the client's tokens right after its credentials are checked, as replacing a
 * client secret would. A grant that read the version later would save tokens past that revocation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Common\Auth\OpenIDConnect\Grant;

use DateInterval;
use GuzzleHttp\Psr7\ServerRequest;
use Lcobucci\JWT\Token;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AbstractGrant;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\AccessTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\UserEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomAuthCodeGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomPasswordGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomRefreshTokenGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserRepository;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class GrantTokenVersionTest extends TestCase
{
    use CryptTrait;

    private const CLIENT_ID = 'grant-token-version-client';
    private const VERSION_AT_START = 7;

    private int $storedVersion = self::VERSION_AT_START;
    private string $userUuid;
    private int $userId;

    protected function setUp(): void
    {
        $this->setEncryptionKey('grant-token-version-test-key');
        // The refresh grant checks the version against the stored client before League saves anything.
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO oauth_clients (client_id, client_name, token_version) VALUES (?, ?, ?)',
            [self::CLIENT_ID, 'Grant token version test', self::VERSION_AT_START]
        );
        $this->userUuid = Uuid::uuid4()->toString();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users (username, uuid, user_token_version) VALUES (?, ?, ?)',
            ['granttestuser', UuidRegistry::uuidToBytes($this->userUuid), self::VERSION_AT_START]
        );
        $lastInsertId = QueryUtils::fetchSingleValue('SELECT LAST_INSERT_ID() AS id', 'id');
        assert(is_numeric($lastInsertId));
        $this->userId = (int) $lastInsertId;
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM oauth_clients WHERE client_id = ?', [self::CLIENT_ID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$this->userId]);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function grantProvider(): array
    {
        return [
            'authorization_code with a secret' => ['authorization_code', false],
            'authorization_code with a signed assertion' => ['authorization_code', true],
            'client_credentials with a signed assertion' => ['client_credentials', true],
            'password with a secret' => ['password', false],
            'refresh_token with a secret' => ['refresh_token', false],
            'refresh_token with a signed assertion' => ['refresh_token', true],
        ];
    }

    #[DataProvider('grantProvider')]
    public function testTheTokenCarriesTheVersionFromBeforeAuthentication(string $grantType, bool $usesAssertion): void
    {
        $grant = $this->grant($grantType, $usesAssertion);
        $savedVersion = null;
        $tokens = self::createStub(AccessTokenRepositoryInterface::class);
        $tokens->method('getNewToken')->willReturnCallback(static function (ClientEntityInterface $client): AccessTokenEntity {
            $token = new AccessTokenEntity();
            $token->setClient($client);
            return $token;
        });
        $tokens->method('persistNewAccessToken')->willReturnCallback(
            static function (AccessTokenEntityInterface $token) use (&$savedVersion): never {
                $client = $token->getClient();
                self::assertInstanceOf(ClientEntity::class, $client);
                $savedVersion = $client->getTokenVersion();
                throw new \DomainException('The token reached the repository');
            }
        );
        $scopes = self::createStub(ScopeRepositoryInterface::class);
        $scopes->method('finalizeScopes')->willReturn([]);
        $grant->setAccessTokenRepository($tokens);
        $grant->setClientRepository($this->clientRepository($grantType));
        $grant->setScopeRepository($scopes);
        $grant->setPrivateKey(self::createStub(CryptKey::class));
        $grant->setEncryptionKey('grant-token-version-test-key');

        try {
            $grant->respondToAccessTokenRequest($this->request($grantType), self::createStub(ResponseTypeInterface::class), new DateInterval('PT1H'));
            // @codeCoverageIgnoreStart
            // Defensive — reached only when the test fails, which is not exercised in normal CI.
            self::fail('No token was issued');
            // @codeCoverageIgnoreEnd
        } catch (\DomainException) {
            self::assertGreaterThan(self::VERSION_AT_START, $this->storedVersion, 'The revocation never happened');
            self::assertSame(self::VERSION_AT_START, $savedVersion);
        }
    }

    public function testARequestWithAMalformedClientIdIsRefused(): void
    {
        $clients = self::createStub(ClientRepositoryInterface::class);
        $clients->method('validateClient')->willReturn(false);
        $grant = $this->grant('password', false);
        $grant->setClientRepository($clients);

        $this->expectExceptionObject(OAuthServerException::invalidClient($this->request('password')));
        $grant->respondToAccessTokenRequest(
            $this->request('password')->withParsedBody(['client_id' => ['an', 'array']]),
            self::createStub(ResponseTypeInterface::class),
            new DateInterval('PT1H')
        );
    }

    public function testTheRefreshGrantNeedsARepositoryThatCanLockTokens(): void
    {
        $grant = new CustomRefreshTokenGrant(self::createStub(RefreshTokenRepositoryInterface::class));
        $grant->setAccessTokenRepository(self::createStub(AccessTokenRepositoryInterface::class));
        $grant->setClientRepository($this->clientRepository('refresh_token'));
        $grant->setEncryptionKey('grant-token-version-test-key');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The refresh token grant needs a repository that can lock tokens');
        $grant->respondToAccessTokenRequest($this->request('refresh_token'), self::createStub(ResponseTypeInterface::class), new DateInterval('PT1H'));
    }

    private function grant(string $grantType, bool $usesAssertion): AbstractGrant
    {
        $session = self::createStub(SessionInterface::class);
        $refreshTokens = self::createStub(RefreshTokenRepository::class);
        $refreshTokens->method('isRefreshTokenRevoked')->willReturn(false);
        $refreshTokens->method('lockUnrevoked')->willReturn(true);
        $assertions = self::createStub(JWTClientAuthenticationService::class);
        $assertions->method('hasJWTClientAssertion')->willReturn($usesAssertion);
        $assertions->method('extractClientIdFromJWT')->willReturn(self::CLIENT_ID);
        $assertions->method('validateJWTClientAssertion')->willReturnCallback(function (): Token {
            // This records the assertion's jti, which a later rollback must not undo.
            self::assertFalse(QueryUtils::isInTransaction());
            $this->storedVersion++;
            return self::createStub(Token::class);
        });
        switch ($grantType) {
            case 'authorization_code':
                $authCodes = self::createStub(AuthCodeRepositoryInterface::class);
                $authCodes->method('isAuthCodeRevoked')->willReturn(false);
                $grant = new CustomAuthCodeGrant($authCodes, $refreshTokens, new DateInterval('PT1M'), []);
                $grant->setJWTAuthenticationService($assertions);
                return $grant;
            case 'client_credentials':
                $users = self::createStub(UserService::class);
                $users->method('getSystemUser')->willReturn(['uuid' => $this->userUuid]);
                $grant = new CustomClientCredentialsGrant($session);
                $grant->setUserService($users);
                $grant->setJWTAuthenticationService($assertions);
                return $grant;
            case 'password':
                $user = new UserEntity();
                $user->setIdentifier($this->userUuid);
                $users = self::createStub(UserRepository::class);
                $users->method('getCustomUserEntityByUserCredentials')->willReturn($user);
                return new CustomPasswordGrant($session, $users, $refreshTokens, new NullLogger());
            default:
                $grant = new CustomRefreshTokenGrant($refreshTokens);
                $grant->setJWTAuthenticationService($assertions);
                return $grant;
        }
    }

    private function clientRepository(string $grantType): ClientRepositoryInterface
    {
        $clients = self::createStub(ClientRepositoryInterface::class);
        $clients->method('getClientEntity')->willReturnCallback(function () use ($grantType): ClientEntity {
            $client = new ClientEntity();
            $client->setIdentifier(self::CLIENT_ID);
            $client->setIsConfidential(true);
            $client->setIsEnabled(true);
            $client->setGrantTypes([$grantType]);
            $client->setTokenVersion($this->storedVersion);
            return $client;
        });
        $clients->method('validateClient')->willReturnCallback(function (): bool {
            $this->storedVersion++;
            return true;
        });
        return $clients;
    }

    private function request(string $grantType): ServerRequest
    {
        $expiry = time() + 3600;
        $body = [
            'client_id' => self::CLIENT_ID,
            'client_secret' => 'secret',
        ];
        $body += match ($grantType) {
            'authorization_code' => ['code' => $this->encrypt(Json::encode([
                'auth_code_id' => 'code',
                'client_id' => self::CLIENT_ID,
                'expire_time' => $expiry,
                'redirect_uri' => null,
                'scopes' => [],
                'user_id' => $this->userUuid,
            ]))],
            'password' => ['username' => 'granttestuser', 'password' => 'password', 'user_role' => 'users'],
            'refresh_token' => ['refresh_token' => $this->encrypt(Json::encode([
                'access_token_id' => 'access',
                'client_id' => self::CLIENT_ID,
                'expire_time' => $expiry,
                'refresh_token_id' => 'refresh',
                'scopes' => [],
                'user_id' => $this->userUuid,
            ]))],
            default => [],
        };
        return (new ServerRequest('POST', 'https://openemr.example/oauth2/default/token'))->withParsedBody($body);
    }
}
