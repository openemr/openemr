<?php

/**
 * Checks that the HTTP clients built for jwks_uri downloads stop at the JWKS size and time limits.
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Services\JWTClientAuthenticationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Process\Process;

#[Large]
final class JWTClientAuthenticationServiceJwksDownloadLimitTest extends TestCase
{
    private const ROUTER = __DIR__ . '/fixtures/jwks-router.php';

    private static Process $server;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            self::fail('Could not reserve a local port');
        }
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        if ($address === false) {
            self::fail('Could not read the reserved local port');
        }
        self::$port = (int) substr($address, strrpos($address, ':') + 1);

        self::$server = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::ROUTER],
            env: ['JWKS_LIMIT' => (string) JsonWebKeySet::MAX_JWKS_BYTES],
        );
        self::$server->start();

        for ($attempt = 0; $attempt < 50; $attempt++) {
            $connection = @fsockopen('127.0.0.1', self::$port);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(100_000);
        }
        self::fail('The test JWKS server did not start: ' . self::$server->getErrorOutput());
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function oversizeProvider(): array
    {
        return [
            'default client, Content-Length over the limit' => ['default', '/declared'],
            'default client, no Content-Length' => ['default', '/undeclared'],
            'pinned client, Content-Length over the limit' => ['pinned', '/declared'],
            'pinned client, no Content-Length' => ['pinned', '/undeclared'],
            'default client, gzip body that expands past the limit' => ['default', '/gzip-expands'],
            'pinned client, gzip body that expands past the limit' => ['pinned', '/gzip-expands'],
        ];
    }

    /**
     * curl's own limit (CURLE_FILESIZE_EXCEEDED) or the size-limited sink
     * (CURLE_WRITE_ERROR) stops the transfer, depending on the curl version.
     */
    #[DataProvider('oversizeProvider')]
    public function testOversizeJwksDownloadIsAborted(string $clientKind, string $path): void
    {
        [$client, $baseUrl] = $this->client($clientKind);

        try {
            $client->sendRequest(new Request('GET', $baseUrl . $path));
        } catch (RequestException $exception) {
            self::assertContains(
                $exception->getHandlerContext()['errno'] ?? null,
                [CURLE_FILESIZE_EXCEEDED, CURLE_WRITE_ERROR],
            );
            return;
        }
        self::fail('The download should have stopped at the JWKS size limit');
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sinkOnlyOversizeProvider(): array
    {
        return [
            'Content-Length over the limit' => ['/declared'],
            'no Content-Length' => ['/undeclared'],
            'gzip body that expands past the limit' => ['/gzip-expands'],
        ];
    }

    /**
     * With curl's own limit removed, the size-limited sink alone must stop
     * the transfer, as it does on curl versions whose limit misses the body.
     */
    #[DataProvider('sinkOnlyOversizeProvider')]
    public function testSinkAloneAbortsOversizeDownload(string $path): void
    {
        try {
            $this->getWithoutCurlLimit($path);
        } catch (RequestException $exception) {
            self::assertSame(CURLE_WRITE_ERROR, $exception->getHandlerContext()['errno'] ?? null);
            return;
        }
        self::fail('The size-limited sink should have stopped the download');
    }

    public function testSinkAcceptsABodyOfExactlyTheLimit(): void
    {
        $response = $this->getWithoutCurlLimit('/at-limit');

        self::assertSame(JsonWebKeySet::MAX_JWKS_BYTES, strlen((string) $response->getBody()));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function withinLimitProvider(): array
    {
        return [
            'default client' => ['default', '/jwks'],
            'default client, gzip' => ['default', '/gzip'],
            'pinned client' => ['pinned', '/jwks'],
            'pinned client, gzip' => ['pinned', '/gzip'],
        ];
    }

    #[DataProvider('withinLimitProvider')]
    public function testJwksWithinTheLimitDownloads(string $clientKind, string $path): void
    {
        [$client, $baseUrl] = $this->client($clientKind);

        $response = $client->sendRequest(new Request('GET', $baseUrl . $path));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"keys":[]}', (string) $response->getBody());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function clientKindProvider(): array
    {
        return [
            'default client' => ['default'],
            'pinned client' => ['pinned'],
        ];
    }

    /**
     * Guzzle reads the proxy from $_SERVER, then the environment, when it
     * builds a client; curl reads no_proxy when it sends. Nothing listens on
     * the discard port the proxy names, and no bypass list may excuse a host.
     */
    #[DataProvider('clientKindProvider')]
    public function testJwksDownloadIgnoresProxyFromEnvironment(string $clientKind): void
    {
        $saved = self::overrideEnvironment([
            'HTTP_PROXY' => 'http://127.0.0.1:9',
            'NO_PROXY' => null,
            'no_proxy' => null,
        ]);
        try {
            [$client, $baseUrl] = $this->client($clientKind);
            $response = $client->sendRequest(new Request('GET', $baseUrl . '/jwks'));
        } finally {
            self::restoreEnvironment($saved);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"keys":[]}', (string) $response->getBody());
    }

    /**
     * The server keeps sending bytes, so only the overall timeout ends the
     * download, not an idle timeout.
     */
    #[DataProvider('clientKindProvider')]
    public function testSlowJwksDownloadStopsAtTheTimeout(string $clientKind): void
    {
        [$client, $baseUrl] = $this->client($clientKind);

        $start = microtime(true);
        try {
            $client->sendRequest(new Request('GET', $baseUrl . '/slow'));
        } catch (ConnectException $exception) {
            $elapsedSeconds = microtime(true) - $start;
            self::assertSame(CURLE_OPERATION_TIMEDOUT, $exception->getHandlerContext()['errno'] ?? null);
            self::assertLessThan(JWTClientAuthenticationService::JWKS_TIMEOUT_SECONDS + 2, $elapsedSeconds);
            return;
        }
        self::fail('The download should have stopped at the JWKS timeout');
    }

    /**
     * Build the client under test and the base URL it should request.
     *
     * The pinned client gets a hostname that only resolves through its
     * CURLOPT_RESOLVE entry, so a passing request also shows the pin survived.
     *
     * @return array{ClientInterface, string}
     */
    private function client(string $clientKind): array
    {
        $service = new class (
            'https://openemr.test/oauth2/default/token',
            $this->createStub(ClientRepository::class),
            new JWTRepository(),
            new FrozenClock(new \DateTimeImmutable()),
            new NullLogger(),
        ) extends JWTClientAuthenticationService {
            /**
             * @param array{reason: string|null, host: string, port: int, scheme: string, ips: list<string>} $pin
             */
            public function pinnedClient(array $pin): ClientInterface
            {
                return $this->buildPinnedHttpClient($pin);
            }
        };

        if ($clientKind === 'default') {
            return [$service->getHttpClient(), 'http://127.0.0.1:' . self::$port];
        }
        $host = 'jwks.openemr.test';
        $client = $service->pinnedClient([
            'reason' => null,
            'host' => $host,
            'port' => self::$port,
            'scheme' => 'http',
            'ips' => ['127.0.0.1'],
        ]);
        return [$client, 'http://' . $host . ':' . self::$port];
    }

    /**
     * Set each variable in both $_SERVER and the process environment, or
     * remove it from both when its value is null.
     *
     * @param array<string, ?string> $values
     * @return array<string, array{env: string|false, inServer: bool, server: mixed}> what to restore
     */
    private static function overrideEnvironment(array $values): array
    {
        $saved = [];
        foreach ($values as $name => $value) {
            $saved[$name] = [
                'env' => getenv($name),
                'inServer' => array_key_exists($name, $_SERVER),
                'server' => $_SERVER[$name] ?? null,
            ];
            if ($value === null) {
                putenv($name);
                unset($_SERVER[$name]);
            } else {
                putenv($name . '=' . $value);
                $_SERVER[$name] = $value;
            }
        }
        return $saved;
    }

    /**
     * @param array<string, array{env: string|false, inServer: bool, server: mixed}> $saved
     */
    private static function restoreEnvironment(array $saved): void
    {
        foreach ($saved as $name => $original) {
            putenv($original['env'] === false ? $name : $name . '=' . $original['env']);
            if ($original['inServer']) {
                $_SERVER[$name] = $original['server'];
            } else {
                unset($_SERVER[$name]);
            }
        }
    }

    /**
     * GET a path from the default client with curl's own size limit removed.
     *
     * A request's curl option replaces the client's whole curl option, so an
     * empty one leaves only the size-limited sink to enforce the limit.
     */
    private function getWithoutCurlLimit(string $path): ResponseInterface
    {
        $client = (new JWTClientAuthenticationService(
            'https://openemr.test/oauth2/default/token',
            $this->createStub(ClientRepository::class),
            new JWTRepository(),
            new FrozenClock(new \DateTimeImmutable()),
            new NullLogger(),
        ))->getHttpClient();
        self::assertInstanceOf(Client::class, $client);
        return $client->request('GET', 'http://127.0.0.1:' . self::$port . $path, ['curl' => []]);
    }
}
