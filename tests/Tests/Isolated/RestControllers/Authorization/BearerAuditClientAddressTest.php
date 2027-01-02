<?php

/**
 * The API audit row stores the client address, not the trusted proxy.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\Authorization;

use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\RestControllers\Authorization\BearerTokenAuthorizationStrategy;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class BearerAuditClientAddressTest extends TestCase
{
    private function withTrustedProxies(string $trustedProxies, callable $fn): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('trusted_proxies');
        $previous = $had ? $bag->getString('trusted_proxies') : null;
        try {
            $bag->set('trusted_proxies', $trustedProxies);
            $fn();
        } finally {
            if (!$had) {
                $bag->remove('trusted_proxies');
            } else {
                $bag->set('trusted_proxies', $previous);
            }
        }
    }

    public function testATrustedProxyStoresTheForwardedClient(): void
    {
        $this->withTrustedProxies('192.0.2.10', function (): void {
            $request = new HttpRestRequest(server: [
                'REMOTE_ADDR' => '192.0.2.10',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            ]);
            $strategy = new BearerTokenAuthorizationStrategy($this->createStub(EventAuditLogger::class));
            $method = new \ReflectionMethod($strategy, 'auditClientAddress');
            $this->assertSame('203.0.113.7', $method->invoke($strategy, $request));
        });
    }

    public function testAnUntrustedRemoteIgnoresSpoofedForwardedHeader(): void
    {
        $this->withTrustedProxies('192.0.2.10', function (): void {
            $request = new HttpRestRequest(server: [
                'REMOTE_ADDR' => '198.51.100.42',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            ]);
            $strategy = new BearerTokenAuthorizationStrategy($this->createStub(EventAuditLogger::class));
            $method = new \ReflectionMethod($strategy, 'auditClientAddress');
            $this->assertSame('198.51.100.42', $method->invoke($strategy, $request));
        });
    }

    public function testMultiHopForwardedChainStopsAtFirstUntrustedHop(): void
    {
        $this->withTrustedProxies('192.0.2.10, 192.0.2.11', function (): void {
            $request = new HttpRestRequest(server: [
                'REMOTE_ADDR' => '192.0.2.10',
                'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 203.0.113.7, 192.0.2.11',
            ]);
            $strategy = new BearerTokenAuthorizationStrategy($this->createStub(EventAuditLogger::class));
            $method = new \ReflectionMethod($strategy, 'auditClientAddress');
            $this->assertSame('203.0.113.7', $method->invoke($strategy, $request));
        });
    }

    public function testMissingForwardedHeaderFallsBackToRemoteAddr(): void
    {
        $this->withTrustedProxies('192.0.2.10', function (): void {
            $request = new HttpRestRequest(server: [
                'REMOTE_ADDR' => '192.0.2.10',
            ]);
            $strategy = new BearerTokenAuthorizationStrategy($this->createStub(EventAuditLogger::class));
            $method = new \ReflectionMethod($strategy, 'auditClientAddress');
            $this->assertSame('192.0.2.10', $method->invoke($strategy, $request));
        });
    }

    public function testAuthenticateUserTokenLogsResolvedClientIpOnMissingToken(): void
    {
        $this->withTrustedProxies('192.0.2.10', function (): void {
            $request = new HttpRestRequest(server: [
                'REMOTE_ADDR' => '192.0.2.10',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            ]);
            $auditLogger = $this->createMock(EventAuditLogger::class);
            $auditLogger->expects($this->once())
                ->method('newEvent')
                ->with(
                    'api',
                    '',
                    '',
                    0,
                    $this->callback(function (string $comment): bool {
                        $this->assertStringContainsString('203.0.113.7', $comment);
                        $this->assertStringNotContainsString('192.0.2.10', $comment);
                        return true;
                    }),
                );

            $tokenRepo = $this->createStub(AccessTokenRepository::class);
            $tokenRepo->method('getTokenExpiration')->willReturn(null);

            $strategy = new BearerTokenAuthorizationStrategy($auditLogger, new NullLogger());
            $method = new \ReflectionMethod($strategy, 'authenticateUserToken');

            $this->assertFalse($method->invoke($strategy, $request, $tokenRepo, 'tok-1', 'client-1', 'user-1'));
        });
    }
}
