<?php

/**
 * Health Endpoint Tests
 *
 * Verifies that health check endpoints return proper JSON responses
 * without requiring authentication (no login redirect).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use GuzzleHttp\Client;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class HealthEndpointTest extends TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        $baseUrl = getenv("OPENEMR_BASE_URL_API", true) ?: "https://localhost";
        $this->client = new Client([
            "verify" => false,
            "base_uri" => $baseUrl,
            "timeout" => 10,
            "http_errors" => false,
            "allow_redirects" => false, // Don't follow redirects - we want to detect them
        ]);
    }

    /**
     * Test that /meta/health/livez returns JSON without authentication
     */
    public function testLivezReturnsJsonWithoutAuth(): void
    {
        $response = $this->client->get('/meta/health/livez');

        $this->assertEquals(200, $response->getStatusCode(), 'livez should return 200 OK');

        $contentType = $response->getHeaderLine('Content-Type');
        $this->assertStringContainsString('application/json', $contentType, 'livez should return JSON content type');

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body, 'livez response should be valid JSON');
        $this->assertArrayHasKey('status', $body, 'livez response should have status key');
        $this->assertEquals('alive', $body['status'], 'livez status should be "alive"');
    }

    /**
     * Test that /meta/health/readyz returns JSON without authentication
     *
     * This is the critical test for issue #10115 - the readyz endpoint was
     * redirecting to login instead of returning health status.
     */
    public function testReadyzReturnsJsonWithoutAuth(): void
    {
        $response = $this->client->get('/meta/health/readyz');

        // Should NOT be a redirect (3xx status)
        $statusCode = $response->getStatusCode();
        $this->assertNotEquals(302, $statusCode, 'readyz should not redirect (issue #10115)');
        $this->assertNotEquals(301, $statusCode, 'readyz should not redirect');
        $this->assertLessThan(300, $statusCode, 'readyz should return 2xx status, not redirect');
        $this->assertEquals(200, $statusCode, 'readyz should return 200 OK');

        // Should return JSON, not HTML/JavaScript redirect
        $contentType = $response->getHeaderLine('Content-Type');
        $this->assertStringContainsString('application/json', $contentType, 'readyz should return JSON content type');

        $bodyRaw = (string) $response->getBody();
        $this->assertStringNotContainsString('<script>', $bodyRaw, 'readyz should not return JavaScript redirect');
        $this->assertStringNotContainsString('login_screen.php', $bodyRaw, 'readyz should not redirect to login');

        $body = json_decode($bodyRaw, true);
        self::assertIsArray($body, 'readyz response should be valid JSON');
        $this->assertArrayHasKey('status', $body, 'readyz response should have status key');
        $this->assertContains($body['status'], ['ready', 'setup_required', 'error'], 'readyz status should be valid');
    }

    /**
     * Test that readyz returns proper health check structure
     *
     * The API suite runs against an installed instance, so these assertions are
     * unconditional. Guarding them behind a status check let issue #13202 pass
     * CI silently.
     */
    public function testReadyzReturnsHealthChecks(): void
    {
        $response = $this->client->get('/meta/health/readyz');
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);

        $this->assertArrayHasKey('checks', $body, 'readyz response should have checks');
        $this->assertIsArray($body['checks'], 'checks should be an array');
    }

    /**
     * Regression test for issue #13202
     *
     * library/sql.inc.php reassigned the $config global during bootstrap,
     * overwriting the sqlconf.php install flag with a DatabaseConnectionOptions
     * object. InstallationCheck read the global after bootstrap, so a fully
     * installed instance reported "setup_required" with installed: false while
     * every other check passed.
     */
    public function testReadyzReportsInstalledOnAnInstalledInstance(): void
    {
        $response = $this->client->get('/meta/health/readyz');
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);

        $this->assertArrayHasKey('checks', $body, 'readyz response should have checks');
        self::assertIsArray($body['checks'], 'checks should be an array');
        $this->assertArrayHasKey('installed', $body['checks'], 'readyz checks should include installed');
        $this->assertTrue(
            $body['checks']['installed'],
            'installed should be true on an installed instance (issue #13202)'
        );
        $this->assertEquals(
            'ready',
            $body['status'],
            'readyz status should be "ready" on an installed instance (issue #13202)'
        );
    }

    /**
     * Regression test for issue #10175
     *
     * Every readyz probe bootstraps globals.php, which writes an
     * http-request audit row unless the caller sets $skipAuditLog. The
     * login page request is the control: it proves request auditing is on,
     * so the readyz assertion cannot pass just because logging is disabled.
     */
    public function testReadyzDoesNotWriteAuditLog(): void
    {
        $logIdBeforeControl = $this->maxLogId();
        $this->client->get('/interface/login/login.php');
        $this->assertNotSame(
            [],
            $this->httpRequestPathsSince($logIdBeforeControl),
            'Precondition failed: the login page should write an http-request audit row'
        );

        $logIdBeforeProbe = $this->maxLogId();
        $response = $this->client->get('/meta/health/readyz');
        $this->assertSame(200, $response->getStatusCode(), 'readyz should return 200 OK');

        $healthPaths = array_filter(
            $this->httpRequestPathsSince($logIdBeforeProbe),
            static fn (string $path): bool => str_contains($path, '/meta/health/'),
        );
        $this->assertSame([], $healthPaths, 'readyz should not write audit rows (issue #10175)');
    }

    private function maxLogId(): string
    {
        $value = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) AS max_id FROM `log`', 'max_id');
        $this->assertIsString($value);
        return $value;
    }

    /**
     * @return list<string> request paths of http-request audit rows newer than $logId
     */
    private function httpRequestPathsSince(string $logId): array
    {
        // EventAuditLogger stores comments base64-encoded.
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT FROM_BASE64(comments) AS path FROM `log` WHERE id > ? AND event LIKE ? ORDER BY id',
            [$logId, 'http-request-%']
        );
        $paths = [];
        foreach ($rows as $row) {
            $path = $row['path'] ?? null;
            $this->assertIsString($path);
            $paths[] = $path;
        }
        return $paths;
    }
}
