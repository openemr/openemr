<?php

/**
 * Records successful FHIR writes made through OAuth2 clients.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar
 * @copyright Copyright (c) 2026 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\FHIR;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class ApiWriteAuditService
{
    public function shouldAudit(HttpRestRequest $request): bool
    {
        return !$request->isLocalApi()
            && $request->hasRequestRequiredScope()
            && $request->getClientId() !== null
            && $request->getClientId() !== ''
            && $request->getAccessTokenId() !== '';
    }

    public function recordSuccessfulWrite(
        HttpRestRequest $request,
        string $resourceType,
        string $resourceUuid,
        ApiWriteAction $action,
        ?FHIRDomainResource $beforeResource,
        ?FHIRDomainResource $afterResource,
        ?string $patientUuid,
        int $auditOption
    ): int {
        if ($resourceUuid === '') {
            throw new \LogicException('A successful FHIR write returned an empty resource id');
        }

        $clientId = $request->getClientId();
        if ($clientId === null || $clientId === '' || !$request->hasRequestRequiredScope()) {
            throw new \LogicException('OAuth client and required scope are needed for an API write audit row');
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        $userId = $session === null ? null : $this->sessionInteger($session, 'authUserID');
        $patientId = null;
        if ($patientUuid !== null && UuidRegistry::isValidStringUUID($patientUuid)) {
            $patientRecord = QueryUtils::querySingleRow(
                'SELECT `pid` FROM `patient_data` WHERE `uuid` = ?',
                [UuidRegistry::uuidToBytes($patientUuid)]
            );
            $patientId = $patientRecord === false
                ? null
                : $this->integerValue($patientRecord['pid'] ?? null);
        }
        if ($patientId === null && $session !== null) {
            $patientId = $this->sessionInteger($session, 'pid');
        }
        $storeSnapshots = $auditOption === 2;
        $beforeSnapshot = $storeSnapshots && $beforeResource !== null
            ? Json::encode($beforeResource)
            : null;
        $afterSnapshot = $storeSnapshots && $afterResource !== null
            ? Json::encode($afterResource)
            : null;

        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
                INSERT INTO `api_write_audit` (
                    `client_id`, `user_id`, `patient_id`, `resource_type`, `resource_uuid`,
                    `action`, `scope`, `token_id`, `before_snapshot`, `after_snapshot`
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                SQL,
            [
                $clientId,
                $userId,
                $patientId,
                $resourceType,
                $resourceUuid,
                $action->value,
                $request->getRequestRequiredScope()->getIdentifier(),
                $request->getAccessTokenId(),
                $beforeSnapshot,
                $afterSnapshot,
            ],
            noLog: true
        );
        $insertRecord = QueryUtils::querySingleRow('SELECT LAST_INSERT_ID() AS `id`', log: false);
        $insertId = is_array($insertRecord) ? $this->integerValue($insertRecord['id'] ?? null) : null;
        if ($insertId === null) {
            throw new \UnexpectedValueException('The API write audit insert did not return a valid ID');
        }
        return $insertId;
    }

    private function sessionInteger(SessionInterface $session, string $key): ?int
    {
        return $this->integerValue($session->get($key));
    }

    private function integerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $parsedValue = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($parsedValue) && $parsedValue > 0 ? $parsedValue : null;
    }
}
