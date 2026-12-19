<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType
 *
 * @author aron
 */
class RuleCriteriaType
{
    // codes
    const ageMin = "age_min";
    const ageMax = "age_max";
    const sex = "sex";
    const diagnosis = "diagnosis";
    const issue = "issue";
    const medication = "medication";
    const allergy = "allergy";
    const surgery = "surgery";
    const lifestyle = "lifestyle";
    const custom = "custom";
    const custom_bucket = "custom_bucket";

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
            self::ageMin => new RuleCriteriaType(self::ageMin, xl('Age min'), 'age_min'),
            self::ageMax => new RuleCriteriaType(self::ageMax, xl('Age max'), 'age_max'),
            self::sex => new RuleCriteriaType(self::sex, xl('Sex'), 'sex'),

            self::issue => new RuleCriteriaType(self::issue, xl('Medical issue'), 'lists'),
            self::diagnosis => new RuleCriteriaType(self::diagnosis, xl('Diagnosis'), 'lists'),
            self::medication => new RuleCriteriaType(self::medication, xl('Medication'), 'lists'),
            self::allergy => new RuleCriteriaType(self::allergy, xl('Allergy'), 'lists'),
            self::surgery => new RuleCriteriaType(self::surgery, xl('Surgery'), 'lists'),

            self::lifestyle => new RuleCriteriaType(self::lifestyle, xl('Lifestyle'), 'database'),
            self::custom => new RuleCriteriaType(self::custom, xl('Custom Table'), 'database'),
            self::custom_bucket => new RuleCriteriaType(self::custom_bucket, xl('Custom'), 'database')
        ];
    }
}
