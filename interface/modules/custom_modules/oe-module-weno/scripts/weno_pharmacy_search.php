<?php

/**
 * weno pharmacy search.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kofi Appiah <kkappiah@medsov.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Kofi Appiah <kkappiah@medsov.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(dirname(__DIR__, 5) . "/interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;

if (!AclMain::aclCheckCore('patients', 'rx')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/rx: Pharmacy Search", xl("Pharmacy Search"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

$params = [];
if (isset($_GET['searchFor']) && $_GET['searchFor'] == 'weno_city') {
    $return_arr = [];
    $term = InputString::of(CurrentRequest::get()->query, 'term');
    $val = $term . '%';
    $params[] = $val;

    $sql = "SELECT city, id FROM weno_pharmacy WHERE city LIKE ? GROUP BY city LIMIT 10";
    $res = sqlStatement($sql, $params);
    while ($row = sqlFetchArray($res)) {
        $return_arr[] = $row['city'];
    }
    echo text(json_encode($return_arr));
}

if (isset($_GET['searchFor']) && $_GET['searchFor'] == 'weno_pharmacy') {
    $term = InputString::of(CurrentRequest::get()->query, 'term');
    $val = '%' . $term . '%';

    $params[] = $val;

    $sql = "SELECT Business_Name, state, ncpdp_safe, city, address_line_1 " . "FROM weno_pharmacy WHERE (`Deleted` IS NULL) AND Business_Name LIKE ?";

    $weno_coverage = $_GET['coverage'] ?? false ?: '';
    $weno_state = $_GET['weno_state'] ?? false ?: '';
    $weno_city = $_GET['weno_city'] ?? false ?: '';
    $weno_zipcode = $_GET['weno_zipcode'] ?? false ?: '';
    $weno_only = $_GET['weno_only'] == 'true' ? 'True' : '';
    $full_day = $_GET['full_day'] == 'true' ? 'Yes' : '';
    $weno_test_pharmacies = ($_GET['test_pharmacy'] ?? '') == 'true' ? 'True' : '';


    // mail order is special case.
    if ($weno_coverage == 'Local') {
        // if a zip, search by it and forget city and state
        if (empty($weno_zipcode)) {
            if (!empty($weno_city)) {
                $sql .= " AND city = ?";
                $params[] = $weno_city;
            }
            if (!empty($weno_state)) {
                $sql .= " AND state = ?";
                $params[] = $weno_state;
            }
        } else {
            $sql .= " AND zipcode_safe = ?";
            $params[] = $weno_zipcode;
        }
    }

    if ($weno_coverage == 'State') {
        $sql .= " AND (`state_wide_mail_order` = 'State') AND (`mail_order_us_state_serviced` = 'All' OR FIND_IN_SET(?, REPLACE (`mail_order_us_state_serviced`, '|', ',' )) > 0)";
        $params[] = trim((string) $weno_state);
    } else {
        $sql .= " AND (state_wide_mail_order = 'Local')";
    }
    // optional filters
    if (!empty($full_day)) {
        $sql .= " AND 24HR = ?";
        $params[] = $full_day;
    }
    if (!empty($weno_test_pharmacies)) {
        $sql .= " AND test_pharmacy = ?";
        $params[] = $weno_test_pharmacies;
    }
    if (!empty($weno_only)) {
        $sql .= " AND on_weno = ?";
        $params[] = $weno_only;
    }

    $sql .= " ORDER BY Business_Name ASC";

    $return_arr = [];
    $res = sqlStatement($sql, $params);
    while ($row = sqlFetchArray($res)) {
        if (strlen((string) $row['ncpdp_safe']) < 8) {
            $return_arr[] = [
                "name" => $row['Business_Name'] . " " . $row['address_line_1'] . " " . $row['city'] . ", " . $row['state'],
                "ncpdp" => $row['ncpdp_safe']
            ];
        }
    }
    echo json_encode($return_arr);
}

if (isset($_GET['searchFor']) && $_GET['searchFor'] == 'weno_drop') {
    $sql = "SELECT Business_Name, state, ncpdp_safe, city, address_line_1 " . "FROM weno_pharmacy WHERE (`Deleted` IS NULL)";

    $weno_coverage = $_GET['coverage'] ?: '';
    $weno_state = $_GET['weno_state'] ?: '';
    $weno_city = $_GET['weno_city'] ?: '';
    $weno_zipcode = $_GET['weno_zipcode'] ?: '';
    $weno_only = $_GET['weno_only'] == 'true' ? 'True' : '';
    $full_day = $_GET['full_day'] == 'true' ? 'Yes' : '';
    $weno_test_pharmacies = $_GET['test_pharmacy'] == 'true' ? 'True' : '';

    // mail order is special case.
    if ($weno_coverage == 'Local') {
        // if a zip, search by it and forget city and state
        if (empty($weno_zipcode)) {
            if (!empty($weno_city)) {
                $sql .= " AND city = ?";
                $params[] = $weno_city;
            }
            if (!empty($weno_state)) {
                $sql .= " AND state = ?";
                $params[] = $weno_state;
            }
        } else {
            $sql .= " AND zipcode_safe = ?";
            $params[] = $weno_zipcode;
        }
    }

    if ($weno_coverage == 'State') {
        $sql .= " AND (`state_wide_mail_order` = 'State') AND (`mail_order_us_state_serviced` = 'All' OR FIND_IN_SET(?, REPLACE (`mail_order_us_state_serviced`, '|', ',' )) > 0)";
        $params[] = trim((string) $weno_state);
    } else {
        $sql .= " AND (state_wide_mail_order = 'Local')";
    }
    // optional filters
    if (!empty($full_day)) {
        $sql .= " AND 24HR = ?";
        $params[] = $full_day;
    }
    if (!empty($weno_test_pharmacies)) {
        $sql .= " AND test_pharmacy = ?";
        $params[] = $weno_test_pharmacies;
    }
    if (!empty($weno_only)) {
        $sql .= " AND on_weno = ?";
        $params[] = $weno_only;
    }
    $sql .= " ORDER BY Business_Name ASC";

    $return_arr = [];
    $res = sqlStatement($sql, $params);
    while ($row = sqlFetchArray($res)) {
        if (strlen((string) $row['ncpdp_safe']) < 8) {
            $return_arr[] = [
                "name" => $row['Business_Name'] . " " . $row['address_line_1'] . " " . $row['city'] . ", " . $row['state'],
                "ncpdp" => $row['ncpdp_safe']
            ];
        }
    }
    echo json_encode($return_arr);
}
