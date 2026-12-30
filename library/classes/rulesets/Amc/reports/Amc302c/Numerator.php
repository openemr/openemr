<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302cNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302c Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Have at least one entry or an indication that no problems are known for the
        // patient recorded as structured data.
        //  (true if an entry in lists_touch or an active entry in lists)
        $firstCheck = sqlQuery("SELECT * FROM `lists_touch` WHERE `pid`=? AND `type`=?", [$patient->id,'medical_problem']);
        $secondCheck = sqlQuery("SELECT * FROM `lists` WHERE `activity`='1' AND `pid`=? AND `type`=?", [$patient->id,'medical_problem']);
        if (!(empty($firstCheck)) || !(empty($secondCheck))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302cNumerator::class, 'AMC_302c_Numerator');
