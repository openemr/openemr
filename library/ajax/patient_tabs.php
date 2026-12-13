<?php

/**
 * Open, switch to, close, and list the patients open as patient tabs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Tabs\PatientTabs\PatientTabsEndpoint;
use OpenEMR\Tabs\PatientTabs\PatientTabService;

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// The same gate as the Patient Finder, which lists these fields for any patient.
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::deny('patient_tabs.php: patients/demo required');
}

PatientTabsEndpoint::forCurrentSite(
    PatientTabService::forCurrentSite(),
    OEGlobalsBag::getInstance()->getInt('gbl_pt_max_open', PatientTabService::DEFAULT_MAX_OPEN),
)->respond(CurrentRequest::get(), SessionWrapperFactory::getInstance()->getActiveSession())->send();
