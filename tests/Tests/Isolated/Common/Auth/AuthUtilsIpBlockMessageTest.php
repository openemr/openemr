<?php

/**
 * IP block notifications report only the resolved client address.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Http\ClientIpResolver;
use PHPUnit\Framework\TestCase;

final class AuthUtilsIpBlockMessageTest extends TestCase
{
    public function testBlockEmailUsesResolvedClientAddressFromTrustedProxy(): void
    {
        $resolver = new ClientIpResolver('192.0.2.10');
        $resolved = $resolver->resolve('192.0.2.10', '203.0.113.7');

        $method = new \ReflectionMethod(AuthUtils::class, 'formatIpBlockMessage');
        $permanent = $method->invoke(null, $resolved, false);
        $temporary = $method->invoke(null, $resolved, true);

        $this->assertSame("IP address '203.0.113.7' has been blocked.", $permanent);
        $this->assertSame("IP address '203.0.113.7' has been temporarily blocked.", $temporary);
    }

    public function testBlockEmailIgnoresUntrustedForwardedForHeader(): void
    {
        $resolver = new ClientIpResolver('');
        $resolved = $resolver->resolve('198.51.100.42', '127.0.0.1, evil.example');

        $method = new \ReflectionMethod(AuthUtils::class, 'formatIpBlockMessage');
        $message = $method->invoke(null, $resolved, false);

        $this->assertSame("IP address '198.51.100.42' has been blocked.", $message);
        $this->assertStringNotContainsString('evil.example', $message);
        $this->assertStringNotContainsString('127.0.0.1', $message);
    }

    public function testNotifyIpBlockAcceptsOnlyResolvedAddress(): void
    {
        $method = new \ReflectionMethod(AuthUtils::class, 'notifyIpBlock');

        $this->assertCount(1, $method->getParameters());
        $this->assertSame('ip', $method->getParameters()[0]->getName());
    }
}
