<?php

/**
 * Clinical decision rule type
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
 * Enumerates rule types
 * todo turn this into a real enum
 * @author aron
 */
class RuleType
{
    const ActiveAlert = "activealert";
    const PassiveAlert = "passivealert";
    const CQM = "cqm";
    const AMC = "amc";
    const PatientReminder = "patientreminder";

    public function __construct(public $code, public $lbl)
    {
    }

    /**
     *
     * @param string $value
     * @return RuleType
     */
    public static function from($code)
    {
        $map = self::map();
        return $map[$code];
    }

    public static function values()
    {
        $map = self::map();
        return array_keys($map);
    }

    private static function map(): array
    {
        $map = [
            self::ActiveAlert => new RuleType(self::ActiveAlert, xl('Active Alert')),
            self::PassiveAlert => new RuleType(self::PassiveAlert, xl('Passive Alert')),
            // not yet supported
//            self::CQM   =>  new OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleType( self::CQM, xl( 'CQM' ) ),
//            self::AMC   =>  new OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleType( self::AMC, xl( 'AMC' ) ),
            self::PatientReminder => new RuleType(self::PatientReminder, xl('Patient Reminder'))
        ];
        return $map;
    }
}
