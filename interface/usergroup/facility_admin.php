<?php

/**
 * facility_admin.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\POSRef;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FacilityService;
use OpenEMR\Services\ListService;

// Ensure authorized
if (!AclMain::aclCheckCore('admin', 'users')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/users: Facility Admin", xl("Facility Admin"));
}

$facilityService = new FacilityService();
$listService = new ListService();

$alertmsg = '';
$use_validate_js = 1;
require_once(OEGlobalsBag::getInstance()->getSrcDir() . "/validation/validation_script.js.php");
// Gets validation rules from Page Validation list.
// Note that for technical reasons, we are bypassing the standard validateUsingPageRules() call.
$rules = collectValidationPageRules("/interface/usergroup/facilities_add.php");

$my_fid = $_GET['fid'] ?? '';
$pc = new POSRef();
$resPBE = $facilityService->getPrimaryBusinessEntity(["excludedId" => ($my_fid ?? null)]);
$disabled = (!empty($resPBE) && count($resPBE) > 0) ? 'disabled' : '';

$args = [
    'collectThis' => (empty($rules)) ? "undefined" : json_sanitize($rules["facility-add"]["rules"]),
    'forceClose' => isset($_POST["mode"]) && $_POST["mode"] == "facility",
    'erxEnabled' => OEGlobalsBag::getInstance()->getBoolean('erx_enable'),
    'alertMsg' => (bool) trim($alertmsg),
    'disablePBE' => $disabled,
    'pos_code' => $pc->get_pos_ref(),
    'mode' => 'edit',
    'my_fid' => $my_fid,
    'organization_types' => $listService->getOptionsByListName('organization-type', ['activity' => '1']),
    'stateListId' => OEGlobalsBag::getInstance()->getString('state_list'),
    'countryListId' => OEGlobalsBag::getInstance()->getString('country_list'),
    'facility' => $facilityService->getById($my_fid),
];

$t = ServiceContainer::getTwig();
echo $t->render("super/facilities/form.html.twig", $args);
