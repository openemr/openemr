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

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\RestControllers\Authorization\BearerTokenAuthorizationStrategy;
use PHPUnit\Framework\TestCase;

final class BearerAuditClientAddressTest extends TestCase
{
    public function testATrustedProxyStoresTheForwardedClient(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('trusted_proxies');
        $previous = $had ? $bag->getString('trusted_proxies') : null;
        try {
            $bag->set('trusted_proxies', '192.0.2.10');
            $request = new HttpRestRequest(server: [
                'REMOTE_ADDR' => '192.0.2.10',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            ]);
            $strategy = new BearerTokenAuthorizationStrategy($this->createMock(EventAuditLogger::class));
            $method = new \ReflectionMethod($strategy, 'auditClientAddress');
            $this->assertSame('203.0.113.7', $method->invoke($strategy, $request));
        } finally {
            if (!$had) {
                $bag->remove('trusted_proxies');
            } else {
                $bag->set('trusted_proxies', $previous);
            }
        }
    }
}
