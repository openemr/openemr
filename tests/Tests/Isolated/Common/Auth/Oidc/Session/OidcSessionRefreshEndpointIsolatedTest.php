<?php

/**
 * Isolated tests for OidcSessionRefreshEndpoint: the session-timeout gate and
 * the JSON response.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Session;

use GuzzleHttp\Client;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionRefreshEndpoint;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OidcSessionRefreshEndpointIsolatedTest extends TestCase
{
    #[Test]
    public function refusesATimedOutSession(): void
    {
        $response = $this->endpoint(expired: true)->handle(new Session(new MockArraySessionStorage()), 'csrf', 'token');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"error":"session_expired"}', $response->getContent());
    }

    #[Test]
    public function answersWithTheHandlersResult(): void
    {
        $response = $this->endpoint(expired: false)->handle(new Session(new MockArraySessionStorage()), 'csrf', 'token');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('{"error":"not_oidc_session"}', $response->getContent());
    }

    private function endpoint(bool $expired): OidcSessionRefreshEndpoint
    {
        return new OidcSessionRefreshEndpoint(
            new OEGlobalsBag(['kernel' => new Kernel(dispatcher: new EventDispatcher())]),
            httpClient: new Client(),
            cache: new Psr16Cache(new ArrayAdapter()),
            clock: new FrozenClock(new \DateTimeImmutable('2026-12-10 12:00:00 UTC')),
            logger: new NullLogger(),
            auditLogger: $this->createMock(EventAuditLogger::class),
            isSessionExpired: static fn(): bool => $expired,
        );
    }
}
