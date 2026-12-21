<?php

/**
 * Tests ApcuClaimStore's atomic claims. Needs APCu enabled for the CLI (apc.enable_cli).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cache;

use OpenEMR\Services\Cache\ApcuClaimStore;
use PHPUnit\Framework\TestCase;

final class ApcuClaimStoreTest extends TestCase
{
    /** @var non-empty-string */
    private string $prefix;

    protected function setUp(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            self::markTestSkipped('APCu is not enabled in this process.');
        }
        // A fresh prefix per test keeps claims from earlier tests out of the way.
        $this->prefix = 'openemr.test.' . bin2hex(random_bytes(8)) . ':';
    }

    public function testOnlyTheFirstClaimSucceeds(): void
    {
        $store = new ApcuClaimStore($this->prefix);

        self::assertTrue($store->claim('refresh', 60));
        self::assertFalse($store->claim('refresh', 60));
    }

    public function testStoresSharingAPrefixShareClaims(): void
    {
        // Each worker builds its own store; the claim lives in APCu, not in the object.
        self::assertTrue((new ApcuClaimStore($this->prefix))->claim('refresh', 60));
        self::assertFalse((new ApcuClaimStore($this->prefix))->claim('refresh', 60));
    }

    public function testPrefixesKeepClaimsApart(): void
    {
        self::assertTrue((new ApcuClaimStore($this->prefix . 'site-a:'))->claim('refresh', 60));
        self::assertTrue((new ApcuClaimStore($this->prefix . 'site-b:'))->claim('refresh', 60));
    }
}
