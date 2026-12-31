<?php

/**
 * AMC 314g_1_2_20 STAGE1 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc314g1220Numerator implements AmcFilterIF
{
    // Still TODO
    // AMC MU2 TODO :
    // 1. Remove the $patArr stuff.
    //
    public $patArr = [];
    public function getTitle(): string
    {
        return "AMC_314g_1_2_20 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate)
    {
        if (!in_array($patient->id, $this->patArr)) {
            $this->patArr[] = $patient->id;
                        //
                        // Still TODO
                        // AMC MU2 TODO :
                        // These mechanism seems really odd. Will need to research this a bit.
                        //
            $docLabQry = "SELECT count(*) as cnt FROM documents d " .
                         "INNER JOIN categories_to_documents cd ON d.id = cd.document_id " .
                         "INNER JOIN categories dlc ON cd.category_id = dlc.id AND dlc.name = 'Lab Report' " .
                         "INNER JOIN patient_data pd ON pd.pid = d.foreign_id " .
                         "WHERE d.foreign_id = ? AND (d.date BETWEEN ? AND ?) ";
            $check = sqlQuery($docLabQry, [$patient->id, $beginDate, $endDate]);
            if ($check['cnt'] > 0) {
                return true;
            } else {
                return false;
            }
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1220Numerator::class, 'AMC_314g_1_2_20_Numerator');
