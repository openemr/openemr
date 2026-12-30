<?php

/**
 * A token request racing the revocation of all of a user's tokens, in both orders, with each
 * side on its own database connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 MR. Cyber Pulse
 * @author    Harsh Saini (mrcyberharsh)
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\OpenIDConnect\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\AccessTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\RefreshTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class UserTokenRevocationRaceTest extends TestCase
{
    private string $clientId;
    private string $userUuid;
    private int $userId;
    private Connection $other;

    protected function setUp(): void
    {
        $this->clientId = 'test-user-token-race-' . Uuid::uuid4()->toString();
        $this->userUuid = Uuid::uuid4()->toString();
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO oauth_clients (
                client_id,
                client_name,
                redirect_uri,
                scope,
                is_confidential,
                is_enabled,
                client_role
            )
            VALUES (
                ?,
                'User token revocation race test',
                'https://app.example/callback',
                'openid api:oemr',
                1,
                1,
                'user'
            )
            SQL,
            [$this->clientId]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users (username, uuid, user_token_version) VALUES (?, ?, 0)',
            ['usertokentest', UuidRegistry::uuidToBytes($this->userUuid)]
        );
        $lastInsertId = QueryUtils::fetchSingleValue('SELECT LAST_INSERT_ID() AS id', 'id');
        assert(is_numeric($lastInsertId));
        $this->userId = (int) $lastInsertId;
        $this->other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
        // A statement that has to wait for a lock fails after a second.
        $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        $this->other->close();
        UserTokenVersionGuard::clearCapture($this->userUuid);
        QueryUtils::sqlStatementThrowException('DELETE FROM api_token WHERE client_id = ?', [$this->clientId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM api_refresh_token WHERE client_id = ?', [$this->clientId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM oauth_clients WHERE client_id = ?', [$this->clientId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$this->userId]);
    }

    /**
     * @return array<string, array{'api_token'|'api_refresh_token'}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function tokenTableProvider(): array
    {
        return [
            'access token' => ['api_token'],
            'refresh token' => ['api_refresh_token'],
        ];
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    #[DataProvider('tokenTableProvider')]
    public function testARevocationThatCommitsFirstKeepsTheTokenFromBeingSaved(string $table): void
    {
        $client = $this->authenticatedClient();

        // Capture user version before revocation.
        UserTokenVersionGuard::capture($this->userUuid, 'staff');

        // Revoke all of the user's tokens and commit first.
        (new RevocationProcess('user', $this->clientId, $this->userUuid))->finish();

        $this->assertRefused($table, $client);
        self::assertSame(0, $this->countTokens($table, 0));

        // Clear capture and re-save: new capture reads the bumped version, so save succeeds.
        UserTokenVersionGuard::clearCapture($this->userUuid);
        $this->saveToken($table, $this->authenticatedClient());
        self::assertSame(1, $this->countTokens($table, 0));
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    #[DataProvider('tokenTableProvider')]
    public function testATokenSavedFirstIsRevokedByTheWaitingRevocation(string $table): void
    {
        $client = $this->authenticatedClient();

        // Capture version before saving token inside outer transaction.
        UserTokenVersionGuard::capture($this->userUuid, 'staff');

        $revocation = QueryUtils::inOuterTransaction(function () use ($table, $client): RevocationProcess {
            $this->saveToken($table, $client);
            $revocation = new RevocationProcess('user', $this->clientId, $this->userUuid);
            $revocation->waitUntilBlocked($this->other);
            return $revocation;
        });
        $revocation->finish();

        // Token saved first is revoked by waiting revocation.
        self::assertSame(0, $this->countTokens($table, 0));
        self::assertSame(1, $this->countTokens($table, 1));
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    #[DataProvider('tokenTableProvider')]
    public function testASaveWaitsForAnUncommittedRevocation(string $table): void
    {
        $client = $this->authenticatedClient();

        // Capture version before uncommitted revocation.
        UserTokenVersionGuard::capture($this->userUuid, 'staff');

        $this->other->beginTransaction();
        $this->other->executeStatement(
            'UPDATE users SET user_token_version = user_token_version + 1 WHERE uuid = ?',
            [UuidRegistry::uuidToBytes($this->userUuid)]
        );

        $timeout = QueryUtils::fetchSingleValue('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', 'seconds');
        self::assertIsNumeric($timeout);
        QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->saveToken($table, $client);
            // @codeCoverageIgnoreStart
            // Defensive — reached only when the test fails, which is not exercised in normal CI.
            self::fail('The save did not wait for the revocation');
            // @codeCoverageIgnoreEnd
        } catch (SqlQueryException) {
            // The wait timed out. A save that hadn't waited would have seen the old version and succeeded.
            self::assertSame(0, $this->countTokens($table, 0));
        } finally {
            QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = ' . (int) $timeout);
        }
        $this->other->commit();

        self::assertSame(0, $this->countTokens($table, 0));
    }

    public function testNoTokenIsSavedForAUserNotReadFromTheDatabase(): void
    {
        $this->expectException(OAuthServerException::class);
        UserTokenVersionGuard::capture('00000000-0000-0000-0000-000000000000', 'staff');
    }

    private function authenticatedClient(): ClientEntity
    {
        $client = (new ClientRepository())->getClientEntity($this->clientId);
        self::assertInstanceOf(ClientEntity::class, $client);
        return $client;
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    private function assertRefused(string $table, ClientEntity $client): void
    {
        try {
            $this->saveToken($table, $client);
        } catch (OAuthServerException $exception) {
            self::assertSame('invalid_grant', $exception->getErrorType());
            return;
        }
        // @codeCoverageIgnoreStart
        // Defensive — reached only when the test fails, which is not exercised in normal CI.
        self::fail('The token was saved');
        // @codeCoverageIgnoreEnd
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    private function saveToken(string $table, ClientEntity $client): void
    {
        // Capture user version before saving, simulating token issuance after sign-in.
        UserTokenVersionGuard::capture($this->userUuid, 'staff');

        $expiry = new DateTimeImmutable('+1 hour');
        // A stub, because casting the real entity to a string signs it with the site's key.
        $accessToken = self::createStub(AccessTokenEntity::class);
        $accessToken->method('getIdentifier')->willReturn(bin2hex(random_bytes(32)));
        $accessToken->method('getExpiryDateTime')->willReturn($expiry);
        $accessToken->method('getClient')->willReturn($client);
        $accessToken->method('getScopes')->willReturn([]);
        $accessToken->method('getUserIdentifier')->willReturn($this->userUuid);
        if ($table === 'api_token') {
            $repository = new AccessTokenRepository(self::createStub(ServerConfig::class), self::createStub(SessionInterface::class));
            $repository->persistNewAccessToken($accessToken);
            return;
        }
        $refreshToken = new RefreshTokenEntity();
        $refreshToken->setIdentifier(bin2hex(random_bytes(32)));
        $refreshToken->setExpiryDateTime($expiry);
        $refreshToken->setAccessToken($accessToken);
        (new RefreshTokenRepository())->persistNewRefreshToken($refreshToken);
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    private function countTokens(string $table, int $revoked): int
    {
        $sql = match ($table) {
            'api_token' => 'SELECT COUNT(*) AS token_count FROM api_token WHERE client_id = ? AND revoked = ?',
            'api_refresh_token' => 'SELECT COUNT(*) AS token_count FROM api_refresh_token WHERE client_id = ? AND revoked = ?',
        };
        $count = QueryUtils::fetchSingleValue($sql, 'token_count', [$this->clientId, $revoked]);
        self::assertIsNumeric($count);
        return (int) $count;
    }
}
