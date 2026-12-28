<?php

/**
 * Tests for PhoneNumberService::tryFormatPhone()
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Services\PhoneNumberService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneNumberServiceTryFormatPhoneTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function phoneProvider(): array
    {
        return [
            'empty stays empty' => ['', ''],
            'possible US number is formatted' => ['5551234567', '(555) 123-4567'],
            'punctuated US number is formatted' => ['555.123.4567', '(555) 123-4567'],
            'unparseable input is returned as is' => ['not a phone', 'not a phone'],
            'parseable but impossible number is returned as is' => ['12', '12'],
        ];
    }

    #[DataProvider('phoneProvider')]
    public function testTryFormatPhone(string $phone, string $expected): void
    {
        $this->assertSame($expected, PhoneNumberService::tryFormatPhone($phone));
    }
}
