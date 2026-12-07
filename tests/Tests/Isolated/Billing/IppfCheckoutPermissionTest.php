<?php

/**
 * Isolated tests for the IPPF checkout permission.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\IppfCheckoutPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class IppfCheckoutPermissionTest extends TestCase
{
    #[DataProvider('grantingAcoProvider')]
    public function testEachGrantingAcoAloneGrantsCheckout(string $section, string $value): void
    {
        $permission = new IppfCheckoutPermission(
            static fn(string $s, string $v): bool => $s === $section && $v === $value,
        );

        $this->assertTrue($permission->isGranted());
    }

    public function testNoGrantingAcoDeniesCheckout(): void
    {
        $asked = [];
        $permission = new IppfCheckoutPermission(
            static function (string $section, string $value) use (&$asked): bool {
                $asked[] = [$section, $value];
                return false;
            },
        );

        $this->assertFalse($permission->isGranted());
        $this->assertSame([['admin', 'super'], ['acct', 'bill'], ['acct', 'disc']], $asked);
    }

    public function testOtherAcosDoNotGrantCheckout(): void
    {
        $permission = new IppfCheckoutPermission(
            static fn(string $section, string $value): bool => $section !== 'admin' && $section !== 'acct',
        );

        $this->assertFalse($permission->isGranted());
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function grantingAcoProvider(): array
    {
        return [
            'admin/super' => ['admin', 'super'],
            'acct/bill' => ['acct', 'bill'],
            'acct/disc' => ['acct', 'disc'],
        ];
    }
}
