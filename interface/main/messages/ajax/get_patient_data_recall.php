<?php

/**
 * AJAX endpoint to get patient data for recall form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ray Magauran <magauran@medfetch.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\RecallService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

$request = CurrentRequest::get();
$session = SessionWrapperFactory::getInstance()->getActiveSession();

if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), session: $session)) {
    CsrfUtils::csrfNotVerified();
}

$authUserId = $session->get('authUserID');
if (!is_numeric($authUserId) || (int) $authUserId <= 0) {
    (new JsonResponse(['success' => false, 'message' => xl('Unauthorized')], Response::HTTP_UNAUTHORIZED))->send();
    exit;
}

if (!AclMain::aclCheckCore('patients', 'demo', '', ['view', 'write'])) {
    (new JsonResponse(['success' => false, 'message' => xl('Permission denied')], Response::HTTP_FORBIDDEN))->send();
    exit;
}

$pidRaw = $request->request->getString('pid');
$pid = is_numeric($pidRaw) ? (int) $pidRaw : 0;
if ($pid <= 0) {
    (new JsonResponse(['success' => false, 'message' => xl('Patient ID required')], Response::HTTP_BAD_REQUEST))->send();
    exit;
}

$patient = null;
$fetchFailed = false;
try {
    $patient = (new RecallService())->getPatientData($pid);
} catch (\RuntimeException $e) {
    ServiceContainer::getLogger()->error("Error fetching patient data", ['exception' => $e]);
    $fetchFailed = true;
}
if ($fetchFailed) {
    (new JsonResponse(['success' => false, 'message' => xl('An error occurred while fetching patient data')], Response::HTTP_INTERNAL_SERVER_ERROR))->send();
    exit;
}

if ($patient === null) {
    (new JsonResponse(['success' => false, 'message' => xl('Patient not found')], Response::HTTP_NOT_FOUND))->send();
    exit;
}

(new JsonResponse(['success' => true, 'patient' => $patient]))->send();
