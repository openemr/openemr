<?php

/**
 * Saves the pharmacies chosen in the Weno widget on the patient dashboard.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(dirname(__DIR__, 5) . "/interface/globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\WenoModule\Services\PharmacyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

if (!AclMain::aclCheckCore('patients', 'rx')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/rx: Update Pharmacy", xl("Update Pharmacy"));
}

$data = json_decode(file_get_contents('php://input'), true);

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!CsrfUtils::verifyCsrfToken($data["csrf_token_form"], session: $session)) {
    CsrfUtils::csrfNotVerified();
}

$pharmacyService = new PharmacyService();
$pid = $data['pid'] ?? 0;

$sql = "SELECT primary_ncpdp, alternate_ncpdp, is_history, search_persist FROM weno_assigned_pharmacy WHERE pid = ? LIMIT 1";
$result = sqlQuery($sql, [$pid]);

if (!$result) {
    $persist = [
        'all_day' => '',
        'weno_only' => '',
        'weno_coverage' => 'Local',
        'weno_zipcode' => '',
        'weno_city' => '',
        'weno_state' => '',
    ];
    $persist = json_encode($persist);
} else {
    $persist = $result['search_persist'] ?? '';
}

$updateData = [
    "primary_pharmacy" => $data['primary'] ?? '',
    "alternate_pharmacy" => $data['alternate'] ?? '',
    "search_persist" => $persist
];

try {
    $pharmacyService->updatePatientWenoPharmacy($data['pid'], $updateData);
} catch (SqlQueryException $e) {
    ServiceContainer::getLogger()->error('Failed to save the Weno pharmacy selection', ['exception' => $e]);
    (new RequestTerminator())->respond(new JsonResponse(
        ['status' => 'error', 'message' => 'Pharmacy selection was not saved'],
        Response::HTTP_INTERNAL_SERVER_ERROR,
    ));
}
// TODO: query weno_assigned_pharmacy if $result is now unique for primary_ncpdp or alternate_ncpdp and add back as history
echo text(json_encode(['status' => 'success', 'message' => 'Pharmacy selection saved successfully']));
exit;
