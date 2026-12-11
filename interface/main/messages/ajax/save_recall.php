<?php

/**
 * AJAX endpoint to save a recall (create/update).
 *
 * Accepts legacy/API field names and delegates to RecallService for consistent
 * upsert behavior.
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
use OpenEMR\Common\Database\QueryUtils;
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

if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
    (new JsonResponse(['success' => false, 'message' => xl('Permission denied')], Response::HTTP_FORBIDDEN))->send();
    exit;
}

// Handle both form-data and JSON input
$contentType = $request->headers->get('Content-Type', '') ?? '';
if (str_contains($contentType, 'application/json')) {
    $rawBody = file_get_contents('php://input');
    $decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
    $input = is_array($decoded) ? $decoded : [];
} else {
    $input = $request->request->all();
}

$field = static function (array $source, string $key): string {
    $value = $source[$key] ?? '';
    return is_scalar($value) ? (string) $value : '';
};
$pick = static function (array $source, string ...$keys) use ($field): string {
    foreach ($keys as $key) {
        if (array_key_exists($key, $source)) {
            return $field($source, $key);
        }
    }
    return '';
};

ServiceContainer::getLogger()->debug("Recall save attempt", ['user' => (int) $authUserId]);

// Normalize field names (API + form conventions)
$data = [
    'new_pid' => $pick($input, 'recall_pid', 'pid', 'new_pid'),
    'form_recall_date' => $pick($input, 'recall_date', 'form_recall_date', 'r_eventDate'),
    'new_reason' => $pick($input, 'recall_reason', 'reason', 'new_reason'),
    'new_provider' => $pick($input, 'recall_provider', 'provider', 'new_provider'),
    'new_facility' => $pick($input, 'recall_facility', 'facility', 'new_facility'),
];

$missing = [];
if ($data['new_pid'] === '') {
    $missing[] = 'recall_pid';
}
if ($data['form_recall_date'] === '') {
    $missing[] = 'recall_date';
}
if ($data['new_provider'] === '') {
    $missing[] = 'recall_provider';
}
if ($data['new_facility'] === '') {
    $missing[] = 'recall_facility';
}

if ($missing !== []) {
    ServiceContainer::getLogger()->warning("Missing required fields", ['fields' => $missing]);
    (new JsonResponse([
        'success' => false,
        'message' => xl('Missing required fields') . ": " . implode(', ', $missing),
    ], Response::HTTP_BAD_REQUEST))->send();
    exit;
}

try {
    (new RecallService())->saveWithDemographics($data);

    // Best-effort: return current recall id for this patient
    $recallId = null;
    $rows = QueryUtils::fetchRecords(
        "SELECT r_ID FROM patient_recalls WHERE r_pid = ? ORDER BY r_ID DESC LIMIT 1",
        [$data['new_pid']]
    );
    $lastId = $rows[0]['r_ID'] ?? null;
    if (is_numeric($lastId)) {
        $recallId = (int) $lastId;
    }

    ServiceContainer::getLogger()->info("Recall saved successfully", ['pid' => $data['new_pid'], 'id' => $recallId]);
    (new JsonResponse([
        'success' => true,
        'recall_id' => $recallId,
        'message' => xl('Recall saved successfully'),
    ]))->send();
} catch (\InvalidArgumentException $e) {
    (new JsonResponse(['success' => false, 'message' => $e->getMessage()], Response::HTTP_BAD_REQUEST))->send();
} catch (\RuntimeException $e) {
    ServiceContainer::getLogger()->error("Error saving recall", ['exception' => $e]);
    (new JsonResponse(['success' => false, 'message' => xl('An error occurred while saving the recall')], Response::HTTP_INTERNAL_SERVER_ERROR))->send();
}
