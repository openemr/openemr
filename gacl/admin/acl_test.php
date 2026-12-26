<?php

/*
meinhard_jahn@web.de, 20041102: link to acl_test2.php and acl_test3.php
*/
/*
if (!empty($_GET['debug'])) {
    $debug = $_GET['debug'];
}
*/
//First make sure user has access
require_once("../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;

//ensure user has proper access
if (!AclMain::aclCheckCore('admin', 'acl', '', 'write')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/acl write: ACL Administration", xl("ACL Administration"));
}

@set_time_limit(600);

require_once('../profiler.inc.php');
$profiler = new Profiler(true, true);

require_once("gacl_admin.inc.php");

/** @var \OpenEMR\Gacl\GaclAdminApi $gacl_api */
/** @var \ADOConnection $db */
/** @var \Smarty $smarty */

$smarty->assign("return_page", CurrentRequest::get()->server->getString('PHP_SELF'));

$smarty->assign('current', 'acl_test');
$smarty->assign('page_title', 'ACL Test');

$smarty->assign("phpgacl_version", $gacl_api->get_version());
$smarty->assign("phpgacl_schema_version", $gacl_api->get_schema_version());

$smarty->display('phpgacl/acl_test.tpl');
?>
