<?php

/**
 * The notice names each part of the contact data that was not saved, once
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient {

    // Stub the unqualified xl() in the enum's namespace, because the isolated suite has no translations.
    if (!function_exists('OpenEMR\\Patient\\xl')) {
        function xl(string $s): string
        {
            return $s;
        }
    }
}

namespace OpenEMR\Tests\Isolated\Patient {

    use OpenEMR\Patient\UnsavedContactData;
    use PHPUnit\Framework\TestCase;

    final class UnsavedContactDataTest extends TestCase
    {
        public function testNothingUnsavedGivesNoNotice(): void
        {
            self::assertSame('', UnsavedContactData::notice());
        }

        public function testEachUnsavedPartIsNamedOnce(): void
        {
            $lines = explode(PHP_EOL, UnsavedContactData::notice(
                UnsavedContactData::Addresses,
                UnsavedContactData::Telecoms,
                UnsavedContactData::Addresses,
                UnsavedContactData::RelatedPersons,
            ));

            self::assertCount(3, $lines);
            self::assertStringContainsString('addresses', $lines[0]);
            self::assertStringContainsString('phone numbers', $lines[1]);
            self::assertStringContainsString('related persons', $lines[2]);
        }
    }
}
