<?php

/**
 * This file contains functions that manage custom user
 * settings
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2011-2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");
require_once(__DIR__ . "/../clinical_rules.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

if (!AclMain::aclCheckCore('patients', 'med', '', ['write', 'addonly'])) {
    AccessDeniedHelper::deny('plan_setting.php: patients/med write required', format: AccessDeniedResponseFormat::Json);
}

$request = CurrentRequest::get()->request;
$plan = $request->getString('plan');
$type = $request->getString('type');
$setting = $request->getString('setting');
$patientId = $request->getInt('patient_id');

// set the rule setting for patient (ensure all variables exist)
if ($plan !== '' && $type !== '' && $setting !== '' && $patientId > 0) {
    set_plan_activity_patient($plan, $type, $setting, $patientId);
}
