<?php

/**
 * Stored local dates go out with the offset of their own day, not of the day they are read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\FHIR\UtilsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UtilsServiceLocalDateTest extends TestCase
{
    private string $timezone;

    /** Keeps the timezone the other tests run in. */
    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
    }

    /** Puts the timezone back. */
    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    /**
     * Holds a summer and a winter date for each zone, so today's offset is wrong for one of them on any day.
     *
     * @return array<string, array{string, string, string}> timezone, stored value, expected value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function storedDates(): array
    {
        return [
            'New York, winter' => ['America/New_York', '2026-01-15 09:30:00', '2026-01-15T09:30:00-05:00'],
            'New York, summer' => ['America/New_York', '2026-07-15 09:30:00', '2026-07-15T09:30:00-04:00'],
            'New York, summer date with no time' => ['America/New_York', '2015-06-22', '2015-06-22T00:00:00-04:00'],
            'New York, winter date with no time' => ['America/New_York', '2015-12-22', '2015-12-22T00:00:00-05:00'],
            'Sydney, January is summer' => ['Australia/Sydney', '2026-01-15 09:30:00', '2026-01-15T09:30:00+11:00'],
            'Sydney, July is winter' => ['Australia/Sydney', '2026-07-15 09:30:00', '2026-07-15T09:30:00+10:00'],
            'Phoenix has no clock change' => ['America/Phoenix', '2026-07-15 09:30:00', '2026-07-15T09:30:00-07:00'],
            'UTC' => ['UTC', '2026-07-15 09:30:00', '2026-07-15T09:30:00+00:00'],
            'a value with its own offset keeps it' => ['America/New_York', '2026-07-15T09:30:00+02:00', '2026-07-15T09:30:00+02:00'],
        ];
    }

    /** The clock time never changes, and the offset is the one in force on that date. */
    #[DataProvider('storedDates')]
    public function testAStoredDateHasTheOffsetOfItsOwnDay(string $timezone, string $stored, string $expected): void
    {
        date_default_timezone_set($timezone);

        $this->assertSame($expected, UtilsService::getLocalDateAsUTC($stored));
    }

    /** An address's start follows the same rule. */
    #[DataProvider('addressStarts')]
    public function testAnAddressStartHasTheOffsetOfItsOwnDay(string $stored, string $expected): void
    {
        date_default_timezone_set('America/New_York');

        $address = UtilsService::createAddressFromRecord(['line1' => '1 Main St', 'city' => 'Albany', 'period_start' => $stored]);

        $this->assertStringContainsString('"start":"' . $expected . '"', Json::encode($address));
    }

    /**
     * @return array<string, array{string, string}> stored start, expected start
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function addressStarts(): array
    {
        return [
            'winter' => ['2026-01-15 09:30:00', '2026-01-15T09:30:00.000-05:00'],
            'summer' => ['2026-07-15 09:30:00', '2026-07-15T09:30:00.000-04:00'],
        ];
    }
}
