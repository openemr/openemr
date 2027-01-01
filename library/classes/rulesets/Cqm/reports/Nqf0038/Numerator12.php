<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0038Numerator12 implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator 12";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        return Immunizations::checkDtap($patient, $beginDate, $endDate) &&
            Immunizations::checkIpv($patient, $beginDate, $endDate) &&
            ( Immunizations::checkMmr($patient, $beginDate, $endDate) &&
               !Helper::checkAllergy(Allergy::POLYMYXIN, $patient, $patient->dob, $endDate) ) &&
            Immunizations::checkVzv($patient, $beginDate, $endDate) &&
            Immunizations::checkHepB($patient, $beginDate, $endDate) &&
            Immunizations::checkPheumococcal($patient, $beginDate, $endDate);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0038Numerator12::class, 'NQF_0038_Numerator12');
