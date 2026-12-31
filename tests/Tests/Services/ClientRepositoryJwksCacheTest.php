<?php

/**
 * Checks that every ClientRepository write to a client drops the key set cached for its jwks_uri,
 * so an edit to a client takes effect on its next assertion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use OpenEMR\Common\Auth\OpenIDConnect\ClientGrantTypePolicy;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Psr16Cache;

final class ClientRepositoryJwksCacheTest extends TestCase
{
    private const JWKS_URI = 'https://client.example/jwks.json';

    private ?string $clientId = null;

    protected function tearDown(): void
    {
        if ($this->clientId !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM oauth_clients WHERE client_id = ?', [$this->clientId]);
            $this->clientId = null;
        }
    }

    /**
     * @return array<string, array{\Closure(ClientRepository, ClientEntity): void}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function writeProvider(): array
    {
        return [
            'disable' => [static function (ClientRepository $r, ClientEntity $c): void {
                self::assertTrue($r->saveIsEnabled($c, false));
            }],
            'skip EHR launch' => [static function (ClientRepository $r, ClientEntity $c): void {
                self::assertTrue($r->saveSkipEHRLaunchFlow($c, true));
            }],
            'grant types' => [static function (ClientRepository $r, ClientEntity $c): void {
                $r->saveGrantTypes($c, ['client_credentials']);
            }],
            'admin grant types' => [static function (ClientRepository $r, ClientEntity $c): void {
                $version = ClientGrantTypePolicy::selectionVersion($c->getGrantTypes());
                self::assertTrue($r->saveAdminGrantTypes($c, $version, ['authorization_code']));
            }],
            'connection settings' => [static function (ClientRepository $r, ClientEntity $c): void {
                $settings = ClientConnectionSettings::fromClient($c);
                self::assertTrue($r->saveConnectionSettings($c, $settings->version(), $settings));
            }],
            'address book' => [static function (ClientRepository $r, ClientEntity $c): void {
                $r->saveAddressBookUuid($c, null);
            }],
            // A client registered without scopes stores NULL, which matches an empty list.
            'scopes' => [static function (ClientRepository $r, ClientEntity $c): void {
                self::assertTrue($r->saveScopes($c, [], ['system/Patient.read'], false));
            }],
            'remove' => [static function (ClientRepository $r, ClientEntity $c): void {
                $r->remove($c);
            }],
        ];
    }

    /**
     * @param \Closure(ClientRepository, ClientEntity): void $write
     */
    #[DataProvider('writeProvider')]
    public function testAWriteDropsTheCachedKeySet(\Closure $write): void
    {
        $pool = new ArrayAdapter(0, false);
        $cache = new Psr16Cache($pool);
        $this->primeCache($cache);
        self::assertNotSame([], self::storedValues($pool));
        $repository = new ClientRepository($cache);
        $client = $this->insertClient($repository);

        $write($repository, $client);

        self::assertSame([], self::storedValues($pool));
    }

    public function testChangingTheKeySetUriDropsBothCachedSets(): void
    {
        $pool = new ArrayAdapter(0, false);
        $cache = new Psr16Cache($pool);
        $repository = new ClientRepository($cache);
        $client = $this->insertClient($repository);
        $current = ClientConnectionSettings::fromClient($client);
        $newUri = 'https://client.example/new-keys.json';
        $this->primeCache($cache);
        $this->primeCache($cache, $newUri);
        self::assertCount(2, self::storedValues($pool));

        $settings = new ClientConnectionSettings($current->redirectUri, $current->launchUri, $newUri, '');
        self::assertTrue($repository->saveConnectionSettings($client, $current->version(), $settings));
        self::assertSame([], self::storedValues($pool));
    }

    public function testStaleAdminEditsLeaveCachedKeysAlone(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('delete');
        $repository = new ClientRepository($cache);
        $client = $this->insertClient($repository);

        self::assertFalse($repository->saveAdminGrantTypes($client, 'stale', ['password']));
        self::assertFalse($repository->saveConnectionSettings($client, 'stale', ClientConnectionSettings::fromClient($client)));
    }

    public function testACacheThatCannotDeleteIsLogged(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $failure = new CacheException('cache offline');
        $cache->method('delete')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Failed to clear the cached JWKS of a changed client',
                $this->callback(
                    static fn (array $context): bool => $context['jwks_uri'] === self::JWKS_URI
                        && $context['exception'] instanceof JWKValidatorException
                        && $context['exception']->getPrevious() === $failure,
                ),
            );
        $repository = new ClientRepository($cache);
        $client = $this->insertClient($repository);
        $repository->setLogger($logger);

        $repository->saveIsEnabled($client, false);
    }

    private function insertClient(ClientRepository $repository): ClientEntity
    {
        $this->clientId = 'jwks-cache-test-' . Uuid::uuid4()->toString();
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO oauth_clients (
                client_id,
                client_name,
                redirect_uri,
                is_confidential,
                is_enabled,
                client_role,
                jwks_uri
            )
            VALUES (?, ?, ?, 1, 1, 'users', ?)
            SQL,
            [$this->clientId, 'ClientRepository JWKS cache test', 'https://client.example/callback', self::JWKS_URI]
        );
        $client = $repository->getClientEntity($this->clientId);
        self::assertInstanceOf(ClientEntity::class, $client);
        self::assertSame(self::JWKS_URI, $client->getJwksUri());
        return $client;
    }

    private function primeCache(CacheInterface $cache, string $uri = self::JWKS_URI): void
    {
        $keyPair = RsaTestKeyPair::generate();
        $jwks = Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => 'k1', 'n' => $keyPair->modulus, 'e' => $keyPair->exponent],
        ]]);
        $httpClient = $this->createStub(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturn(new Response(200, [], $jwks));
        new JsonWebKeySet($httpClient, $uri, null, new NullLogger(), $cache);
    }

    /**
     * The stored entries; ArrayAdapter also records each miss as a null entry, which this leaves out.
     *
     * @return array<mixed>
     */
    private static function storedValues(ArrayAdapter $pool): array
    {
        return array_filter($pool->getValues(), static fn (mixed $value): bool => $value !== null);
    }
}
