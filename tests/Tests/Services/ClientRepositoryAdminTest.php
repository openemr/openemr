<?php

/**
 * Database tests for OAuth client administration and token revocation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use DomainException;
use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use OpenEMR\Common\Auth\OpenIDConnect\ClientGrantTypePolicy;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class ClientRepositoryAdminTest extends TestCase
{
    private const REGISTERED = ['openid', 'api:oemr', 'user/Patient.read'];

    private string $clientId;
    private string $otherClientId;

    protected function setUp(): void
    {
        $this->clientId = 'test-save-scopes-' . Uuid::uuid4()->toString();
        $this->otherClientId = 'test-save-scopes-other-' . Uuid::uuid4()->toString();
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
                VALUES (?, ?, ?, ?, 1, 1, 'user')
                SQL,
                [$clientId, 'ClientRepository saveScopes test', 'https://app.example/callback', implode(' ', self::REGISTERED)]
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO api_token (client_id, token, expiry, revoked) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 0)',
                [$clientId, bin2hex(random_bytes(32))]
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO api_refresh_token (client_id, token, expiry, revoked) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 0)',
                [$clientId, bin2hex(random_bytes(32))]
            );
        }
    }

    protected function tearDown(): void
    {
        foreach ([$this->clientId, $this->otherClientId] as $clientId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM api_token WHERE client_id = ?', [$clientId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM api_refresh_token WHERE client_id = ?', [$clientId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM oauth_clients WHERE client_id = ?', [$clientId]);
        }
    }

    private function reload(ClientRepository $repository): ClientEntity
    {
        $client = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($client);
        return $client;
    }

    public function testGrantSaveRejectsASecondEditFromTheSameVersion(): void
    {
        $repository = new ClientRepository();
        $client = $this->reload($repository);
        $version = ClientGrantTypePolicy::selectionVersion($client->getGrantTypes());
        self::assertTrue($repository->saveAdminGrantTypes($client, $version, ['authorization_code']));
        self::assertFalse($repository->saveAdminGrantTypes($client, $version, ['password']));
        $stored = $this->reload($repository);
        self::assertSame(['authorization_code'], (new ClientGrantTypePolicy())->allowedGrantTypes($stored->getGrantTypes()));
    }

    /**
     * @return array<string, array{bool, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingClientCredentialsRequirements(): array
    {
        return [
            'public client' => [false, 'https://app.example/keys', 'system/Patient.read'],
            'no keys' => [true, null, 'system/Patient.read'],
            'no system scope' => [true, 'https://app.example/keys', 'user/Patient.read'],
        ];
    }

    #[DataProvider('missingClientCredentialsRequirements')]
    public function testClientCredentialsRequiresAllPrerequisites(bool $confidential, ?string $keys, string $scope): void
    {
        $repository = new ClientRepository();
        $client = $this->reload($repository);
        $original = $client->getGrantTypes();
        QueryUtils::sqlStatementThrowException(
            'UPDATE oauth_clients SET is_confidential = ?, jwks_uri = ?, scope = ? WHERE client_id = ?',
            [(int) $confidential, $keys, $scope, $this->clientId]
        );
        try {
            $repository->saveAdminGrantTypes($client, ClientGrantTypePolicy::selectionVersion($original), ['client_credentials']);
            self::fail('Expected the missing client credentials requirement to prevent the save.');
        } catch (DomainException) {
            self::assertSame($original, $this->reload($repository)->getGrantTypes());
        }
    }

    public function testConfidentialClientWithKeysAndSystemScopeCanEnableClientCredentials(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE oauth_clients SET jwks_uri = ?, scope = ? WHERE client_id = ?',
            ['https://app.example/keys', 'system/Patient.read', $this->clientId]
        );
        $repository = new ClientRepository();
        $client = $this->reload($repository);
        $version = ClientGrantTypePolicy::selectionVersion($client->getGrantTypes());
        self::assertTrue($repository->saveAdminGrantTypes($client, $version, ['client_credentials']));
        self::assertContains('client_credentials', $this->reload($repository)->getGrantTypes());
    }

    public function testClientWithSystemScopeCannotRemoveItsLastKey(): void
    {
        $repository = new ClientRepository();
        $client = $this->reload($repository);
        $withoutKeys = ClientConnectionSettings::fromClient($client);
        self::assertFalse($withoutKeys->hasKeys());
        $withKeys = new ClientConnectionSettings(
            $withoutKeys->redirectUri,
            $withoutKeys->launchUri,
            'https://app.example/keys',
            '',
        );
        self::assertTrue($repository->saveConnectionSettings($client, $withoutKeys->version(), $withKeys));
        $scopes = [...self::REGISTERED, 'system/Patient.read'];
        self::assertTrue($repository->saveScopes($this->reload($repository), self::REGISTERED, $scopes, false));

        $client = $this->reload($repository);
        self::assertEquals($withKeys, ClientConnectionSettings::fromClient($client));
        self::assertFalse($repository->saveConnectionSettings($client, $withKeys->version(), $withoutKeys));
        self::assertEquals($withKeys, ClientConnectionSettings::fromClient($this->reload($repository)));
    }

    public function testClientWithoutKeysCannotAddSystemScope(): void
    {
        $repository = new ClientRepository();
        $client = $this->reload($repository);
        self::assertFalse(ClientConnectionSettings::fromClient($client)->hasKeys());
        $scopes = [...self::REGISTERED, 'system/Patient.read'];

        self::assertFalse($repository->saveScopes($client, self::REGISTERED, $scopes, false));
        self::assertSame(self::REGISTERED, $client->getScopes());
        self::assertSame(self::REGISTERED, $this->reload($repository)->getScopes());
    }

    public function testStaleConnectionEditPreservesSavedSettings(): void
    {
        $repository = new ClientRepository();
        $client = $this->reload($repository);
        $original = ClientConnectionSettings::fromClient($client);
        $settings = new ClientConnectionSettings(
            'https://app.example/new',
            'https://app.example/launch',
            'https://app.example/keys',
            ''
        );
        self::assertTrue($repository->saveConnectionSettings($client, $original->version(), $settings));
        self::assertFalse($repository->saveConnectionSettings($client, $original->version(), $original));
        self::assertEquals($settings, ClientConnectionSettings::fromClient($this->reload($repository)));
    }

    public function testPublicClientCannotReadAPreviouslyStoredSecret(): void
    {
        $repository = new ClientRepository();
        $this->storeSecret($repository);
        self::assertTrue($repository->hasClientSecret($this->clientId));
        QueryUtils::sqlStatementThrowException(
            'UPDATE oauth_clients SET is_confidential = 0 WHERE client_id = ?',
            [$this->clientId]
        );
        self::assertNull($repository->readClientSecret($this->clientId));
        self::assertFalse($repository->hasClientSecret($this->clientId));
    }

    private function storeSecret(ClientRepository $repository): string
    {
        $secret = $repository->generateClientSecret();
        QueryUtils::sqlStatementThrowException(
            'UPDATE oauth_clients SET client_secret = ? WHERE client_id = ?',
            [$repository->getCryptoGen()->encryptForDatabase($secret), $this->clientId],
            noLog: true
        );
        return $secret;
    }

    public function testConfidentialClientCanReadASecretOnlyWhenStored(): void
    {
        $repository = new ClientRepository();
        self::assertFalse($repository->hasClientSecret($this->clientId));
        self::assertNull($repository->readClientSecret($this->clientId));

        $secret = $this->storeSecret($repository);
        self::assertTrue($repository->hasClientSecret($this->clientId));
        self::assertSame($secret, $repository->readClientSecret($this->clientId));
    }

    public function testAddingAScopeStoresTheListAndLeavesTokensAlone(): void
    {
        $repository = new ClientRepository();
        $client = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($client);

        self::assertTrue($repository->saveScopes($client, self::REGISTERED, ['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'], false));

        $reloaded = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($reloaded);
        self::assertSame(['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'], $reloaded->getScopes());
        self::assertSame($reloaded->getScopes(), $client->getScopes());
        self::assertSame(0, $this->revokedCount('api_token', $this->clientId));
        self::assertSame(0, $this->revokedCount('api_refresh_token', $this->clientId));
    }

    public function testRevokingTokensRevokesOnlyThisClients(): void
    {
        $repository = new ClientRepository();
        $client = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($client);

        self::assertTrue($repository->saveScopes($client, self::REGISTERED, ['openid', 'api:oemr'], true));

        $reloaded = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($reloaded);
        self::assertSame(['openid', 'api:oemr'], $reloaded->getScopes());
        self::assertSame(1, $this->revokedCount('api_token', $this->clientId));
        self::assertSame(1, $this->revokedCount('api_refresh_token', $this->clientId));
        self::assertSame(0, $this->revokedCount('api_token', $this->otherClientId));
        self::assertSame(0, $this->revokedCount('api_refresh_token', $this->otherClientId));
    }

    public function testAClientWithoutAnIdentifierIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        (new ClientRepository())->saveScopes(new ClientEntity(), [], ['openid'], true);
    }

    public function testAnEditStartedFromOtherScopesSavesAndRevokesNothing(): void
    {
        $repository = new ClientRepository();
        $client = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($client);

        self::assertFalse($repository->saveScopes($client, ['openid', 'api:oemr'], ['openid'], true));

        $reloaded = $repository->getClientEntity($this->clientId);
        self::assertNotFalse($reloaded);
        self::assertSame(self::REGISTERED, $reloaded->getScopes());
        self::assertSame(self::REGISTERED, $client->getScopes());
        self::assertSame(0, $this->revokedCount('api_token', $this->clientId));
        self::assertSame(0, $this->revokedCount('api_refresh_token', $this->clientId));
    }

    /** @param 'api_token'|'api_refresh_token' $table */
    private function revokedCount(string $table, string $clientId): int
    {
        $sql = match ($table) {
            'api_token' => 'SELECT COUNT(*) AS revoked_count FROM api_token WHERE client_id = ? AND revoked = 1',
            'api_refresh_token' => 'SELECT COUNT(*) AS revoked_count FROM api_refresh_token WHERE client_id = ? AND revoked = 1',
        };
        $count = QueryUtils::fetchSingleValue($sql, 'revoked_count', [$clientId]);
        self::assertIsNumeric($count);
        return (int) $count;
    }
}
