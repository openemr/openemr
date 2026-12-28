<?php

/**
 * Second work phone for the Eye Exam form's provider blocks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\ProviderPhone;
use PHPUnit\Framework\TestCase;

final class ProviderPhoneTest extends TestCase
{
    public function testMissingProviderHasNoPhone(): void
    {
        self::assertSame('', ProviderPhone::alternate(false));
    }

    public function testReturnsTheSecondWorkPhone(): void
    {
        self::assertSame('555-0102', ProviderPhone::alternate(['phonew1' => '555-0101', 'phonew2' => '555-0102']));
    }

    public function testNullOrAbsentPhoneIsEmpty(): void
    {
        self::assertSame('', ProviderPhone::alternate(['phonew2' => null]));
        self::assertSame('', ProviderPhone::alternate(['phonew1' => '555-0101']));
    }
}
