<?php

/**
 * Clinical decision rule reminder interval type
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

/**
 * enum
 * @author aron
 */
class ReminderIntervalType
{
    public function __construct(public string $code, public string $lbl)
    {
    }

    /**
     *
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
        $map = [
            'clinical' => new ReminderIntervalType('clinical', xl('Clinical')),
            'patient' => new ReminderIntervalType('patient', xl('Patient'))
        ];
        return $map;
    }
}
