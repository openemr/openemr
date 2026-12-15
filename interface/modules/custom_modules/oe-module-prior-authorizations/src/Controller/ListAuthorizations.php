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

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;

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

    private static function getAuthsFromModulePriorAuth(): false|array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $sql = "SELECT auth_num FROM module_prior_authorizations WHERE pid = ?";
        $auths = sqlStatement($sql, [$session->get('pid')]);
        $auth_array = [];
        while ($row = sqlFetchArray($auths)) {
            $auth_array[] = $row['auth_num'];
        }
        return $auth_array;
    }

    /**
     * @return void
     * this method is to back populate the module table in case just uses the prior auth form
     * or they have already been using the misc billing options
     * this is a silent function
     */
    public static function insertMissingAuthsFromForm(): void
    {
        $formsAuths = self::formPriorAuth();
        $formMiscBilling = self::formMiscBilling();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $array_merger = array_push($formsAuths, $formMiscBilling) ?? null;
        $moduleAuths = self::getAuthsFromModulePriorAuth() ?? null;
        if (is_array($moduleAuths) && is_array($array_merger)) {
            $insertArray = array_diff($moduleAuths, $array_merger);

            $priorAuthFormInstalled = QueryUtils::existsTable('form_prior_auth');
            foreach ($insertArray as $auth) {
                $dateFrom = null;
                $dateTo = null;
                $getinfo = $priorAuthFormInstalled
                    ? QueryUtils::querySingleRow(
                        'SELECT date_from, date_to FROM `form_prior_auth` WHERE `prior_auth_number` = ? ORDER BY `id` DESC LIMIT 1',
                        [$auth]
                    )
                    : false;
                if (is_array($getinfo)) {
                    $dateFrom = $getinfo['date_from'] ?? null;
                    $dateTo = $getinfo['date_to'] ?? null;
                }
                if ($dateFrom !== null && $dateFrom !== '') {
                    $saveInfoWithDate = <<<'SQL'
                        INSERT INTO `module_prior_authorizations` SET
                            `id` = '', `pid` = ?, `auth_num` = ?, `start_date` = ?, `end_date` = ?
                        SQL;
                    $bindArray = [$session->get('pid'), $auth, $dateFrom, $dateTo];
                    QueryUtils::sqlStatementThrowException($saveInfoWithDate, $bindArray);
                } elseif ($auth !== null && $auth !== '') {
                    $saveInfoWithDate = <<<'SQL'
                        INSERT INTO `module_prior_authorizations` SET
                            `id` = '', `pid` = ?, `auth_num` = ?
                        SQL;
                    $bindArray = [$session->get('pid'), $auth];
                    QueryUtils::sqlStatementThrowException($saveInfoWithDate, $bindArray);
                }
            }
        }
    }
    /**
     * @return array
     * from form prior auth
     */
    private static function formPriorAuth(): false|array
    {
        $doesExist = sqlQuery("SELECT table_name FROM information_schema.tables WHERE table_name = 'form_form_prior_auth'");
        $auths_array = [];
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if (!empty($doesExist)) {
            $sql = "select prior_auth_number from form_prior_auth where pid = ?";
            $auths = sqlStatement($sql, [$session->get('pid')]);
            while ($row = sqlFetchArray($auths)) {
                $auths_array[] = $row['prior_auth_number'];
            }
            return $auths_array;
        }
        return $auths_array;
    }

    /**
     * @return array
     */
    private static function formMiscBilling(): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $sql = "select prior_auth_number from form_misc_billing_options where pid = ?";
        $auths = sqlStatement($sql, [$session->get('pid')]);
        $auths_array = [];
        while ($row = sqlFetchArray($auths)) {
            $auths_array[] = $row['prior_auth_number'];
        }
        return $auths_array;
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
