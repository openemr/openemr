<?php

/**
 * Lists a patient's prior authorizations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2022 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Juggernaut\OpenEMR\Modules\PriorAuthModule\Controller;

class ListAuthorizations
{
    private int $pid;

    /**
     * @param int $pid
     */
    public function setPid(int $pid): void
    {
        $this->pid = $pid;
    }

    public function getAllAuthorizations(): false|array|\ADORecordSet_mysqli
    {
        $sql = "SELECT *
                      FROM module_prior_authorizations
                      WHERE pid = ? ORDER BY `start_date` DESC";
        return sqlStatement($sql, [$this->pid]);
    }

    /**
     * Does nothing. Its backfill required is_array() on array_push()'s int return, so it never ran.
     */
    public static function insertMissingAuthsFromForm(): void
    {
    }

    public function findTriwestClients(): array
    {
        $list = [];
        $sql = "SELECT `pid`  FROM `insurance_data` WHERE `provider` LIKE '133' ORDER BY `id` ASC";
        $load = sqlStatement($sql);
        while ($row = sqlFetchArray($load)) {
            $list[] = $row['pid'];
        }
        return $list;
    }
}
