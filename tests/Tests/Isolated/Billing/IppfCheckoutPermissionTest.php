<?php

/**
 * Isolated tests for the IPPF point-of-sale permissions.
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
    #[DataProvider('singleAcoProvider')]
    public function testEachAcoAloneGrantsWhatItShould(
        string $section,
        string $value,
        bool $canViewReceipt,
        bool $canCheckout,
    ): void {
        $permission = self::grantingOnly([[$section, $value]]);

        $this->assertSame($canViewReceipt, $permission->canViewReceipt());
        $this->assertSame($canCheckout, $permission->canCheckout());
    }

    public function testNoGrantingAcoDeniesBoth(): void
    {
        $asked = [];
        $permission = new IppfCheckoutPermission(
            static function (string $section, string $value) use (&$asked): bool {
                $asked[] = [$section, $value];
                return false;
            },
        );

        $this->assertFalse($permission->canViewReceipt());
        $this->assertFalse($permission->canCheckout());
        $this->assertSame(
            [
                ['admin', 'super'], ['acct', 'bill'], ['acct', 'disc'],
                ['admin', 'super'], ['acct', 'bill'],
            ],
            $asked,
        );
    }

    public function testOtherAcosGrantNothing(): void
    {
        $permission = self::grantingOnly([['patients', 'demo'], ['admin', 'acl'], ['acct', 'rep']]);

        $this->assertFalse($permission->canViewReceipt());
        $this->assertFalse($permission->canCheckout());
    }

    /**
     * @return array<string, array{string, string, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function singleAcoProvider(): array
    {
        return [
            'admin/super' => ['admin', 'super', true, true],
            'acct/bill' => ['acct', 'bill', true, true],
            'acct/disc views receipts but cannot check out' => ['acct', 'disc', true, false],
        ];
    }

    /**
     * @param list<array{string, string}> $granted
     */
    private static function grantingOnly(array $granted): IppfCheckoutPermission
    {
        return new IppfCheckoutPermission(
            static fn(string $section, string $value): bool => in_array([$section, $value], $granted, true),
        );
    }
}
