<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @copyright Copyright (c) 2011 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

include_once('../../interface/globals.php');
$sql = "select distinct tu_user_id from template_users";
$rs = sqlStatement($sql);
while ($row = sqlFetchArray($rs)) {
    $sql = "select * from template_users join customlists on cl_list_slno=tu_template_id where
 cl_deleted=0 and tu_user_id=?";
    $rs2 = sqlStatement($sql, [$row['tu_user_id']]);
    while ($row2 = sqlFetchArray($rs2)) {
        $sql = "select cl_list_slno from customlists where cl_deleted=0 and cl_list_id=?";
        $rs3 = sqlStatement($sql, [$row2['cl_list_slno']]);
        while ($row3 = sqlFetchArray($rs3)) {
            sqlStatement("insert into template_users (tu_template_id,tu_user_id) values(?,?)", [$row3['cl_list_slno'],$row['tu_user_id']]);
        }
    }
}
