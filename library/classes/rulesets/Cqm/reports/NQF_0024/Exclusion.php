<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek Inc
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0024_Exclusion implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Exclusion";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        //Also exclude patients with a diagnosis of pregnancy during the measurement period.
        return Helper::check(ClinicalType::DIAGNOSIS, Diagnosis::PREGNANCY, $patient, $beginDate, $endDate);
    }
}
