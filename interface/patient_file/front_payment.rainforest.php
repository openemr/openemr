<?php

/**
 * Starts a Rainforest card payment for the payment page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

chdir(dirname(__DIR__, 2));
require_once 'vendor/autoload.php';

use Http\Discovery\Psr17Factory;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PaymentProcessing\PaymentPagePatients;
use OpenEMR\PaymentProcessing\Rainforest\Apis\GetPayinComponentParameters;

$req = (new Psr17Factory())->createServerRequestFromGlobals();
$csrfToken = $req->getHeaderLine('X-CSRF-TOKEN');

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!CsrfUtils::verifyCsrfToken($csrfToken, $session, 'rainforest')) {
    CsrfUtils::csrfNotVerified();
}

require_once 'interface/globals.php';

if (!AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
    AccessDeniedHelper::deny('ACL check failed for acct/bill/write: Rainforest payment', format: AccessDeniedResponseFormat::Json);
}
// The payment is for a patient whose payment page was opened in this session.
$body = json_decode((string) $req->getBody(), true);
$paymentPid = PaymentPagePatients::find(is_array($body) ? ($body['patientId'] ?? null) : null);
if ($paymentPid === null) {
    AccessDeniedHelper::deny('Rainforest payment: payment page was not opened for this patient', format: AccessDeniedResponseFormat::Json);
}

$gb = OEGlobalsBag::getInstance();

$params = GetPayinComponentParameters::parseRawRequest(
    $req,
    $gb,
    trustedPatientId: (string) $paymentPid,
);
header('Content-type: application/json');
echo json_encode($params);
