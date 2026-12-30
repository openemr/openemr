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
 *
 * @author aron
 */
class RuleType
{
    public const ACTIVE_ALERT = "activealert";
    public const PASSIVE_ALERT = "passivealert";
    const CQM = "cqm";
    const AMC = "amc";
    public const PATIENT_REMINDER = "patientreminder";

    // Deprecated aliases for the old constant names.
    #[\Deprecated('use RuleType::ACTIVE_ALERT; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ActiveAlert = self::ACTIVE_ALERT; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleType::PASSIVE_ALERT; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const PassiveAlert = self::PASSIVE_ALERT; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleType::PATIENT_REMINDER; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const PatientReminder = self::PATIENT_REMINDER; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    public function __construct(public $code, public $lbl)
    {
    }

    /**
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
        return [
            self::ACTIVE_ALERT => new RuleType(self::ACTIVE_ALERT, xl('Active Alert')),
            self::PASSIVE_ALERT => new RuleType(self::PASSIVE_ALERT, xl('Passive Alert')),
            // not yet supported
//            self::CQM   =>  new OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleType( self::CQM, xl( 'CQM' ) ),
//            self::AMC   =>  new OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleType( self::AMC, xl( 'AMC' ) ),
            self::PATIENT_REMINDER => new RuleType(self::PATIENT_REMINDER, xl('Patient Reminder'))
        ];
    }
}
