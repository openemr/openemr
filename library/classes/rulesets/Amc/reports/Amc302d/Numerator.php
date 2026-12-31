<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302dNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302d Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Have at least one entry or an indication that no medications are known for the
        // patient recorded as structured data.
        //  (true if an entry in lists_touch(medication token) or an active entry in lists)
        //  (In the lists_touch, there is also a special case entry to support the NewCropRx module
        //   since that module also manages medications. These special case entries use the prescription_erx
        //   token.)
        $firstCheck = sqlQuery("SELECT * FROM `lists_touch` WHERE `pid`=? AND (`type`=? OR type=?)", [$patient->id,'medication','prescription_erx']);
        $secondCheck = sqlQuery("SELECT * FROM `lists` WHERE `activity`='1' AND `pid`=? AND `type`=?", [$patient->id,'medication']);
        if (!(empty($firstCheck)) || !(empty($secondCheck))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302dNumerator::class, 'AMC_302d_Numerator');
