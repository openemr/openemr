<?php

/**
 * A token request racing the revocation of all of its client's tokens, in both orders, with each
 * side on its own database connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class ClientTokenRevocationRaceTest extends TestCase
{
    private string $clientId;
    private string $otherClientId;
    private Connection $other;

    protected function setUp(): void
    {
        $this->clientId = 'test-token-race-' . Uuid::uuid4()->toString();
        $this->otherClientId = 'test-token-race-other-' . Uuid::uuid4()->toString();
        foreach ([$this->clientId, $this->otherClientId] as $clientId) {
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
                    'Token revocation race test',
                    'https://app.example/callback',
                    'openid api:oemr',
                    1,
                    1,
                    'user'
                )
                SQL,
                [$clientId]
            );
        }
        $this->other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
        // A statement that has to wait for a lock fails after a second.
        $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        $this->other->close();
        foreach ([$this->clientId, $this->otherClientId] as $clientId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM api_token WHERE client_id = ?', [$clientId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM api_refresh_token WHERE client_id = ?', [$clientId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM oauth_clients WHERE client_id = ?', [$clientId]);
        }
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

        (new RevocationProcess('client', $this->clientId))->finish();

        $this->assertRefused($table, $client);
        self::assertSame(0, $this->countTokens($table, 0));

        // A request that starts after the revocation is served.
        $this->saveToken($table, $this->authenticatedClient());
        self::assertSame(1, $this->countTokens($table, 0));
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    #[DataProvider('tokenTableProvider')]
    public function testATokenSavedFirstIsRevokedByTheWaitingRevocation(string $table): void
    {
        $client = $this->authenticatedClient();

        // The outer transaction keeps the save's transaction open while the revocation starts.
        $revocation = QueryUtils::inOuterTransaction(function () use ($table, $client): RevocationProcess {
            $this->saveToken($table, $client);
            $revocation = new RevocationProcess('client', $this->clientId);
            $revocation->waitUntilBlocked($this->other);
            return $revocation;
        });
        $revocation->finish();

        self::assertSame(0, $this->countTokens($table, 0));
        self::assertSame(1, $this->countTokens($table, 1));
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    #[DataProvider('tokenTableProvider')]
    public function testASaveWaitsForAnUncommittedRevocation(string $table): void
    {
        $client = $this->authenticatedClient();
        $this->other->beginTransaction();
        $this->other->executeStatement(
            'UPDATE oauth_clients SET token_version = token_version + 1 WHERE client_id = ?',
            [$this->clientId]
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

        $this->assertRefused($table, $client);
        self::assertSame(0, $this->countTokens($table, 0));
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    #[DataProvider('tokenTableProvider')]
    public function testASaveBlocksNeitherOtherTokenRequestsNorOtherClients(string $table): void
    {
        $client = $this->authenticatedClient();

        $locked = QueryUtils::inOuterTransaction(function () use ($table, $client): array {
            $this->saveToken($table, $client);
            return [
                $this->other->fetchOne('SELECT client_id FROM oauth_clients WHERE client_id = ? LOCK IN SHARE MODE', [$this->clientId]),
                $this->other->fetchOne('SELECT client_id FROM oauth_clients WHERE client_id = ? FOR UPDATE', [$this->otherClientId]),
            ];
        });

        self::assertSame([$this->clientId, $this->otherClientId], $locked);
    }

    public function testNoTokenIsSavedForAClientRemovedDuringTheRequest(): void
    {
        $client = $this->authenticatedClient();
        (new ClientRepository())->remove($client);

        $this->assertRefused('api_token', $client);
    }

    public function testNoTokenIsSavedForAClientNotReadFromTheDatabase(): void
    {
        $client = new ClientEntity();
        $client->setIdentifier($this->clientId);

        $this->expectException(\LogicException::class);
        $this->saveToken('api_token', $client);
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
        $expiry = new DateTimeImmutable('+1 hour');
        // A stub, because casting the real entity to a string signs it with the site's key.
        $accessToken = self::createStub(AccessTokenEntity::class);
        $accessToken->method('getIdentifier')->willReturn(bin2hex(random_bytes(32)));
        $accessToken->method('getExpiryDateTime')->willReturn($expiry);
        $accessToken->method('getClient')->willReturn($client);
        $accessToken->method('getScopes')->willReturn([]);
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
