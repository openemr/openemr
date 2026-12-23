<?php

/**
 * Whether JavaScript's Date.parse reads a string as a date, for the
 * ISO 8601 forms QDM data carries. V8 also accepts many legacy forms
 * ("May 1 2001"); those are treated as not dates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cqm\Cql\Qdm;

use Composer\Pcre\Preg;

final class JsDate
{
    private const ISO = '/^[+-]?\d{4,6}(-\d{2}(-\d{2})?)?(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/D';

    public static function parses(string $value): bool
    {
        if (!Preg::isMatch(self::ISO, $value) || !self::inRange($value)) {
            return false;
        }
        // Date.parse is NaN (falsy) for an invalid calendar date, and 0 (also falsy) at the epoch.
        $time = strtotime($value);
        return $time !== false && $time !== 0;
    }

    /**
     * Whether Date.parse accepts the date, time and offset components of an
     * ISO string. A day past the end of a shorter month is accepted and rolls
     * over, as are 24:00 and no other time after 23:59:59.
     */
    public static function inRange(string $iso): bool
    {
        [$date, $time] = [...explode('T', $iso, 2), ''];
        $calendar = explode('-', ltrim($date, '+-'));
        $month = (int) ($calendar[1] ?? 1);
        $day = (int) ($calendar[2] ?? 1);
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return false;
        }
        if (!Preg::isMatch('/^(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d+))?)?(?:[+-](\d{2}):?(\d{2}))?/', $time, $m)) {
            return true;
        }
        [$hour, $minute, $second, $fraction, $offsetHour, $offsetMinute] = array_map(intval(...), array_pad(array_slice($m, 1), 6, '0'));
        if ($hour === 24) {
            return $minute === 0 && $second === 0 && $fraction === 0;
        }
        return $hour < 24 && $minute < 60 && $second < 60 && $offsetHour < 24 && $offsetMinute < 60;
    }
}
