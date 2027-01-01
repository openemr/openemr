<?php

/**
 * AMC 302m STAGE2 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302mStg2Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302m_STG2 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        $off_visits = sqlQuery("select count(encounter) as cnt from form_encounter e inner join openemr_postcalendar_categories opc on opc.pc_catid = e.pc_catid where e.pid = ? and e.date >= ? and e.date <= ? and opc.pc_catname = 'office visit'", [$patient->id,$beginDate,$endDate]);
        return $off_visits['cnt'] >= 1;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302mStg2Denominator::class, 'AMC_302m_STG2_Denominator');
