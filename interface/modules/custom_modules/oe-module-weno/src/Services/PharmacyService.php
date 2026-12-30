<?php

/**
 * WenoPharmacyService
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kofi Appiah <kkappiah@medsov.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023-2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Omega Systems Group International. <info@omegasystemsgroup.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\WenoModule\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

class PharmacyService
{
    public function __construct()
    {
    }

    /**
     * @throws SqlQueryException when the pharmacies could not be saved
     */
    public function createWenoPharmaciesForPatient($pid, $data): void
    {
        $primary = $data['primary_pharmacy'] ?? '';
        $alternate = $data['alternate_pharmacy'] ?? '';
        if ($primary === '' && $alternate === '') {
            return;
        }
        $sql = "INSERT INTO weno_assigned_pharmacy SET ";
        $sql .= "pid = ?,";
        $sql .= "primary_ncpdp = ?,";
        $sql .= "alternate_ncpdp = ?, ";
        $sql .= "search_persist = ? ";

        QueryUtils::sqlInsert($sql, [
            $pid,
            $primary,
            $alternate,
            $data['search_persist'],
        ]);
    }

    /**
     * @throws SqlQueryException when the pharmacies could not be saved
     */
    public function updatePatientWenoPharmacy($pid, $data): void
    {
        // check if pharmacies already exist for patient
        if (!$this->getWenoPharmacy($pid)) {
            $this->createWenoPharmaciesForPatient($pid, $data);
            return;
        }
        $sql = "UPDATE weno_assigned_pharmacy SET ";
        $sql .= "primary_ncpdp = ?, ";
        $sql .= "alternate_ncpdp = ?, ";
        $sql .= "search_persist = ? ";
        $sql .= "WHERE pid = ?";

        QueryUtils::sqlStatementThrowException($sql, [
            $data['primary_pharmacy'],
            $data['alternate_pharmacy'],
            $data['search_persist'],
            $pid
        ]);
    }

    public function getWenoLastSearch($pid)
    {
        $sql = "SELECT `search_persist` FROM weno_assigned_pharmacy WHERE pid = ?";
        return json_decode(sqlQuery($sql, [$pid])['search_persist'] ?? '');
    }

    public function getWenoPrimaryPharm($pid): false|array|null
    {
        $sql = "SELECT wap.pid, wap.primary_ncpdp, wp.business_name, ";
        $sql .= "wp.city, wp.address_line_1, wp.ncpdp_safe, wp.state FROM weno_assigned_pharmacy wap ";
        $sql .= "INNER JOIN weno_pharmacy wp ON wap.primary_ncpdp = wp.ncpdp_safe ";
        $sql .= "WHERE wap.pid = ?";

        return sqlQuery($sql, [$pid]);
    }

    public function getWenoAlternatePharm($pid): false|array|null
    {
        $sql = "SELECT wap.pid, wap.alternate_ncpdp, wp.business_name, ";
        $sql .= "wp.city, wp.address_line_1, wp.ncpdp_safe, wp.state FROM weno_assigned_pharmacy wap ";
        $sql .= "INNER JOIN weno_pharmacy wp ON wap.alternate_ncpdp = wp.ncpdp_safe ";
        $sql .= "WHERE wap.pid = ?";

        return sqlQuery($sql, [$pid]);
    }

    public function removeWenoPharmacies(): void
    {
        $sql = "TRUNCATE TABLE weno_pharmacy";
        sqlStatement($sql);
    }

    public function checkWenoDb(): bool
    {
        $has_data = sqlQuery("SELECT 1 FROM weno_pharmacy LIMIT 1");

        return is_array($has_data) && $has_data !== [];
    }

    /**
     * @return array<mixed>|false
     * @throws SqlQueryException
     */
    public function getWenoPharmacy($pid): array|false
    {
        $sql = "SELECT * FROM weno_assigned_pharmacy WHERE pid = ?";

        return QueryUtils::querySingleRow($sql, [$pid]);
    }
}
