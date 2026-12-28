<?php

/**
 * Clinical decision rule reminder interval range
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
 * enum
 *
 * @author aron
 */
class ReminderIntervalRange
{
    public const WARNING = "pre";
    public const PAST_DUE = "post";

    // Deprecated aliases for the old constant names.
    #[\Deprecated('use ReminderIntervalRange::WARNING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Warning = self::WARNING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use ReminderIntervalRange::PAST_DUE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const PastDue = self::PAST_DUE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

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
        return $map[$code];
    }

    public static function values()
    {
        $map = self::map();
        return array_values($map);
    }

    private static function map(): array
    {
        return [
            'pre' => new ReminderIntervalType('pre', xl('Warning')),
            'post' => new ReminderIntervalType('post', xl('Past due'))
        ];
    }
}
