<?php

/**
 * Clinical decision rule time unit
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalType;

/**
 * todo docs
 * enums
 *
 * @author aron
 */
class TimeUnit
{
    public const WEEK = "week";
    public const MONTH = "month";
    public const YEAR = "year";

    // Deprecated aliases for the old constant names.
    #[\Deprecated('use TimeUnit::WEEK; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Week = self::WEEK; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use TimeUnit::MONTH; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Month = self::MONTH; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use TimeUnit::YEAR; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Year = self::YEAR; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    public function __construct(public string $code, public string $lbl)
    {
    }

    /**
     * @param string $value
     * @return ReminderIntervalType
     */
    public static function from($code)
    {
        $map = self::map();
        return $map[$code] ?? null;
    }

    public static function values()
    {
        $map = self::map();
        return array_values($map);
    }

    private static function map(): array
    {
        return [
            'minute' => new TimeUnit('minute', xl('Minutes')),
            'hour' => new TimeUnit('hour', xl('Hours')),
            'day' => new TimeUnit('day', xl('Days')),
            'week' => new TimeUnit('week', xl('Weeks')),
            'month' => new TimeUnit('month', xl('Months')),
            'year' => new TimeUnit('year', xl('Years')),
            'flu_season' => new TimeUnit('flu_season', xl('Flu season'))
        ];
    }
}
