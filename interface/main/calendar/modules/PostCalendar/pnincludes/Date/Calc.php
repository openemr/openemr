<?php

/**
 * Date_Calc calculates and formats calendar dates
 *
 * It does not rely on 32-bit system date stamps, so you can display
 * calendars and compare dates before 1970 and after 2038.
 *
 * This source file is subject to version 2.02 of the PHP license,
 * that is bundled with this package in the file LICENSE, and is
 * available at through the world-wide-web at
 * http://www.php.net/license/2_02.txt.
 * If you did not receive a copy of the PHP license and are unable to
 * obtain it through the world-wide-web, please send a note to
 * license@php.net so we can mail you a copy immediately.
 *
 * Clause 4 of that license also allows use under any later version the PHP
 * Group publishes. OpenEMR uses this file under version 4, the 3-clause BSD
 * license (https://www.php.net/license/4_0.txt):
 *
 * Redistribution and use in source and binary forms, with or without
 * modification, are permitted provided that the following conditions are met:
 *
 * 1. Redistributions of source code must retain the above copyright notice, this
 *    list of conditions and the following disclaimer.
 *
 * 2. Redistributions in binary form must reproduce the above copyright notice,
 *    this list of conditions and the following disclaimer in the documentation
 *    and/or other materials provided with the distribution.
 *
 * 3. Neither the name of the copyright holder nor the names of its
 *    contributors may be used to endorse or promote products derived from
 *    this software without specific prior written permission.
 *
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS"
 * AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE
 * IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
 * DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE
 * FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL
 * DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR
 * SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER
 * CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY,
 * OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE
 * OF THIS SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Monte Ohrt <monte@ispi.net>
 * @copyright Copyright (c) 1999, 2000 ispi
 * @license   https://opensource.org/licenses/BSD-3-Clause BSD-3-Clause
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace,Squiz.Classes.ValidClassName.NotPascalCase -- PEAR's own global class name, kept for code outside core that uses it

//This provides a cross-platform alternative to strftime() for when it will be removed from PHP.
use function PHP81_BC\strftime;

class Date_Calc
{
    /**
     * Returns the current local date. NOTE: This function
     * retrieves the local date using strftime(), which may
     * or may not be 32-bit safe on your system.
     *
     * @param string $format the strftime() format to return the date
     *
     * @access public
     *
     * @return string the current date in specified format
     */

    public static function dateNow($format = "%Y%m%d"): string
    {
        return(strftime($format, time()));
    }

    /**
     * Returns true for valid date, false for invalid date.
     *
     * @param string $year year in format CCYY
     * @param string $month month in format MM
     * @param string $day day in format DD
     *
     * @access public
     *
     * @return bool true/false
     */

    public static function isValidDate($day, $month, $year): bool
    {

        if (empty($year) || empty($month) || empty($day)) {
            return false;
        }

        return ctype_digit((string) $year)
            && ctype_digit((string) $month)
            && ctype_digit((string) $day)
            && $year <= 9999
            && $month >= 1 && $month <= 12
            && $day >= 1
            && $day <= self::daysInMonth($month, $year);
    }

    public static function isLeapYear($year = ""): bool
    {

        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (strlen((string) $year) !== 4) {
            return false;
        }

        if (preg_match("/\D/", (string) $year)) {
            return false;
        }

        return (($year % 4 == 0 && $year % 100 != 0) || $year % 400 == 0);
    }

    /**
     * Returns day of week for given date, 0=Sunday
     *
     * @param string $year year in format CCYY, default is current local year
     * @param string $month month in format MM, default is current local month
     * @param string $day day in format DD, default is current local day
     *
     * @access public
     *
     * @return float $weekday_number
     */

    public static function dayOfWeek($day = "", $month = "", $year = ""): float
    {

        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        // Normalize to int so PHP 8.3 arithmetic operators do not trip on
        // string operands (deprecated) and downstream % / operations narrow
        // to int rather than mixed.
        $year = (int) $year;
        $month = (int) $month;
        $day = (int) $day;

        if ($month > 2) {
            $month -= 2;
        } else {
            $month += 10;
            $year -= 1;
        }

        $day =     ( floor((13 * $month - 1) / 5) +
                $day + ($year % 100) +
                floor(($year % 100) / 4) +
                floor(($year / 100) / 4) - 2 *
                floor($year / 100) + 77);

        return $day - 7 * floor($day / 7);
    }

    /**
     * Returns week of the year, first Sunday is first day of first week
     *
     * @param string $day day in format DD
     * @param string $month month in format MM
     * @param string $year year in format CCYY
     *
     * @access public
     *
     * @return float $week_number
     */

    public static function weekOfYear($day, $month, $year): float
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        $week_year = $year - 1501;
        $week_day = $week_year * 365 + floor($week_year / 4) - 29872 + 1
                - floor($week_year / 100) + floor(($week_year - 300) / 400);

        return ceil((Date_Calc::julianDate($day, $month, $year) + floor(($week_day + 4) % 7)) / 7);
    }

    /**
     * Returns number of days since 31 December of year before given date.
     *
     * @param string $year year in format CCYY, default is current local year
     * @param string $month month in format MM, default is current local month
     * @param string $day day in format DD, default is current local day
     *
     * @access public
     *
     * @return int $julian
     */

    public static function julianDate($day = "", $month = "", $year = "")
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        $days = [0,31,59,90,120,151,181,212,243,273,304,334];

        $julian = ($days[$month - 1] + $day);

        if ($month > 2 && Date_Calc::isLeapYear($year)) {
            $julian++;
        }

        return($julian);
    }

    /**
     * Returns date of begin of next month of given date.
     *
     * @param string $year year in format CCYY, default current local year
     * @param string $month month in format MM, default current local month
     * @param string $day day in format DD, default current local day
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string date in given format
     */

    public static function beginOfNextMonth($day = "", $month = "", $year = "", $format = "%Y%m%d"): string
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        if ($month < 12) {
            $month++;
            $day = 1;
        } else {
            $year++;
            $month = 1;
            $day = 1;
        }

        return Date_Calc::dateFormat($day, $month, $year, $format);
    }

    /**
     * Returns date of the first day of previous month of given date.
     *
     * @param string $year year in format CCYY, default current local year
     * @param string $month month in format MM, default current local month
     * @param string $day day in format DD, default current local day
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string date in given format
     */

    public static function beginOfPrevMonth($day = "", $month = "", $year = "", $format = "%Y%m%d"): string
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        // Normalize to int for arithmetic; cast back to string at the
        // dateFormat call site since that helper is string-typed.
        $year = (int) $year;
        $month = (int) $month;

        if ($month > 1) {
            $month -= 1;
            $day = 1;
        } else {
            $year -= 1;
            $month = 12;
            $day = 1;
        }

        return Date_Calc::dateFormat((string) $day, (string) $month, (string) $year, $format);
    }

    /**
     * Returns date of day after given date.
     *
     * @param string $year year in format CCYY, default current local year
     * @param string $month month in format MM, default current local month
     * @param string $day day in format DD, default current local day
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string date in given format
     */

    public static function nextDay($day = "", $month = "", $year = "", $format = "%Y%m%d"): string
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        $days = Date_Calc::dateToDays($day, $month, $year);

        return(Date_Calc::daysToDate($days + 1, $format));
    }

    /**
     * Returns date of day before given date.
     *
     * @param string $year year in format CCYY, default current local year
     * @param string $month month in format MM, default current local month
     * @param string $day day in format DD, default current local day
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string date in given format
     */

    public static function prevDay($day = "", $month = "", $year = "", $format = "%Y%m%d"): string
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        $days = Date_Calc::dateToDays($day, $month, $year);

        return(Date_Calc::daysToDate($days - 1, $format));
    }

    /**
     * Find the number of days in the given month.
     *
     * @param string $month month in format MM, default current local month
     *
     * @access public
     *
     * @return int number of days
     */

    public static function daysInMonth($month = "", $year = ""): int
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if ($month == 2) {
            if (Date_Calc::isLeapYear($year)) {
                return 29;
            } else {
                return 28;
            }
        } elseif (in_array($month, [4, 6, 9, 11])) {
            return 30;
        } else {
            return 31;
        }
    }

    /**
     * Converts a date to number of days since a
     * distant unspecified epoch.
     *
     * @param string $year year in format CCYY
     * @param string $month month in format MM
     * @param string $day day in format DD
     *
     * @access public
     *
     * @return float number of days
     */

    public static function dateToDays($day, $month, $year): float
    {

        $century = (int) substr((string) $year, 0, 2);
        $year = (int) substr((string) $year, 2, 2);

        if ($month > 2) {
            $month -= 3;
        } else {
            $month += 9;
            if ($year) {
                $year -= 1;
            } else {
                $year = 99;
                $century -= 1;
            }
        }

        return ( floor((  146097 * $century)    /  4) +
                floor(( 1461 * $year)        /  4) +
                floor(( 153 * $month +  2) /  5) +
                    $day +  1721119);
    }

    /**
     * Converts number of days to a distant unspecified epoch.
     *
     * @param int $days number of days
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string date in specified format
     */

    public static function daysToDate($days, $format = "%Y%m%d"): string
    {

        $days         -=     1721119;
        $century     =    floor(( 4 * $days -  1) /  146097);
        $days        =    floor(4 * $days - 1 - 146097 * $century);
        $day        =    floor($days /  4);

        $year        =    floor(( 4 * $day +  3) /  1461);
        $day        =    floor(4 * $day +  3 -  1461 * $year);
        $day        =    floor(($day +  4) /  4);

        $month        =    floor(( 5 * $day -  3) /  153);
        $day        =    floor(5 * $day -  3 -  153 * $month);
        $day        =    floor(($day +  5) /  5);

        if ($month < 10) {
            $month += 3;
        } else {
            $month -= 9;
            if ($year++ == 99) {
                $year = 0;
                $century++;
            }
        }

        $century = sprintf("%02d", $century);
        $year = sprintf("%02d", $year);

        return(Date_Calc::dateFormat($day, $month, $century . $year, $format));
    }

    /**
     * Calculates the date of the Nth weekday of the month,
     * such as the second Saturday of January 2000.
     *
     * @param string $occurrence occurrence: 1=first, 2=second, 3=third, etc.
     * @param string $dayOfWeek dayOfWeek: 0=Sunday, 1=Monday, etc.
     * @param string $year year in format CCYY
     * @param string $month month in format MM
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string|int date in given format, or -1 when the month has no such weekday
     */

    public static function NWeekdayOfMonth($occurrence, $dayOfWeek, $month, $year, $format = "%Y%m%d")
    {

        $year = sprintf("%04d", $year);
        $month = sprintf("%02d", $month);

        $DOW1day = sprintf("%02d", (($occurrence - 1) * 7 + 1));
        $DOW1 = Date_Calc::dayOfWeek($DOW1day, $month, $year);

        $wdate = ($occurrence - 1) * 7 + 1 +
                (7 + $dayOfWeek - $DOW1) % 7;

        if ($wdate > Date_Calc::daysInMonth($month, $year)) {
                return -1;
        } else {
            return(Date_Calc::dateFormat($wdate, $month, $year, $format));
        }
    }

    /**
     *  Formats the date in the given format, much like
     *  strfmt(). This function is used to alleviate the
     *  problem with 32-bit numbers for dates pre 1970
     *  or post 2038, as strfmt() has on most systems.
     *  Most of the formatting options are compatible.
     *
     *  formatting options:
     *
     *  %a        abbreviated weekday name (Sun, Mon, Tue)
     *  %A        full weekday name (Sunday, Monday, Tuesday)
     *  %b        abbreviated month name (Jan, Feb, Mar)
     *  %B        full month name (January, February, March)
     *  %d        day of month (range 00 to 31)
     *  %e        day of month, single digit (range 0 to 31)
     *  %E        number of days since unspecified epoch (integer)
     *             (%E is useful for passing a date in a URL as
     *             an integer value. Then simply use
     *             daysToDate() to convert back to a date.)
     *  %j        day of year (range 001 to 366)
     *  %m        month as decimal number (range 1 to 12)
     *  %n        newline character (\n)
     *  %t        tab character (\t)
     *  %w        weekday as decimal (0 = Sunday)
     *  %U        week number of current year, first sunday as first week
     *  %y        year as decimal (range 00 to 99)
     *  %Y        year as decimal including century (range 0000 to 9999)
     *  %%        literal '%'
     *
     * @param string $year year in format CCYY
     * @param string $month month in format MM
     * @param string $day day in format DD
     * @param string $format format for returned date
     *
     * @access public
     *
     * @return string date in given format
     */

    public static function dateFormat($day, $month, $year, $format): string
    {
        if (!Date_Calc::isValidDate($day, $month, $year)) {
            $year = Date_Calc::dateNow("%Y");
            $month = Date_Calc::dateNow("%m");
            $day = Date_Calc::dateNow("%d");
        }

        $output = "";

        for ($strpos = 0; $strpos < strlen((string) $format); $strpos++) {
            $char = substr((string) $format, $strpos, 1);
            if ($char === "%") {
                $nextchar = substr((string) $format, $strpos + 1, 1);
                match ($nextchar) {
                    "a" => $output .= Date_Calc::getWeekdayAbbrname($day, $month, $year),
                    "A" => $output .= Date_Calc::getWeekdayFullname($day, $month, $year),
                    "b" => $output .= Date_Calc::getMonthAbbrname($month),
                    "B" => $output .= Date_Calc::getMonthFullname($month),
                    "d" => $output .= sprintf("%02d", $day),
                    "e" => $output .= $day,
                    "E" => $output .= Date_Calc::dateToDays($day, $month, $year),
                    "j" => $output .= Date_Calc::julianDate($day, $month, $year),
                    "m" => $output .= sprintf("%02d", $month),
                    "n" => $output .= "\n",
                    "t" => $output .= "\t",
                    "w" => $output .= Date_Calc::dayOfWeek($day, $month, $year),
                    "U" => $output .= Date_Calc::weekOfYear($day, $month, $year),
                    "y" => $output .= substr((string) $year, 2, 2),
                    "Y" => $output .= $year,
                    "%" => $output .= "%",
                    default => $output .= $char . $nextchar,
                };

                $strpos++;
            } else {
                $output .= $char;
            }
        }

        return $output;
    }

    /**
     * Returns the full month name for the given month
     *
     * @param string $month month in format MM
     *
     * @access public
     *
     * @return string full month name
     */

    public static function getMonthFullname($month)
    {
        $month = (int)$month;

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        $month_names = Date_Calc::getMonthNames();
        return $month_names[$month];
        // getMonthNames returns months with correct indexes
        //return $month_names[($month - 1)];
    }

    /**
     * Returns the abbreviated month name for the given month
     *
     * @param string $month month in format MM
     * @param int $length optional length of abbreviation, default is 3
     *
     * @access public
     *
     * @return string abbreviated month name
     * @see Date_Calc::getMonthFullname
     */

    public static function getMonthAbbrname($month, $length = 3): string
    {
        $month = (int)$month;

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        return substr(Date_Calc::getMonthFullname($month), 0, $length);
    }

    /**
     * Returns the full weekday name for the given date
     *
     * @param string $year year in format CCYY, default current local year
     * @param string $month month in format MM, default current local month
     * @param string $day day in format DD, default current local day
     *
     * @access public
     *
     * @return string full month name
     */

    public static function getWeekdayFullname($day = "", $month = "", $year = "")
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        $weekday_names = Date_Calc::getWeekDays();
        $weekday = Date_Calc::dayOfWeek($day, $month, $year);

        return $weekday_names[$weekday];
    }

    /**
     * Returns the abbreviated weekday name for the given date
     *
     * @param string $year year in format CCYY, default current local year
     * @param string $month month in format MM, default current local month
     * @param string $day day in format DD, default current local day
     * @param int $length optional length of abbreviation, default is 3
     *
     * @access public
     *
     * @return string full month name
     * @see Date_Calc::getWeekdayFullname
     */

    public static function getWeekdayAbbrname($day = "", $month = "", $year = "", $length = 3): string
    {
        if (empty($year)) {
            $year = Date_Calc::dateNow("%Y");
        }

        if (empty($month)) {
            $month = Date_Calc::dateNow("%m");
        }

        if (empty($day)) {
            $day = Date_Calc::dateNow("%d");
        }

        return substr(Date_Calc::getWeekdayFullname($day, $month, $year), 0, $length);
    }

    /**
     * Returns an array of month names
     *
     * Used to take advantage of the setlocale function to return
     * language specific month names.
     * XXX cache values to some global array to avoid preformace hits when called more than once.
     *
     * @return array<int, string> An array of month names
     */
    public static function getMonthNames(): array
    {
        $months = [];
        for ($i = 1; $i < 13; $i++) {
            $months[$i] = strftime('%B', mktime(0, 0, 0, $i, 1, 2001));
        }

        return($months);
    }

    /**
     * Returns an array of week days
     *
     * Used to take advantage of the setlocale function to
     * return language specific week days
     * XXX cache values to some global array to avoid preformace hits when called more than once.
     *
     * @return array<int, string> An array of week day names
     */
    public static function getWeekDays(): array
    {
        $weekdays = [];
        for ($i = 0; $i < 7; $i++) {
            $weekdays[$i] = strftime('%A', mktime(0, 0, 0, 1, $i, 2001));
        }

        return($weekdays);
    }
}
