<?php

/**
 * phpGACL admin page that searches for objects.
 *
 * Original code from phpGACL - Generic Access Control List
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://www.gnu.org/licenses/old-licenses/lgpl-2.1.html GNU Lesser General Public License 2.1
 */

// First make sure user has access
require_once("../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;

// Ensure user has proper access
if (!AclMain::aclCheckCore('admin', 'acl', '', 'write')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/acl write: ACL Administration", xl("ACL Administration"));
}

require_once('gacl_admin.inc.php');

/** @var \OpenEMR\Gacl\GaclAdminApi $gacl_api */
/** @var \ADOConnection $db */
/** @var \Smarty $smarty */

$object_type = match (strtolower((string) $_GET['object_type'])) {
    'axo' => 'axo',
    default => 'aro',
};

switch ($_GET['action']) {
    case 'Search':
        $gacl_api->debug_text('Submit!!');

        // Callback for array_walk() that trims, lowercases and quotes each entry.
        function array_walk_trim(&$array_field): void
        {
            global $db;
            $array_field = $db->qStr(strtolower(trim((string) $array_field)));
        }

        $value_search_str = trim((string) $_GET['value_search_str']);
        $name_search_str = trim((string) $_GET['name_search_str']);

        $exploded_value_search_str = explode("\n", $value_search_str);
        $exploded_name_search_str = explode("\n", $name_search_str);

        if (count($exploded_value_search_str) > 1 || count($exploded_name_search_str) > 1) {
            // Given a list, match any line in it.
            array_walk($exploded_value_search_str, array_walk_trim(...));
            array_walk($exploded_name_search_str, array_walk_trim(...));
        } else {
            if ($value_search_str != '') {
                $value_search_str .= '%';
            }

            if ($name_search_str != '') {
                $name_search_str .= '%';
            }
        }

        // Search
        $query = '
			SELECT	section_value,value,name
			FROM	' . $gacl_api->_db_table_prefix . $object_type . '
			WHERE	section_value=' . $db->qStr($_GET['section_value']) . '
			AND		(';

        if (count($exploded_value_search_str) > 1) {
            $query .= 'lower(value) IN (' . implode(',', $exploded_value_search_str) . ')';
        } else {
            $query .= 'lower(value) LIKE ' . $db->qStr($value_search_str);
        }

        $query .= ' OR ';

        if (count($exploded_name_search_str) > 1) {
            $query .= 'lower(name) IN (' . implode(',', $exploded_name_search_str) . ')';
        } else {
            $query .= 'lower(name) LIKE ' . $db->qStr($name_search_str);
        }

        $query .= ')
			ORDER BY section_value,order_value,name';
        $rs = $db->SelectLimit($query, $gacl_api->_max_search_return_items);

        $options_objects = [];
        $total_rows = 0;

        if (is_object($rs)) {
            $total_rows = $rs->recordCount();

            while ($row = $rs->FetchRow()) {
                [$section_value, $value, $name] = $row;
                $options_objects[attr($value)] = attr($name);
            }
        }

        $smarty->assign('options_objects', $options_objects);
        $smarty->assign('total_rows', $total_rows);

        $smarty->assign('value_search_str', $_GET['value_search_str']);
        $smarty->assign('name_search_str', $_GET['name_search_str']);

        // Fall through to assign the values that every request needs.
    default:
        $smarty->assign('src_form', $_GET['src_form']);
        $smarty->assign('section_value', $_GET['section_value']);
        $smarty->assign('section_value_name', ucfirst((string) $_GET['section_value']));
        $smarty->assign('object_type', $object_type);
        $smarty->assign('object_type_name', strtoupper($object_type));

        break;
}

$smarty->assign('current', $object_type . '_search');
$smarty->assign('page_title', strtoupper($object_type) . ' Search');

$smarty->assign('phpgacl_version', $gacl_api->get_version());
$smarty->assign('phpgacl_schema_version', $gacl_api->get_schema_version());

$smarty->display('phpgacl/object_search.tpl');
