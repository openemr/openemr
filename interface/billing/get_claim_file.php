<?php

/**
 * get_claim_file.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../globals.php");
require_once \OpenEMR\Core\OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/config.php";

use OpenEMR\Billing\BillingProcessor\ClaimFileLocator;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use Symfony\Component\HttpFoundation\Response;

if (!AclMain::aclCheckCore('acct', 'eob', '', 'write') && !AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/eob or acct/bill: Billing Manager", xl("Billing Manager"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

// The key contains the filename
$query = CurrentRequest::get()->query;
$rawKey = $query->getString('key');
$fname = convert_safe_file_dir_name($rawKey);
$location = $query->getString('location');
$partnerId = $query->get('partner');
$deleteTemp = $query->get('delete') == 1;

$locator = new ClaimFileLocator();
$result = $locator->read($fname, $location, $partnerId);

if ($result === null) {
    echo xlt("The claim file: ") . text($rawKey) . xlt(" could not be accessed.");
} else {
    $response = new Response($result['contents'], Response::HTTP_OK, [
        'Pragma' => 'public',
        'Expires' => '0',
        'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
        'Content-Type' => $result['contentType'],
        'Content-Length' => (string) strlen($result['contents']),
        'Content-Disposition' => 'attachment; filename=' . basename($fname),
    ]);
    $response->send();

    if ($deleteTemp && $result['cleanup'] !== null) {
        ($result['cleanup'])();
    }
}

exit;
