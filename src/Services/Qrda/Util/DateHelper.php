<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Qrda\Util;

class DateHelper
{
    /**
     * For the JSON that gets passed to cqm-execution, this is the datetime format
     */
    public static function format_datetime_cqm(mixed $datetime): ?string
    {
        $timestamp = self::parseTimestamp($datetime);
        return $timestamp === null ? null : date('Y-m-d\TH:i:s', $timestamp) . ".000+00:00";
    }

    /**
     * For QRDA XML exports, this is the datetime format
     */
    public static function format_datetime(mixed $datetime): ?string
    {
        $timestamp = self::parseTimestamp($datetime);
        return $timestamp === null ? null : date('YmdHis', $timestamp);
    }

    public static function format_date(mixed $date): string
    {
        $timestamp = self::parseTimestamp($date);
        return $timestamp === null ? '' : date('Ymd', $timestamp);
    }

    private static function parseTimestamp(mixed $date): ?int
    {
        if (!is_scalar($date) && !($date instanceof \Stringable)) {
            return null;
        }

        $value = (string) $date;
        // strtotime normalizes the legacy zero-date placeholder to a real timestamp.
        if (str_contains($value, '0000-00-00')) {
            return null;
        }

        $timestamp = strtotime($value);
        return $timestamp === false ? null : $timestamp;
    }
}
