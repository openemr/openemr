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

$request = CurrentRequest::get()->request;
$rule = $request->getString('rule');
$type = $request->getString('type');
$setting = $request->getString('setting');
$patientId = $request->getInt('patient_id');

// Patient reminder settings follow the Patient Reminders page permission;
// clinical alert settings follow the medical record permission. Any other
// setting type is refused.
$allowed = match ($type) {
    'patient_reminder' => AclMain::aclCheckCore('patients', 'reminder', '', 'write'),
    'active_alert', 'passive_alert' => AclMain::aclCheckCore('patients', 'med', '', ['write', 'addonly']),
    default => false,
};
if (!$allowed) {
    AccessDeniedHelper::deny('rule_setting.php: patients/reminder or patients/med write required', format: AccessDeniedResponseFormat::Json);
}

// set the rule setting for patient (ensure all variables exist)
if ($rule !== '' && $setting !== '' && $patientId > 0) {
    set_rule_activity_patient($rule, $type, $setting, $patientId);
}
