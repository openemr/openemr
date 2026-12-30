<?php

/**
 * A refresh racing a revocation of the token it uses, in both orders, with each side on its own
 * database connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\OpenIDConnect\Grant;

use Closure;
use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomRefreshTokenGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\Tests\Services\Common\Auth\OpenIDConnect\Repositories\RevocationProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class RefreshTokenRevocationRaceTest extends TestCase
{
    use CryptTrait;

    private const ENCRYPTION_KEY = 'refresh-token-revocation-race-test';
    private const PRIVATE_KEY = __DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-private.key';

    private string $clientId;
    private string $otherClientId;
    private string $userUuid;
    private int $userId;
    private string $accessTokenId;
    private string $refreshTokenId;
    private Connection $other;

    protected function setUp(): void
    {
        $this->setEncryptionKey(self::ENCRYPTION_KEY);
        $this->clientId = 'test-refresh-race-' . Uuid::uuid4()->toString();
        $this->otherClientId = $this->clientId . '-other';
        $this->userUuid = Uuid::uuid4()->toString();
        $this->accessTokenId = bin2hex(random_bytes(32)) . 'f';
        $this->refreshTokenId = bin2hex(random_bytes(32)) . 'f';
        $this->createClient($this->clientId);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users (username, uuid, user_token_version) VALUES (?, ?, 0)',
            ['refreshracetest', UuidRegistry::uuidToBytes($this->userUuid)]
        );
        $lastInsertId = QueryUtils::fetchSingleValue('SELECT LAST_INSERT_ID() AS id', 'id');
        assert(is_numeric($lastInsertId));
        $this->userId = (int) $lastInsertId;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO api_token (client_id, user_id, token, expiry) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))',
            [$this->clientId, $this->userUuid, $this->accessTokenId]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO api_refresh_token (client_id, user_id, token, expiry) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))',
            [$this->clientId, $this->userUuid, $this->refreshTokenId]
        );
        $this->other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
    }

    protected function tearDown(): void
    {
        $this->other->close();
        foreach ([$this->clientId, $this->otherClientId] as $clientId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM api_token WHERE client_id = ?', [$clientId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM api_refresh_token WHERE client_id = ?', [$clientId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM oauth_clients WHERE client_id = ?', [$clientId]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$this->userId]);
    }

    /**
     * @return array<string, array{'client'|'user'|'user and client'|'token'}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function revocationProvider(): array
    {
        return [
            'the refresh token alone' => ['token'],
            "all of the client's tokens" => ['client'],
            "all of the user's tokens" => ['user'],
            "the user's tokens for the client" => ['user and client'],
        ];
    }

    /** @param 'client'|'user'|'user and client'|'token' $what */
    #[DataProvider('revocationProvider')]
    public function testARevocationAfterTheFirstCheckStopsTheRefresh(string $what): void
    {
        $this->assertRefused(afterFirstCheck: function () use ($what): void {
            $this->revocation($what)->finish();
        });

        self::assertSame(0, $this->countLive('api_refresh_token'));
        // Revoking a refresh token alone leaves the access token it came with.
        self::assertSame($what === 'token' ? 1 : 0, $this->countLive('api_token'));
    }

    /**
     * League's last check of the old token and its own revocation of it are separate statements.
     * Only the lock that the grant takes keeps another revocation from landing between them.
     *
     * @param 'client'|'user'|'user and client'|'token' $what
     */
    #[DataProvider('revocationProvider')]
    public function testARevocationAfterTheLastCheckWaitsForTheRefresh(string $what): void
    {
        $revocation = null;
        $this->refresh(afterLastCheck: function () use ($what, &$revocation): void {
            $revocation = $this->revocation($what);
            $revocation->waitUntilBlocked($this->other);
        });
        self::assertInstanceOf(RevocationProcess::class, $revocation);
        $revocation->finish();

        self::assertSame(2, $this->countAll('api_refresh_token'), 'The refresh should have saved a replacement');
        // Revoking the old refresh token alone doesn't reach the tokens that already replaced it.
        $live = $what === 'token' ? 1 : 0;
        self::assertSame($live, $this->countLive('api_refresh_token'));
        self::assertSame($live, $this->countLive('api_token'));
    }

    public function testARefreshTokenIsUsedOnlyOnceByConcurrentRefreshes(): void
    {
        $this->assertRefused(afterFirstCheck: function (): void {
            $this->refresh();
        });

        self::assertSame(1, $this->countLive('api_refresh_token'));
        self::assertSame(1, $this->countLive('api_token'));
    }

    public function testLockingARefreshTokenNeedsATransaction(): void
    {
        $this->expectException(\LogicException::class);
        (new RefreshTokenRepository())->lockUnrevoked($this->refreshTokenId);
    }

    /**
     * MariaDB locks the gap before a row that it finds by token value.
     */
    public function testARefreshLeavesOthersFreeToSaveTokensThatSortNextToItsOwn(): void
    {
        // Each sorts just before an old token, with nothing between them.
        $this->other->executeStatement('SET innodb_lock_wait_timeout = 1');
        $this->refresh(beforeSave: function (): void {
            $this->other->insert('api_refresh_token', ['client_id' => $this->clientId, 'token' => $this->previousToken($this->refreshTokenId)]);
            $this->other->insert('api_token', ['client_id' => $this->clientId, 'token' => $this->previousToken($this->accessTokenId)]);
        });

        self::assertSame(3, $this->countAll('api_refresh_token'));
        self::assertSame(3, $this->countAll('api_token'));
    }

    /**
     * @return array<string, array{'client'|'user'|'user and client', 'api_token'|'api_refresh_token'}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function busyTableProvider(): array
    {
        return [
            'a client with many access tokens' => ['client', 'api_token'],
            'a client with many refresh tokens' => ['client', 'api_refresh_token'],
            'a user with many access tokens' => ['user', 'api_token'],
            'a user with many refresh tokens' => ['user', 'api_refresh_token'],
            'a user with many access tokens for one client' => ['user and client', 'api_token'],
            'a user with many refresh tokens for one client' => ['user and client', 'api_refresh_token'],
        ];
    }

    /**
     * If the revocation touched rows other than its own it would wait for the refresh here, and
     * the two could deadlock.
     *
     * @param 'client'|'user'|'user and client' $what
     * @param 'api_token'|'api_refresh_token' $busyTable
     */
    #[DataProvider('busyTableProvider')]
    public function testARevocationDoesNotWaitForAnUnrelatedRefresh(string $what, string $busyTable): void
    {
        $otherUserUuid = Uuid::uuid4()->toString();
        $this->createClient($this->otherClientId);
        foreach (['api_token', 'api_refresh_token'] as $table) {
            // Enough tokens that the database would scan the whole table if it were free to choose.
            for ($i = 0; $i < ($table === $busyTable ? 200 : 1); $i++) {
                $this->other->insert($table, [
                    'client_id' => $this->otherClientId,
                    'user_id' => $otherUserUuid,
                    'token' => $this->otherClientId . $i,
                ]);
            }
        }

        $this->refresh(beforeSave: function () use ($what, $otherUserUuid): void {
            (new RevocationProcess($what, $this->otherClientId, $otherUserUuid))->finish();
        });

        self::assertSame(0, $this->countLive('api_token', $this->otherClientId));
        self::assertSame(0, $this->countLive('api_refresh_token', $this->otherClientId));
        self::assertSame(1, $this->countLive('api_token'));
        self::assertSame(1, $this->countLive('api_refresh_token'));
    }

    public function testAFailedRefreshLeavesTheOldTokensUsable(): void
    {
        try {
            $this->refresh(beforeSave: static function (): never {
                throw new \DomainException('Saving failed');
            });
            // @codeCoverageIgnoreStart
            // Defensive — reached only when the test fails, which is not exercised in normal CI.
            self::fail('The refresh should have failed');
            // @codeCoverageIgnoreEnd
        } catch (\DomainException) {
            self::assertFalse(QueryUtils::isInTransaction());
        }

        self::assertSame(1, $this->countLive('api_refresh_token'));
        self::assertSame(1, $this->countLive('api_token'));
        $this->refresh();
    }

    private function createClient(string $clientId): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO oauth_clients (
                client_id,
                client_name,
                redirect_uri,
                scope,
                grant_types,
                is_confidential,
                is_enabled,
                client_role
            )
            VALUES (
                ?,
                'Refresh race test',
                'https://app.example/callback',
                'openid api:oemr',
                'refresh_token',
                0,
                1,
                'user'
            )
            SQL,
            [$clientId]
        );
    }

    /** @param 'client'|'user'|'user and client'|'token' $what */
    private function revocation(string $what): RevocationProcess
    {
        return new RevocationProcess($what, $this->clientId, $this->userUuid, $this->refreshTokenId);
    }

    /** @param Closure(): void $afterFirstCheck */
    private function assertRefused(Closure $afterFirstCheck): void
    {
        try {
            $this->refresh(afterFirstCheck: $afterFirstCheck);
        } catch (OAuthServerException) {
            return;
        }
        // @codeCoverageIgnoreStart
        // Defensive — reached only when the test fails, which is not exercised in normal CI.
        self::fail('The refresh saved new tokens');
        // @codeCoverageIgnoreEnd
    }

    /**
     * @param ?Closure(): void $afterFirstCheck runs once League has first found the old token unrevoked
     * @param ?Closure(): void $afterLastCheck runs once League has checked it again, just before revoking it
     * @param ?Closure(): void $beforeSave runs just before the new access token is saved
     */
    private function refresh(?Closure $afterFirstCheck = null, ?Closure $afterLastCheck = null, ?Closure $beforeSave = null): void
    {
        $refreshTokens = new class ([$afterFirstCheck, $afterLastCheck]) extends RefreshTokenRepository {
            /** @param list<?Closure(): void> $afterChecks one for each check, in order */
            public function __construct(private array $afterChecks)
            {
                parent::__construct();
            }

            public function isRefreshTokenRevoked($tokenId): bool
            {
                $revoked = parent::isRefreshTokenRevoked($tokenId);
                $hook = array_shift($this->afterChecks);
                if ($hook !== null) {
                    $hook();
                }
                return $revoked;
            }
        };
        $serverConfig = self::createStub(ServerConfig::class);
        $serverConfig->method('getOauthAuthorizationUrl')->willReturn('https://openemr.example/oauth2/default');
        $accessTokens = new class ($serverConfig, self::createStub(SessionInterface::class), $beforeSave) extends AccessTokenRepository {
            public function __construct(ServerConfig $serverConfig, SessionInterface $session, private readonly ?Closure $beforeSave)
            {
                parent::__construct($serverConfig, $session);
            }

            public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
            {
                if ($this->beforeSave !== null) {
                    ($this->beforeSave)();
                }
                parent::persistNewAccessToken($accessTokenEntity);
            }
        };
        $grant = new CustomRefreshTokenGrant($refreshTokens);
        $grant->setAccessTokenRepository($accessTokens);
        $grant->setClientRepository(new ClientRepository());
        $grant->setScopeRepository(self::createStub(ScopeRepositoryInterface::class));
        $grant->setPrivateKey(new CryptKey(self::PRIVATE_KEY, null, false));
        $grant->setEncryptionKey(self::ENCRYPTION_KEY);
        // As League's AuthorizationServer sets it by default.
        $grant->revokeRefreshTokens(true);

        $grant->respondToAccessTokenRequest(
            (new ServerRequest('POST', 'https://openemr.example/oauth2/default/token'))->withParsedBody([
                'client_id' => $this->clientId,
                'refresh_token' => $this->encrypt(Json::encode([
                    'access_token_id' => $this->accessTokenId,
                    'client_id' => $this->clientId,
                    'expire_time' => time() + 3600,
                    'refresh_token_id' => $this->refreshTokenId,
                    'scopes' => [],
                    'user_id' => $this->userUuid,
                ])),
            ]),
            self::createStub(ResponseTypeInterface::class),
            new DateInterval('PT1H')
        );
    }

    /** @param string $token must not end in 0 */
    private function previousToken(string $token): string
    {
        return substr($token, 0, -1) . dechex((int) hexdec(substr($token, -1)) - 1);
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    private function countLive(string $table, ?string $clientId = null): int
    {
        return $this->tokenCount(match ($table) {
            'api_token' => 'SELECT COUNT(*) AS token_count FROM api_token WHERE client_id = ? AND revoked = 0',
            'api_refresh_token' => 'SELECT COUNT(*) AS token_count FROM api_refresh_token WHERE client_id = ? AND revoked = 0',
        }, $clientId ?? $this->clientId);
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    private function countAll(string $table): int
    {
        return $this->tokenCount(match ($table) {
            'api_token' => 'SELECT COUNT(*) AS token_count FROM api_token WHERE client_id = ?',
            'api_refresh_token' => 'SELECT COUNT(*) AS token_count FROM api_refresh_token WHERE client_id = ?',
        }, $this->clientId);
    }

    private function tokenCount(string $sql, string $clientId): int
    {
        $count = QueryUtils::fetchSingleValue($sql, 'token_count', [$clientId]);
        self::assertIsNumeric($count);
        return (int) $count;
    }
}
