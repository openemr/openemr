<?php

/**
 * Age in whole years between two calendar dates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

use DateTimeImmutable;

final class AgeCalculator
{
    /**
     * Whole years from $dob to $asOf, or null when either value is not a
     * real Y-m-d calendar date. Only the first 10 characters are read, so
     * a datetime such as "2026-12-13 08:00:00" works. An empty DOB, the
     * "0000-00-00" placeholder, or an impossible date such as 2026-02-30
     * returns null. A DOB after $asOf gives a negative age.
     */
    public static function yearsBetween(string $dob, string $asOf): ?int
    {
        $birth = self::parseDate($dob);
        $at = self::parseDate($asOf);
        if ($birth === null || $at === null) {
            return null;
        }

        $age = (int) $at->format('Y') - (int) $birth->format('Y');
        // Zero-padded "mmdd" strings compare correctly as strings.
        if ($at->format('md') < $birth->format('md')) {
            --$age;
        }

        return $age;
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        $ymd = substr($value, 0, 10);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        // Reject anything PHP had to roll over (2026-02-30, 0000-00-00).
        if ($date === false || $date->format('Y-m-d') !== $ymd) {
            return null;
        }

        return $date;
    }
}
