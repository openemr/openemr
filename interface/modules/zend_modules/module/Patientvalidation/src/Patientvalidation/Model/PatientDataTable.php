<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dror Golan <drorgo@matrix.co.il>
 * @copyright Copyright (c) 2016 Matrix Israel
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 *
 * LICENSE: This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 3
 * of the License, or (at your option) any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see
 * http://www.gnu.org/licenses/licenses.html#GPL
 */

namespace Patientvalidation\Model;

use OpenEMR\Common\Database\QueryUtils;

class PatientDataTable
{
    /**
     * @return list<array<string, mixed>>
     */
    public function getPatients(array $parameters)
    {
        $sql = " SELECT * FROM patient_data WHERE fname like  ? OR lname like ? OR DOB like ?  OR pubpid = ?";
        $params = [$parameters['fname'], $parameters['lname'], $parameters['DOB'], $parameters['pubpid'] ?? ''];
        return QueryUtils::fetchRecords($sql, $params);
    }
}
