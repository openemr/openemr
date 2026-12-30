<?php

/**
 * Find the contraception products that match a contraceptive method code
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../../../globals.php");
require_once("../../../../drugs/drugs.inc.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;

function find_contraceptive_methods($contraceptive_code): array
{
    $retval = [];
    $code = "IPPFCM:" . $contraceptive_code;
    $sqlSearch = "SELECT name,drugs.drug_id,related_code, selector FROM drugs, drug_templates"
              . " WHERE related_code like ? "
              . " AND drug_templates.drug_id=drugs.drug_id AND drugs.active = 1 AND drugs.consumable = 0 "
              . " ORDER BY drugs.name, drug_templates.selector, drug_templates.drug_id";
    $results = sqlStatement($sqlSearch, ["%" . $code . "%"]);
    while ($row = sqlFetchArray($results)) {
        if (!isProductSelectable($row['drug_id'])) {
            continue;
        }
        $rel_codes = explode(";", (string) $row['related_code']);
        $match = false;
        foreach ($rel_codes as $cur_code) {
            if ($cur_code === $code) {
                $match = true;
            }
        }
        if ($match) {
            $retval[] = ["name" => $row['name'], "drug_id" => $row['drug_id'], "selector" => $row['selector']];
        }
    }
    return $retval;
}

function get_method_description($contraceptive_code)
{
    $sqlSearch = " SELECT code_text FROM codes "
               . " WHERE code_type = 32 "
               . " AND code = ? AND active = 1";
    $results = sqlStatement($sqlSearch, [$contraceptive_code]);
    if ($results) {
        $row = sqlFetchArray($results);
        return $row['code_text'];
    }
}

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::deny('Unauthorized access to contraception products');
}

$retval = [];
$methods_lookup = [];
if (isset($_REQUEST['methods'])) {
    $methods = $_REQUEST['methods'];
    foreach ($methods as $method_code) {
        if (!isset($methods_lookup[$method_code])) {
            $list = [];
            $list['products'] = find_contraceptive_methods($method_code);
            $list['method'] = get_method_description($method_code);
            $methods_lookup[$method_code] = $list;
            $retval[] = $list;
        }
    }
}



echo json_encode($retval);
