<?php

/**
 * Isolated ClientIpResolver Test
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\ClientIpResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class ClientIpResolverIsolatedTest extends TestCase
{
    /** @var array<string> */
    private array $savedProxies = [];
    private int $savedHeaderSet = -1;

    protected function setUp(): void
    {
        $this->savedProxies = Request::getTrustedProxies();
        $this->savedHeaderSet = Request::getTrustedHeaderSet();
    }

    protected function tearDown(): void
    {
        $headerSet = $this->savedHeaderSet;
        if ($headerSet >= 0 && $headerSet <= 63) {
            Request::setTrustedProxies($this->savedProxies, $headerSet);
        } else {
            Request::setTrustedProxies([], 0);
        }
    }

    /**
     * @return array<string, array{string, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function resolveProvider(): array
    {
        return [
            'no proxies configured ignores the header' => ['', '192.0.2.10', '203.0.113.7', '192.0.2.10'],
            'blank entries only count as none' => [' , ,', '192.0.2.10', '203.0.113.7', '192.0.2.10'],
            'untrusted peer ignores the header' => ['192.0.2.99', '192.0.2.10', '203.0.113.7', '192.0.2.10'],
            'trusted peer without a header is the client' => ['192.0.2.10', '192.0.2.10', '', '192.0.2.10'],
            'trusted peer forwards the client' => ['192.0.2.10', '192.0.2.10', '203.0.113.7', '203.0.113.7'],
            'client-supplied left entries are ignored' => ['192.0.2.10', '192.0.2.10', '198.51.100.1, 203.0.113.7', '203.0.113.7'],
            'trusted hops in the chain are skipped' => ['192.0.2.0/24', '192.0.2.10', '203.0.113.7, 192.0.2.20', '203.0.113.7'],
            'invalid entries are skipped' => ['192.0.2.10', '192.0.2.10', '203.0.113.7, not-an-ip', '203.0.113.7'],
            'entries are trimmed' => [' 192.0.2.10 , 192.0.2.11 ', '192.0.2.10', '203.0.113.7', '203.0.113.7'],
            'private subnets keyword' => ['PRIVATE_SUBNETS', '10.1.2.3', '203.0.113.7, 172.16.0.5', '203.0.113.7'],
            'ipv6 proxy and client' => ['2001:db8::/32', '2001:db8::1', '2001:db8:ffff::5, 2001:db8::2', '2001:db8:ffff::5'],
            'missing peer stays blank' => ['192.0.2.10', '', '203.0.113.7', ''],
        ];
    }

    #[DataProvider('resolveProvider')]
    public function testResolve(string $trustedProxies, string $remoteAddr, string $forwardedFor, string $expected): void
    {
        $resolver = new ClientIpResolver($trustedProxies);

        $this->assertSame($expected, $resolver->resolve($remoteAddr, $forwardedFor));
    }

    public function testResolveRestoresSymfonyTrustedProxies(): void
    {
        Request::setTrustedProxies(['198.51.100.200'], Request::HEADER_X_FORWARDED_PROTO);

        (new ClientIpResolver('192.0.2.10'))->resolve('192.0.2.10', '203.0.113.7');

        $this->assertSame(['198.51.100.200'], Request::getTrustedProxies());
        $this->assertSame(Request::HEADER_X_FORWARDED_PROTO, Request::getTrustedHeaderSet());
    }

    public function testResolveLeavesUnconfiguredSymfonyTrustingNothing(): void
    {
        // Put Symfony back in its never-configured state, which the public
        // API cannot reach once anything has called setTrustedProxies().
        Request::setTrustedProxies([], 0);
        (new \ReflectionProperty(Request::class, 'trustedHeaderSet'))->setValue(null, -1);

        (new ClientIpResolver('192.0.2.10'))->resolve('192.0.2.10', '203.0.113.7');

        $request = new Request(server: ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']);
        $this->assertSame([], Request::getTrustedProxies());
        $this->assertSame('192.0.2.10', $request->getClientIp());
    }
}
