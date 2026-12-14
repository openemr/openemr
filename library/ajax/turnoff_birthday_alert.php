<?php

/**
 * Turn off/on Birthday alert .
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sharon Cohen <sharonco@matrix.co.il>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017 Sharon Cohen <sharonco@matrix.co.il>
 * @copyright Copyright (c) 2017-2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Reminder\BirthdayReminder;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// Same permission as the birthday alert popup that posts here.
if (!AclMain::aclCheckCore('patients', 'appt')) {
    AccessDeniedHelper::deny('turnoff_birthday_alert.php: patients/appt required');
}

$request = CurrentRequest::get()->request;
$pid = $request->getInt('pid');
// The alert setting belongs to the signed-in user.
$userId = $session->get('authUserID');

if ($pid > 0 && is_numeric($userId)) {
    $birthdayReminder = new BirthdayReminder($pid, $userId);
    $birthdayReminder->birthdayAlertResponse($request->getString('turnOff'));
}
