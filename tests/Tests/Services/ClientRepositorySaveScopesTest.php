<?php

/**
 * ClientRepository::saveScopes against the database: the stored scope list, and token revocation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class ClientRepositorySaveScopesTest extends TestCase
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
