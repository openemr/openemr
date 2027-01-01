<?php

/**
 * CQM NQF 0038(2014) Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf00382014Numerator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        return (Immunizations::checkDtap($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkIpv($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkMmr($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkHib($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkHepB($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkVzv($patient, $beginDate, $endDate) )  ||
            ( Immunizations::checkPheumococcal($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkHepA($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkRotavirus_2014($patient, $beginDate, $endDate) ) ||
            ( Immunizations::checkInfluenza($patient, $beginDate, $endDate) );
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf00382014Numerator::class, 'NQF_0038_2014_Numerator');
