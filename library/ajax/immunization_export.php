<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author    Stephen Waite <stephen.waite@open-emr.org>
 * @copyright Copyright (c) 2022 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2022-2023 Stephen Waite <stephen.waite@open-emr.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(dirname(__FILE__, 3) . "/interface/globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\{
    Acl\AccessDeniedHelper,
    Acl\AclMain,
    Csrf\CsrfUtils,
    Logging\SystemLogger,
    Session\SessionWrapperFactory,
};
use OpenEMR\Services\SpreadSheetService;
use Symfony\Component\HttpFoundation\Response;

if (!AclMain::aclCheckCore('patients', 'med')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/med: Immunization Registry", xl("Immunization Registry"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

$immunizations = json_decode((string) $_GET['data'], true);

try {
    $spreadsheet = new SpreadSheetService($immunizations, null, 'immunizations');
    if (!empty($spreadsheet->buildSpreadsheet())) {
        $spreadsheet->downloadSpreadsheet('Xls');
    }
} catch (\Throwable $e) {
    $logger = ServiceContainer::getLogger();
    $logger->error('Immunization registry spreadsheet export failed', ['exception' => $e]);
    (new Response('', Response::HTTP_INTERNAL_SERVER_ERROR))->send();
}
