<?php

/**
 * AJAX handler for real-time deletions of procedures and specimens
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// Verify CSRF token
if (!CsrfUtils::verifyCsrfToken(InputString::of(CurrentRequest::get()->request, "csrf_token_form") ?? '', session: $session)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'CSRF validation failed']);
    exit;
}

// Verify user has admin/super privileges (consistent with delete.php)
if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::deny('Procedure order deletion access denied', format: AccessDeniedResponseFormat::Json);
}

$action = InputString::of(CurrentRequest::get()->request, 'action') ?? '';
$response = ['success' => false];

try {
    switch ($action) {
        case 'delete_procedure':
            $response = deleteProcedure();
            break;

        case 'delete_specimen':
            $response = deleteSpecimen();
            break;

        default:
            $response['error'] = 'Invalid action';
    }
} catch (\Throwable $e) {
    $response['error'] = $e->getMessage();
}

header('Content-Type: application/json');
echo json_encode($response);
exit;

/**
 * Delete a procedure order code and its related data
 */
function deleteProcedure()
{
    $orderId = (int)($_POST['order_id'] ?? 0);
    $orderSeq = (int)($_POST['order_seq'] ?? 0);

    if (!$orderId || !$orderSeq) {
        return ['success' => false, 'error' => 'Missing required parameters'];
    }

    return QueryUtils::inTransaction(function () use ($orderId, $orderSeq): array {
        // Delete procedure answers (QOE)
        sqlStatement(
            "DELETE FROM procedure_answers
             WHERE procedure_order_id = ? AND procedure_order_seq = ?",
            [$orderId, $orderSeq]
        );

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        // Soft delete specimens (set deleted = 1)
        sqlStatement(
            "UPDATE procedure_specimen
             SET deleted = 1, updated_by = ?
             WHERE procedure_order_id = ? AND procedure_order_seq = ?",
            [($session->get('authUserID')), $orderId, $orderSeq]
        );

        // Hard delete the procedure order code
        sqlStatement(
            "DELETE FROM procedure_order_code
             WHERE procedure_order_id = ? AND procedure_order_seq = ?",
            [$orderId, $orderSeq]
        );

        // Check if this was the last procedure in the order
        $remaining = sqlQuery(
            "SELECT COUNT(*) as cnt FROM procedure_order_code WHERE procedure_order_id = ?",
            [$orderId]
        );

        if ($remaining['cnt'] == 0) {
            // Mark the entire order as inactive
            sqlStatement(
                "UPDATE procedure_order SET activity = 0 WHERE procedure_order_id = ?",
                [$orderId]
            );
        }

        return [
            'success' => true,
            'orderEmpty' => ($remaining['cnt'] == 0)
        ];
    });
}

/**
 * Soft delete a specimen
 *
 * @return array{success: bool, error?: string}
 */
function deleteSpecimen(): array
{
    $specimenId = (int)($_POST['specimen_id'] ?? 0);

    if (!$specimenId) {
        return ['success' => false, 'error' => 'Missing specimen ID'];
    }

    try {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        sqlStatement(
            "UPDATE procedure_specimen
             SET deleted = 1, updated_by = ?
             WHERE procedure_specimen_id = ?",
            [$session->get('authUserID'), $specimenId]
        );

        return ['success' => true];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}
