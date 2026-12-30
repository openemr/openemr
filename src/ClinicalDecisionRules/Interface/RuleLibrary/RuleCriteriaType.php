<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

/**
 * @author aron
 */
class RuleCriteriaType
{
    // codes
    public const AGE_MIN = "age_min";
    public const AGE_MAX = "age_max";
    public const SEX = "sex";
    public const DIAGNOSIS = "diagnosis";
    public const ISSUE = "issue";
    public const MEDICATION = "medication";
    public const ALLERGY = "allergy";
    public const SURGERY = "surgery";
    public const LIFESTYLE = "lifestyle";
    public const CUSTOM = "custom";
    public const CUSTOM_BUCKET = "custom_bucket";

    // Deprecated aliases for the old constant names.
    #[\Deprecated('use RuleCriteriaType::AGE_MIN; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ageMin = self::AGE_MIN; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::AGE_MAX; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ageMax = self::AGE_MAX; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::SEX; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const sex = self::SEX; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::DIAGNOSIS; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const diagnosis = self::DIAGNOSIS; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::ISSUE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const issue = self::ISSUE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::MEDICATION; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const medication = self::MEDICATION; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::ALLERGY; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const allergy = self::ALLERGY; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::SURGERY; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const surgery = self::SURGERY; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::LIFESTYLE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const lifestyle = self::LIFESTYLE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::CUSTOM; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const custom = self::CUSTOM; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use RuleCriteriaType::CUSTOM_BUCKET; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const custom_bucket = self::CUSTOM_BUCKET; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    public function __construct(public $code, public $lbl, public $method)
    {
    }

    /**
     *
     * @param string $value
     * @return RuleCriteriaType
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
            self::AGE_MIN => new RuleCriteriaType(self::AGE_MIN, xl('Age min'), 'age_min'),
            self::AGE_MAX => new RuleCriteriaType(self::AGE_MAX, xl('Age max'), 'age_max'),
            self::SEX => new RuleCriteriaType(self::SEX, xl('Sex'), 'sex'),

            self::ISSUE => new RuleCriteriaType(self::ISSUE, xl('Medical issue'), 'lists'),
            self::DIAGNOSIS => new RuleCriteriaType(self::DIAGNOSIS, xl('Diagnosis'), 'lists'),
            self::MEDICATION => new RuleCriteriaType(self::MEDICATION, xl('Medication'), 'lists'),
            self::ALLERGY => new RuleCriteriaType(self::ALLERGY, xl('Allergy'), 'lists'),
            self::SURGERY => new RuleCriteriaType(self::SURGERY, xl('Surgery'), 'lists'),

            self::LIFESTYLE => new RuleCriteriaType(self::LIFESTYLE, xl('Lifestyle'), 'database'),
            self::CUSTOM => new RuleCriteriaType(self::CUSTOM, xl('Custom Table'), 'database'),
            self::CUSTOM_BUCKET => new RuleCriteriaType(self::CUSTOM_BUCKET, xl('Custom'), 'database')
        ];
    }
}
