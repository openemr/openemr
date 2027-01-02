<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once "../interface/globals.php";

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Rx\PrescriptionDeletion;

// ensure user has proper access
if (!AclMain::aclCheckCore('patients', 'rx', '', 'write')) {
    echo xlt('ACL Administration Not Authorized');
    exit;
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$id = CurrentRequest::get()->request->getInt('drugid');
if ($id > 0) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    $authUser = $session->get('authUser');
    $authProvider = $session->get('authProvider');
    // A failure reaches the error handler, which answers 500 so that the prescription list reports it.
    (new PrescriptionDeletion(
        EventAuditLogger::getInstance(),
        ServiceContainer::getLogger(),
        is_string($authUser) ? $authUser : '',
        is_string($authProvider) ? $authProvider : '',
    ))->delete($id);
}
echo xlt("Finished Deleting");
