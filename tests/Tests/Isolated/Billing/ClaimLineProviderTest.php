<?php

/**
 * Isolated tests for ClaimLineProvider: when a line's provider has an address the claim can send.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\ClaimLineProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ClaimLineProviderTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function addressProvider(): array
    {
        return [
            'a full address, 5 digit ZIP' => ['9 LINE RD', 'BARRE', 'VT', '05641', true],
            'a full address, 9 digit ZIP' => ['9 LINE RD', 'BARRE', 'VT', '056411234', true],
            'no address' => ['', '', '', '', false],
            'no street' => ['', 'BARRE', 'VT', '05641', false],
            'no city' => ['9 LINE RD', '', 'VT', '05641', false],
            'no state' => ['9 LINE RD', 'BARRE', '', '05641', false],
            'no ZIP' => ['9 LINE RD', 'BARRE', 'VT', '', false],
            'a ZIP of another length' => ['9 LINE RD', 'BARRE', 'VT', '0564', false],
        ];
    }

    #[Test]
    #[DataProvider('addressProvider')]
    public function theAddressIsSentOnlyWhenComplete(string $street, string $city, string $state, string $zip, bool $expected): void
    {
        $provider = new ClaimLineProvider('LINEPROVIDER', 'LEE', 'M', '1679576722', $street, $city, $state, $zip);

        $this->assertSame($expected, $provider->hasAddress());
    }

    #[Test]
    public function aProviderIsNamedWithoutAnAddressByDefault(): void
    {
        $provider = new ClaimLineProvider('LINEPROVIDER', 'LEE', '', '1679576722');

        $this->assertFalse($provider->hasAddress());
        $this->assertSame(['LINEPROVIDER', 'LEE', '', '1679576722'], [$provider->lastName, $provider->firstName, $provider->middleName, $provider->npi]);
    }
}
