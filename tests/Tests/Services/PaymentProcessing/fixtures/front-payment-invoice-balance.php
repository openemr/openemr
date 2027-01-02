<?php

/**
 * Posts one Invoice Balance payment through interface/patient_file/front_payment.php.
 *
 * Usage: php front-payment-invoice-balance.php <pid> <encounter> <amount>
 *
 * The page runs in its own process because it is a request handler that sends a
 * full HTML response and relies on the request globals.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$arguments = $argv ?? [];
if (php_sapi_name() !== 'cli' || count($arguments) !== 4) {
    fwrite(STDERR, "Usage: php front-payment-invoice-balance.php <pid> <encounter> <amount>\n");
    exit(2);
}

$projectDir = dirname(__DIR__, 5);
$patientId = (string) $arguments[1];
$encounterId = (string) $arguments[2];
$paymentAmount = (string) $arguments[3];

$_GET['site'] = 'default';
$ignoreAuth = true;
require_once $projectDir . '/interface/globals.php';

$session = OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$session->set('authUser', 'admin');
$session->set('authUserID', 1);
$session->set('authProvider', 'Default');
$session->set('site_id', 'default');
$session->set('authorized', 1);
$session->set('userauthorized', 1);
OpenEMR\Common\Csrf\CsrfUtils::setupCsrfKey($session);
// The page saves a payment only for a patient whose payment page was opened in this session.
OpenEMR\PaymentProcessing\PaymentPagePatients::add((int) $patientId);

$_POST = [
    'form_save' => 'Save',
    'csrf_token_form' => OpenEMR\Common\Csrf\CsrfUtils::collectCsrfToken($session),
    'form_pid' => $patientId,
    'form_method' => 'cash',
    'form_source' => '',
    'radio_type_of_payment' => 'invoice_balance',
    'form_upay' => [$encounterId => $paymentAmount],
];
$_REQUEST = array_merge($_REQUEST, $_POST);
$_SERVER['REQUEST_METHOD'] = 'POST';

// globals.php built the current request before the POST body was set, so rebuild it.
$currentRequest = new ReflectionClass(OpenEMR\Common\Http\CurrentRequest::class);
foreach ($currentRequest->getProperties() as $property) {
    if ($property->isStatic()) {
        $property->setValue(null, null);
    }
}

chdir($projectDir . '/interface/patient_file');
ob_start();
require $projectDir . '/interface/patient_file/front_payment.php';
$output = (string) ob_get_clean();

if (str_contains($output, 'CSRF') || str_contains($output, 'Not Authorized')) {
    fwrite(STDERR, "front_payment.php refused the request\n");
    exit(1);
}

fwrite(STDOUT, "posted\n");
