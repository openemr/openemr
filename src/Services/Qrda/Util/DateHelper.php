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
    public static function format_datetime_cqm($datetime): ?string
    {
        if (empty($datetime)) {
            return null;
        }
        $timestamp = strtotime((string) $datetime);
        if ($timestamp === false) {
            return null;
        }
        return date('Y-m-d\TH:i:s', $timestamp) . ".000+00:00";
    }

    /**
     * For QRDA XML exports, this is the datetime format
     */
    public static function format_datetime($datetime): ?string
    {
        if (empty($datetime)) {
            return null;
        }
        $timestamp = strtotime((string) $datetime);
        if ($timestamp === false) {
            return null;
        }
        return date('YmdHis', $timestamp);
    }

    public static function format_date($date): string
    {
        $timestamp = strtotime((string) $date);
        if ($timestamp === false) {
            return '';
        }
        return date('Ymd', $timestamp);
    }
}
