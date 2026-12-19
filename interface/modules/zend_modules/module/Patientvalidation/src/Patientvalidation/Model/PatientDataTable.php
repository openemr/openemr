<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dror Golan <drorgo@matrix.co.il>
 * @copyright Copyright (c) 2016 matrix israel
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Patientvalidation\Model;

use OpenEMR\Common\Database\QueryUtils;

class PatientDataTable
{
    /**
     * @param array $parameters
     * @return list<array<string, mixed>>
     */
    public function getPatients(array $parameters)
    {
        $sql = " SELECT * FROM patient_data WHERE fname like  ? OR lname like ? OR DOB like ?  OR pubpid = ?";
        $params = [$parameters['fname'], $parameters['lname'], $parameters['DOB'], $parameters['pubpid'] ?? ''];
        return QueryUtils::fetchRecords($sql, $params);
    }
}
