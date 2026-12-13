<?php

/**
 * Provider address formatting for the Eye Exam form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\ProviderAddress;
use PHPUnit\Framework\TestCase;

final class ProviderAddressTest extends TestCase
{
    private const array ADDRESS = ['street' => '1 Sample Way', 'city' => 'Example', 'state' => 'OR', 'zip' => '00001'];

    public function testMissingProviderHasNoAddress(): void
    {
        self::assertSame('', ProviderAddress::format(false));
    }

    public function testOrganizationPrecedesStreet(): void
    {
        self::assertSame(
            'River & Hill<br />1 Sample Way<br />Example, OR  00001<br />',
            ProviderAddress::format(['organization' => 'River & Hill'] + self::ADDRESS)
        );
    }

    public function testNoExtraLineWithoutOrganization(): void
    {
        foreach (['', null] as $organization) {
            self::assertSame(
                '1 Sample Way<br />Example, OR  00001<br />',
                ProviderAddress::format(['organization' => $organization] + self::ADDRESS)
            );
        }
    }
}
