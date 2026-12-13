<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\AgeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgeCalculatorTest extends TestCase
{
    #[DataProvider('validDatesProvider')]
    public function testYearsBetweenValidDates(string $dob, string $asOf, int $expected): void
    {
        $this->assertSame($expected, AgeCalculator::yearsBetween($dob, $asOf));
    }

    /**
     * @return array<string, array{string, string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function validDatesProvider(): array
    {
        return [
            'birthday already passed this year' => ['1980-03-15', '2026-12-13', 46],
            'birthday later this year' => ['1980-12-25', '2026-12-13', 45],
            'birthday is today' => ['1980-12-13', '2026-12-13', 46],
            'day before birthday, same month' => ['1980-12-14', '2026-12-13', 45],
            'born today' => ['2026-12-13', '2026-12-13', 0],
            'datetime values use the date part' => ['1980-03-15 10:30:00', '2026-12-13 08:00:00', 46],
            'leap-day birth, Feb 28 of a non-leap year' => ['2000-02-29', '2001-02-28', 0],
            'leap-day birth, Mar 1 of a non-leap year' => ['2000-02-29', '2001-03-01', 1],
            'leap-day birth, Feb 29 of a leap year' => ['2000-02-29', '2004-02-29', 4],
            'dob after the as-of date' => ['2027-06-01', '2026-12-13', -1],
        ];
    }

    #[DataProvider('invalidDatesProvider')]
    public function testYearsBetweenReturnsNullForUnparseableDates(string $dob, string $asOf): void
    {
        $this->assertNull(AgeCalculator::yearsBetween($dob, $asOf));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidDatesProvider(): array
    {
        return [
            'empty dob (issue 9378)' => ['', '2026-12-13'],
            'zero-date placeholder dob' => ['0000-00-00', '2026-12-13'],
            'impossible dob' => ['2026-02-30', '2026-12-13'],
            'garbage dob' => ['not a date', '2026-12-13'],
            'partial dob' => ['1980-03', '2026-12-13'],
            'non-padded dob' => ['1980-3-15', '2026-12-13'],
            'empty as-of' => ['1980-03-15', ''],
            'garbage as-of' => ['1980-03-15', 'tomorrow'],
        ];
    }
}
