<?php

/**
 * Isolated collectIpAddresses() Test
 *
 * Pins which address per-IP login throttles key on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

class CollectIpAddressesIsolatedTest extends TestCase
{
    /**
     * Saved verbatim and restored verbatim; never indexed.
     *
     * @var array<mixed>
     */
    private array $savedServer = [];
    private bool $hadTrustedProxies = false;
    private string $savedTrustedProxies = '';

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $globals = OEGlobalsBag::getInstance();
        $this->hadTrustedProxies = $globals->has('trusted_proxies');
        $this->savedTrustedProxies = $globals->getString('trusted_proxies');
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1, 203.0.113.7';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadTrustedProxies) {
            $globals->set('trusted_proxies', $this->savedTrustedProxies);
        } else {
            $globals->remove('trusted_proxies');
        }
    }

    public function testKeyIgnoresForwardedForWithoutTrustedProxies(): void
    {
        OEGlobalsBag::getInstance()->set('trusted_proxies', '');

        $ip = collectIpAddresses();

        $this->assertSame('192.0.2.10', $ip['ip']);
        $this->assertSame('192.0.2.10 (198.51.100.1, 203.0.113.7)', $ip['ip_string']);
        $this->assertSame('198.51.100.1, 203.0.113.7', $ip['forward_ip']);
    }

    public function testKeyIsForwardedClientBehindTrustedProxy(): void
    {
        OEGlobalsBag::getInstance()->set('trusted_proxies', '192.0.2.10');

        $ip = collectIpAddresses();

        $this->assertSame('203.0.113.7', $ip['ip']);
        $this->assertSame('192.0.2.10 (198.51.100.1, 203.0.113.7)', $ip['ip_string']);
    }

    public function testKeyIgnoresForwardedForFromUntrustedPeer(): void
    {
        OEGlobalsBag::getInstance()->set('trusted_proxies', '192.0.2.99');

        $this->assertSame('192.0.2.10', collectIpAddresses()['ip']);
    }
}
