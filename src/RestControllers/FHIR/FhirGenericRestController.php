<?php

/*
 * FhirGenericRestController.php
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\FHIR;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\R4\FHIRResource\FHIRBundle\FHIRBundleEntry;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\FHIR\SMART\ResourceConstraintFilterer;
use OpenEMR\RestControllers\Authorization\RestApiAclPermissionChecker;
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\Services\FHIR\ApiWriteAction;
use OpenEMR\Services\FHIR\FhirPatientService;
use OpenEMR\Services\FHIR\FhirResourcesService;
use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\FhirValidationService;
use OpenEMR\Services\FHIR\UtilsService;
use OpenEMR\Services\IGlobalsAware;
use OpenEMR\Services\Trait\GlobalInterfaceTrait;
use OpenEMR\Validators\ProcessingResult;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class FhirGenericRestController implements IGlobalsAware
{
    use GlobalInterfaceTrait;

    private FhirResourcesService $fhirResourcesService;

    /**
     * ACL checks applied before read and write operations. Shaped so callers of
     * $aclCheck['section'] etc. are typed rather than reading offsets on mixed.
     *
     * @var list<array{section: string, subSection: string, aclPermission: string}>
     */
    private array $aclChecks = [];

    /**
     * Expected FHIR resourceType for write operations on this route. Set by the
     * route handler so deserializeFhirResource() can reject any payload whose
     * resourceType does not match the route's bound resource. Required for
     * post() and put(); not used for read paths.
     */
    private ?string $expectedResourceType = null;

    private ResourceConstraintFilterer $resourcePolicyEnforcementDecisionChecker;

    /**
     * Where a patient-context write goes on a route that accepts them: held for staff review,
     * never written to the chart. Null on every other route, which refuses them with 403.
     */
    private ?FhirPatientAppWriteController $patientAppWrites = null;

    private readonly RestApiAclPermissionChecker $aclPermissionChecker;

    public function __construct(
        protected HttpRestRequest $request,
        protected FhirServiceBase $fhirService,
        OEGlobalsBag $globalsBag,
        ?RestApiAclPermissionChecker $aclPermissionChecker = null,
    ) {
        $this->aclPermissionChecker = $aclPermissionChecker ?? RestApiAclPermissionChecker::getInstance();
        $this->setGlobalsBag($globalsBag);
        if ($request->hasSession()) {
            $this->fhirService->setSession($request->getSession());
        }
    }

    public function getResourcePolicyEnforcementDecisionChecker(): ResourceConstraintFilterer
    {
        $this->resourcePolicyEnforcementDecisionChecker ??= new ResourceConstraintFilterer();
        return $this->resourcePolicyEnforcementDecisionChecker;
    }

    public function addAclRestrictions(string $section, string $subSection = '', string $aclPermission = ''): void
    {
        $this->aclChecks[] = ['section' => $section, 'subSection' => $subSection, 'aclPermission' => $aclPermission];
    }

    /**
     * Sets the FHIR resourceType this route accepts for writes. Required for
     * post() and put() — the request body's resourceType must match this value
     * exactly, otherwise the request is rejected with 400. This prevents a POST
     * to one resource endpoint from instantiating a different FHIR class.
     */
    public function setExpectedResourceType(string $resourceType): void
    {
        $this->expectedResourceType = $resourceType;
    }

    /**
     * Lets this route accept patient app writes, held for staff review. The permission gates
     * still decide whether the token may write here at all.
     */
    public function setPatientAppWrites(FhirPatientAppWriteController $patientAppWrites): void
    {
        $this->patientAppWrites = $patientAppWrites;
    }

    /**
     * A patient-context write: held for review on a route that accepts them, 403 otherwise.
     *
     * @param array<string, mixed> $fhirJson
     */
    private function patientWrite(array $fhirJson, ?string $fhirId): Response
    {
        if ($this->patientAppWrites === null) {
            // The OperationOutcome is what makes this a 403. responseHandler() treats a falsy
            // service result as "nothing found" and answers an empty 404, discarding the status
            // code it was passed -- so returning null here rejected the write with the wrong
            // status and no diagnostic for the client to act on.
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource(
                    'error',
                    'forbidden',
                    'FHIR write endpoints do not accept patient-context tokens'
                ),
                null,
                403
            );
        }
        $validationResult = (new FhirValidationService())->validate($fhirJson);
        if ($validationResult !== null) {
            return RestControllerHelper::responseHandler($validationResult, null, 400);
        }
        // The hold forces the patient, the id and the other server-set fields, and checks the
        // resource type, so the compartment check and deserializing are not needed here.
        return $fhirId === null
            ? $this->patientAppWrites->create($this->getHttpRestRequest(), $fhirJson)
            : $this->patientAppWrites->update($this->getHttpRestRequest(), $fhirId, $fhirJson);
    }

    protected function getFhirResourcesService(): FhirResourcesService
    {
        $this->fhirResourcesService ??= new FhirResourcesService();
        return $this->fhirResourcesService;
    }

    public function getHttpRestRequest(): HttpRestRequest
    {
        return $this->request;
    }

    public function getFhirService(): FhirServiceBase
    {
        return $this->fhirService;
    }

    /**
     * Queries for a single FHIR condition resource by FHIR id
     *
     * @param string $fhirId The FHIR condition resource id (uuid)
     * @returns Response 200 if the operation completes successfully
     */
    public function getOne(string $fhirId): Response
    {
        // security constraints are added as additional query parameters here
        // so that the same processing logic can be used for both single resource
        // and multiple resource retrieval
        // that is why we override the _id parameter and pass along any other query parameters
        // while this means that a 404 will be returned instead of a 401, that's ok.
        // TODO: consider changing status code to 401 in the future if needed
        $queryParams = $this->getHttpRestRequest()->query->all();
        $queryParams['_id'] = $fhirId;
        $processingResult = $this->getAllProcessingResult($queryParams);

        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }

    protected function getAllProcessingResult(array $searchParams): ProcessingResult
    {
        if ($this->getHttpRestRequest()->isPatientRequest()) {
            $puuidBind = $this->getHttpRestRequest()->getPatientUUIDString();
        } else {
            // perform ACL checks
            foreach ($this->aclChecks as $aclCheck) {
                $this->aclPermissionChecker->check($this->getHttpRestRequest(), $aclCheck['section'], $aclCheck['subSection'], $aclCheck['aclPermission']);
            }
            $puuidBind = null;
        }
        $filteredProcessingResult = new ProcessingResult();
        $searchResult = $this->getFhirService()->getAll($searchParams, $puuidBind);
        if ($searchResult->isValid() && $searchResult->hasData()) {
            foreach ($searchResult->getData() as $resource) {
                if ($this->canAccessResource($resource)) {
                    $filteredProcessingResult->addData($resource);
                }
            }
        } else {
            $filteredProcessingResult = $searchResult;
        }
        return $filteredProcessingResult;
    }

    /**
     * Queries for FHIR condition resources using various search parameters.
     *
     * @param array<string, mixed>|null $searchParams
     * @return JsonResponse|Response FHIR bundle with query results, if found
     */
    public function getAll(?array $searchParams = null): JsonResponse|Response
    {
        if ($searchParams === null || $searchParams === []) {
            $searchParams = $this->request->query->all();
        }
        $redirectUrl = $this->getHttpRestRequest()->getServerParams()['REDIRECT_URL'] ?? '';
        $bundleEntries = [];
        $resourceName = 'FhirDomainResource';
        $processingResult = $this->getAllProcessingResult($searchParams);
        $searchError = RestControllerHelper::getFhirSearchErrorResponse($processingResult);
        if ($searchError !== null) {
            return $searchError;
        }
        foreach ($processingResult->getData() as $searchResult) {
            $bundleEntry = [
                'fullUrl' =>  $this->getGlobalsBag()->get('site_addr_oath') . $redirectUrl . '/' . $searchResult->getId(),
                'resource' => $searchResult
            ];
            if ($searchResult instanceof FHIRDomainResource) {
                $resourceName = $searchResult->get_fhirElementName();
            }
            $fhirBundleEntry = new FHIRBundleEntry($bundleEntry);
            $bundleEntries[] = $fhirBundleEntry;
        }
        $bundleSearchResult = $this->getFhirResourcesService()->createBundle($resourceName, $bundleEntries, false);
        return RestControllerHelper::responseHandler($bundleSearchResult, null, 200);
    }

    public function canAccessResource(FHIRDomainResource $resource): bool
    {
        return $this->getResourcePolicyEnforcementDecisionChecker()->canAccessResource($resource, $this->getHttpRestRequest());
    }

    /**
     * Creates a new FHIR resource
     *
     * @param array<string, mixed> $fhirJson The FHIR resource as a JSON-decoded array
     * @return Response 201 if the resource is created, 400 if invalid
     */
    public function post(array $fhirJson): Response
    {
        if ($this->getHttpRestRequest()->isPatientRequest()) {
            return $this->patientWrite($fhirJson, null);
        }

        foreach ($this->aclChecks as $aclCheck) {
            $this->aclPermissionChecker->check(
                $this->getHttpRestRequest(),
                $aclCheck['section'],
                $aclCheck['subSection'],
                $aclCheck['aclPermission']
            );
        }

        $fhirValidationService = new FhirValidationService();
        $validationResult = $fhirValidationService->validate($fhirJson);
        if ($validationResult !== null) {
            return RestControllerHelper::responseHandler($validationResult, null, 400);
        }

        $compartmentCheck = $this->enforcePatientCompartment($fhirJson);
        if ($compartmentCheck instanceof Response) {
            return $compartmentCheck;
        }

        $fhirResource = $this->deserializeFhirResource($fhirJson);
        if ($fhirResource instanceof Response) {
            return $fhirResource;
        }

        $auditEnabled = ServiceContainer::getApiWriteAuditService()->shouldAudit($this->request);
        $auditOption = $this->getGlobalsBag()->getInt('api_write_audit_option');
        $captureAfterSnapshot = $auditEnabled && $auditOption === 2;
        $auditId = null;
        try {
            $write = function () use ($fhirResource, $fhirJson, $auditEnabled, $captureAfterSnapshot, &$auditId): Response {
                $processingResult = $this->getFhirService()->insert($fhirResource);
                $response = RestControllerHelper::handleFhirProcessingResult($processingResult, 201);
                if ($auditEnabled && !$response->isSuccessful()) {
                    throw new FhirWriteResponseException($response);
                }
                if ($auditEnabled && $response->getStatusCode() === Response::HTTP_CREATED && $processingResult->hasData()) {
                    $resourceUuid = $this->getFhirResourceUuidForAudit(
                        $processingResult->getFirstDataResult(),
                        $fhirResource
                    );
                    $afterResource = $captureAfterSnapshot
                        ? $this->getPersistedFhirResourceForAudit($resourceUuid)
                        : null;
                    $auditId = $this->recordSuccessfulWrite(
                        $resourceUuid,
                        ApiWriteAction::Create,
                        afterResource: $afterResource,
                        patientUuid: $this->getAuditPatientUuid($fhirJson, $resourceUuid)
                    );
                }
                return $response;
            };
            // TaskService::getOne() runs search(), which sets transaction isolation before
            // opening its own transaction; Task writes therefore cannot join this outer transaction.
            $response = $this->expectedResourceType === 'Task'
                ? $write()
                : ($auditEnabled ? QueryUtils::inOuterTransaction($write) : QueryUtils::inTransaction($write));
        } catch (FhirWriteResponseException $e) {
            return $e->getResponse();
        } catch (\InvalidArgumentException $e) {
            return $this->respondWithSafeError(
                'invalid',
                'Invalid FHIR resource: see server logs for details',
                400,
                $e,
                'post'
            );
        } catch (SqlQueryException | \RuntimeException | \LogicException $e) {
            // Service-layer failures that are still Exceptions: a SqlQueryException, a domain
            // RuntimeException, a LogicException. \Error subclasses (TypeError,
            // ArgumentCountError) are deliberately NOT caught -- ForbiddenCatchTypeRule
            // forbids any catch related to \Error, so they propagate to
            // Core\ErrorHandler, which answers a bare 'An error has occurred.' 500 and
            // appends the exception only when display_errors is on. A programming error
            // therefore never leaks its message, but it also does not become an
            // OperationOutcome; that is the project's deliberate stance, not an oversight.
            return $this->respondWithSafeError(
                'exception',
                'The resource could not be created: see server logs for details',
                500,
                $e,
                'post'
            );
        }
        if ($auditId !== null) {
            $this->request->attributes->set('apiWriteAuditId', $auditId);
        }
        return $response;
    }

    /**
     * Updates an existing FHIR resource
     *
     * @param string $fhirId The FHIR resource id (uuid)
     * @param array<string, mixed> $fhirJson The updated FHIR resource (complete resource)
     * @return Response 200 if the resource is updated, 400 if invalid
     */
    public function put(string $fhirId, array $fhirJson): Response
    {
        if ($this->getHttpRestRequest()->isPatientRequest()) {
            return $this->patientWrite($fhirJson, $fhirId);
        }

        foreach ($this->aclChecks as $aclCheck) {
            $this->aclPermissionChecker->check(
                $this->getHttpRestRequest(),
                $aclCheck['section'],
                $aclCheck['subSection'],
                $aclCheck['aclPermission']
            );
        }

        // FHIR R4 §3.1.0.5.1: if a resource body carries an id, it must match
        // the URL id. Without this check a caller authorized for resource A
        // could PUT /fhir/X/A with body {"id":"B"} and (depending on which key
        // the downstream service treats as operative) mutate B instead.
        $bodyId = $fhirJson['id'] ?? null;
        // A non-string id is rejected outright: FHIR `id` is a string primitive,
        // and casting whatever arrived would mask a malformed payload.
        if ($bodyId !== null && (!is_string($bodyId) || $bodyId !== $fhirId)) {
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource(
                    'error',
                    'invalid',
                    'id in URL must match id in resource body'
                ),
                null,
                400
            );
        }

        $fhirValidationService = new FhirValidationService();
        $validationResult = $fhirValidationService->validate($fhirJson);
        if ($validationResult !== null) {
            return RestControllerHelper::responseHandler($validationResult, null, 400);
        }

        $compartmentCheck = $this->enforcePatientCompartment($fhirJson);
        if ($compartmentCheck instanceof Response) {
            return $compartmentCheck;
        }

        $fhirResource = $this->deserializeFhirResource($fhirJson);
        if ($fhirResource instanceof Response) {
            return $fhirResource;
        }

        $auditService = ServiceContainer::getApiWriteAuditService();
        $auditEnabled = $auditService->shouldAudit($this->request);
        $auditOption = $this->getGlobalsBag()->getInt('api_write_audit_option');
        $captureBeforeSnapshot = $auditEnabled && $auditOption === 2;
        $captureAfterSnapshot = $captureBeforeSnapshot;
        $auditId = null;

        try {
            $write = function () use (
                $fhirId,
                $fhirResource,
                $fhirJson,
                $auditEnabled,
                $captureBeforeSnapshot,
                $captureAfterSnapshot,
                &$auditId
            ): Response {
                $beforeResource = null;
                if ($captureBeforeSnapshot) {
                    if ($this->expectedResourceType === 'Patient') {
                        $fhirService = $this->getFhirService();
                        if (!$fhirService instanceof FhirPatientService) {
                            throw new \LogicException('Patient FHIR route is not backed by the Patient service');
                        }
                        $fhirService->lockPatientForUpdate($fhirId);
                    }
                    try {
                        $beforeResult = $this->getFhirService()->getOne($fhirId);
                        $beforeResource = $beforeResult->isValid() && $beforeResult->hasData()
                            ? $beforeResult->getFirstDataResult()
                            : null;
                        if (!$beforeResource instanceof FHIRDomainResource) {
                            $beforeResource = null;
                            ServiceContainer::getLogger()->warning(
                                'FHIR resource readback did not return the persisted resource before an update',
                                [
                                    'resourceType' => $this->expectedResourceType,
                                    'resourceUuid' => $fhirId,
                                ]
                            );
                        }
                    } catch (SqlQueryException $exception) {
                        $beforeResource = null;
                        ServiceContainer::getLogger()->warning(
                            'FHIR resource snapshot could not be read before an update',
                            [
                                'resourceType' => $this->expectedResourceType,
                                'resourceUuid' => $fhirId,
                                'exception' => $exception,
                            ]
                        );
                    }
                }

                $processingResult = $this->getFhirService()->update($fhirId, $fhirResource);
                $response = RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
                if ($auditEnabled && !$response->isSuccessful()) {
                    throw new FhirWriteResponseException($response);
                }
                if ($auditEnabled && $response->getStatusCode() === Response::HTTP_OK && $processingResult->hasData()) {
                    $resourceUuid = $this->getFhirResourceUuidForAudit(
                        $processingResult->getFirstDataResult(),
                        $fhirResource,
                        $fhirId
                    );
                    $afterResource = $captureAfterSnapshot
                        ? $this->getPersistedFhirResourceForAudit($resourceUuid)
                        : null;
                    $auditId = $this->recordSuccessfulWrite(
                        $resourceUuid,
                        ApiWriteAction::Update,
                        afterResource: $afterResource,
                        beforeResource: $beforeResource,
                        patientUuid: $this->getAuditPatientUuid($fhirJson, $resourceUuid)
                    );
                }
                return $response;
            };
            // TaskService::getOne() runs search(), which sets transaction isolation before
            // opening its own transaction; Task writes therefore cannot join this outer transaction.
            $response = $this->expectedResourceType === 'Task'
                ? $write()
                : ($auditEnabled ? QueryUtils::inOuterTransaction($write) : QueryUtils::inTransaction($write));
        } catch (FhirWriteResponseException $e) {
            return $e->getResponse();
        } catch (\InvalidArgumentException $e) {
            return $this->respondWithSafeError(
                'invalid',
                'Invalid FHIR resource: see server logs for details',
                400,
                $e,
                'put'
            );
        } catch (SqlQueryException | \RuntimeException | \LogicException $e) {
            // Service-layer failures that are still Exceptions: a SqlQueryException, a domain
            // RuntimeException, a LogicException. \Error subclasses (TypeError,
            // ArgumentCountError) are deliberately NOT caught -- ForbiddenCatchTypeRule
            // forbids any catch related to \Error, so they propagate to
            // Core\ErrorHandler, which answers a bare 'An error has occurred.' 500 and
            // appends the exception only when display_errors is on. A programming error
            // therefore never leaks its message, but it also does not become an
            // OperationOutcome; that is the project's deliberate stance, not an oversight.
            return $this->respondWithSafeError(
                'exception',
                'The resource could not be updated: see server logs for details',
                500,
                $e,
                'put'
            );
        }
        if ($auditId !== null) {
            $this->request->attributes->set('apiWriteAuditId', $auditId);
        }
        return $response;
    }

    private function recordSuccessfulWrite(
        string $resourceUuid,
        ApiWriteAction $action,
        ?FHIRDomainResource $afterResource = null,
        ?FHIRDomainResource $beforeResource = null,
        ?string $patientUuid = null
    ): ?int {
        $auditService = ServiceContainer::getApiWriteAuditService();
        if ($this->expectedResourceType === null) {
            throw new \LogicException('FHIR write route did not set the expected resource type');
        }
        try {
            return $auditService->recordSuccessfulWrite(
                $this->request,
                $this->expectedResourceType,
                $resourceUuid,
                $action,
                $beforeResource,
                $afterResource,
                $patientUuid,
                $this->getGlobalsBag()->getInt('api_write_audit_option')
            );
        } catch (SqlQueryException $exception) {
            if ($this->expectedResourceType !== 'Task') {
                throw $exception;
            }

            $session = $this->request->hasSession() ? $this->request->getSession() : null;
            ServiceContainer::getLogger()->error(
                'FHIR Task write committed but its API write audit record could not be saved',
                [
                    'audit_record' => [
                        'client_id' => $this->request->getClientId(),
                        'user_id' => $session?->get('authUserID'),
                        'patient_uuid' => $patientUuid,
                        'resource_type' => $this->expectedResourceType,
                        'resource_uuid' => $resourceUuid,
                        'action' => $action->value,
                        'scope' => $this->request->getRequestRequiredScope()->getIdentifier(),
                        'token_id' => $this->request->getAccessTokenId(),
                        'before_snapshot' => $beforeResource === null ? null : Json::encode($beforeResource),
                        'after_snapshot' => $afterResource === null ? null : Json::encode($afterResource),
                    ],
                    'exception' => $exception,
                ]
            );
            return null;
        }
    }

    private function getFhirResourceUuidForAudit(
        mixed $result,
        FHIRDomainResource $submittedResource,
        ?string $fallbackUuid = null
    ): string
    {
        if ($result instanceof FHIRDomainResource) {
            $resourceUuid = $result->getId()->getValue();
            if (is_string($resourceUuid) && $resourceUuid !== '') {
                return $resourceUuid;
            }
        }

        $resourceUuid = is_array($result)
            ? ($result['uuid'] ?? $result['pc_uuid'] ?? $result['euuid'] ?? null)
            : null;
        if (!is_string($resourceUuid) || $resourceUuid === '') {
            $resourceUuid = $fallbackUuid;
        }
        if (!is_string($resourceUuid) || $resourceUuid === '') {
            $resourceUuid = $submittedResource->getId()->getValue();
        }
        if (!is_string($resourceUuid) || $resourceUuid === '') {
            throw new \LogicException('Successful FHIR write did not return a resource UUID for auditing');
        }

        return $resourceUuid;
    }

    private function getPersistedFhirResourceForAudit(string $resourceUuid): ?FHIRDomainResource
    {
        try {
            $result = $this->getFhirService()->getOne($resourceUuid);
        } catch (SqlQueryException $exception) {
            ServiceContainer::getLogger()->warning(
                'FHIR resource snapshot could not be read after a successful write',
                [
                    'resourceType' => $this->expectedResourceType,
                    'resourceUuid' => $resourceUuid,
                    'exception' => $exception,
                ]
            );
            return null;
        }

        if (!$result->isValid() || !$result->hasData()) {
            ServiceContainer::getLogger()->warning(
                'FHIR resource readback did not return a saved resource for its audit snapshot',
                [
                    'resourceType' => $this->expectedResourceType,
                    'resourceUuid' => $resourceUuid,
                ]
            );
            return null;
        }

        $resource = $result->getFirstDataResult();
        if (!$resource instanceof FHIRDomainResource) {
            ServiceContainer::getLogger()->warning(
                'FHIR resource readback returned an unexpected value for its audit snapshot',
                [
                    'resourceType' => $this->expectedResourceType,
                    'resourceUuid' => $resourceUuid,
                ]
            );
            return null;
        }
        return $resource;
    }

    /**
     * Resolve the patient represented by the write body, including a Patient
     * resource whose own id is its patient UUID.
     *
     * @param array<string, mixed> $fhirJson
     */
    private function getAuditPatientUuid(array $fhirJson, string $resourceUuid): ?string
    {
        $patientUuid = self::extractPatientUuidFromFhirJson($fhirJson);
        if ($patientUuid !== null || $this->expectedResourceType !== 'Patient') {
            return $patientUuid;
        }

        return $resourceUuid;
    }

    /**
     * Build an OperationOutcome response without leaking the underlying
     * exception message to the client. Service-layer exceptions can carry SQL
     * fragments, file paths, or other internal detail that must not land in
     * OperationOutcome.diagnostics. The full exception is logged with a short
     * correlation id; the client gets a generic message + the same id so
     * operators can trace incidents.
     *
     * Failed write requests are not added to the successful-write audit ledger.
     */
    private function respondWithSafeError(
        string $issueCode,
        string $publicDiagnostic,
        int $httpStatus,
        \Throwable $e,
        string $operation
    ): Response {
        $correlationId = bin2hex(random_bytes(6));
        ServiceContainer::getLogger()->error(
            'FHIR write operation failed',
            [
                'operation' => $operation,
                'resourceType' => $this->expectedResourceType,
                'correlationId' => $correlationId,
                'exception' => $e,
            ]
        );
        return RestControllerHelper::responseHandler(
            UtilsService::createOperationOutcomeResource(
                'error',
                $issueCode,
                $publicDiagnostic . ' (incident ' . $correlationId . ')'
            ),
            null,
            $httpStatus
        );
    }

    /**
     * Enforce that, when the request carries a token-bound patient UUID (SMART
     * patient context — e.g. patient/*.write or launch/patient), the resource
     * body's Patient reference matches that bound patient. Prevents an
     * IDOR-style write that targets another patient than the token authorized.
     *
     * For practitioner/admin tokens (no bound patient) this is a no-op — the
     * upstream ACL check already gates the resource type, and OpenEMR's
     * broader provider/facility access model governs which patients a
     * practitioner can act on.
     *
     * For resources outside the patient compartment (Medication, Practitioner,
     * Organization, Location, etc.) this is a no-op — they have no patient
     * binding.
     *
     * @param array<string, mixed> $fhirJson
     */
    private function enforcePatientCompartment(array $fhirJson): ?Response
    {
        $boundPatientUuid = $this->getHttpRestRequest()->getPatientUUIDString();
        if ($boundPatientUuid === null || $boundPatientUuid === '') {
            return null;
        }
        if (!($this->getFhirService() instanceof \OpenEMR\Services\FHIR\IPatientCompartmentResourceService)) {
            return null;
        }
        $bodyPatientUuid = self::extractPatientUuidFromFhirJson($fhirJson);
        if ($bodyPatientUuid === null) {
            // Fail closed. The token names a patient compartment, and this resource belongs to
            // one, so a body that names no patient cannot be shown to fall inside it. Letting it
            // through left the write to be keyed on the URL id alone, outside the compartment
            // the token was issued for. A practitioner token can carry a bound patient too --
            // SMART EHR launch context -- so isPatientRequest() being false does not mean there
            // is no compartment to honour.
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource(
                    'error',
                    'forbidden',
                    'Request body must name the token-bound patient for this resource'
                ),
                null,
                403
            );
        }
        if (strcasecmp($bodyPatientUuid, $boundPatientUuid) !== 0) {
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource(
                    'error',
                    'forbidden',
                    'Patient reference in request body does not match the token-bound patient'
                ),
                null,
                403
            );
        }
        return null;
    }

    /**
     * Extracts the patient UUID from common FHIR compartment fields
     * (`subject.reference`, `patient.reference`, `beneficiary.reference`).
     * Returns null if no patient reference is present or the value isn't a
     * `Patient/{uuid}` reference.
     *
     * @param array<string, mixed> $fhirJson
     */
    private static function extractPatientUuidFromFhirJson(array $fhirJson): ?string
    {
        // Task names its patient in `for`.
        foreach (['subject', 'patient', 'beneficiary', 'for'] as $field) {
            $uuid = self::patientUuidFromReferenceElement($fhirJson[$field] ?? null);
            if ($uuid !== null) {
                return $uuid;
            }
        }

        // Not every compartment resource binds its patient through a top-level reference.
        // Appointment carries it in participant[].actor and CareTeam in participant[].member,
        // so a body-level check that only looked at subject/patient/beneficiary would silently
        // pass those writes through.
        $participants = $fhirJson['participant'] ?? null;
        if (is_array($participants)) {
            foreach ($participants as $participant) {
                if (!is_array($participant)) {
                    continue;
                }
                foreach (['actor', 'member', 'individual'] as $field) {
                    $uuid = self::patientUuidFromReferenceElement($participant[$field] ?? null);
                    if ($uuid !== null) {
                        return $uuid;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Pulls the uuid out of a FHIR Reference element when, and only when, it points at a
     * Patient. Returns null for a non-Patient reference or a malformed element.
     */
    private static function patientUuidFromReferenceElement(mixed $element): ?string
    {
        if (!is_array($element)) {
            return null;
        }
        $reference = $element['reference'] ?? null;
        if (!is_string($reference) || $reference === '') {
            return null;
        }
        if (preg_match('#(?:^|/)Patient/([A-Za-z0-9\-]+)$#', $reference, $matches) === 1) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Deserializes a FHIR JSON array into a FHIRDomainResource. The payload's
     * resourceType must exactly match the route's expected type (set via
     * setExpectedResourceType). The class to instantiate is taken from a
     * static map (not from user input), so untrusted JSON cannot trigger
     * autoload of an arbitrary class.
     *
     * @param array<string, mixed> $fhirJson The FHIR resource as a JSON-decoded array
     * @return FHIRDomainResource|Response The deserialized resource, or a 400 Response on error
     */
    private function deserializeFhirResource(array $fhirJson): FHIRDomainResource|Response
    {
        if ($this->expectedResourceType === null) {
            // Misconfigured route: a write controller without an expected type
            // would fall back to dynamic class resolution. Refuse to proceed.
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource('error', 'exception', 'Server misconfiguration'),
                null,
                500
            );
        }

        $resourceType = $fhirJson['resourceType'] ?? '';
        if ($resourceType === '' || !is_string($resourceType)) {
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource('error', 'invalid', 'resourceType is required'),
                null,
                400
            );
        }

        // Strict equality against the route-bound type. Rejects payloads that
        // try to switch the FHIR class (e.g. POST /Appointment with
        // resourceType: "Patient") and avoids any string-derived class lookup.
        if ($resourceType !== $this->expectedResourceType) {
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource(
                    'error',
                    'invalid',
                    'resourceType must be ' . $this->expectedResourceType
                ),
                null,
                400
            );
        }

        $className = 'OpenEMR\\FHIR\\R4\\FHIRDomainResource\\FHIR' . $this->expectedResourceType;
        if (!class_exists($className)) {
            // The expected type is set by trusted route code, so a missing
            // class is a server misconfiguration rather than client error.
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource('error', 'exception', 'Unsupported resource type'),
                null,
                500
            );
        }

        unset($fhirJson['resourceType']);
        $resource = new $className($fhirJson);
        if (!($resource instanceof FHIRDomainResource)) {
            // Unreachable for the mapped types, but keeps the return type honest
            // instead of handing an unconstrained object to the service layer.
            return RestControllerHelper::responseHandler(
                UtilsService::createOperationOutcomeResource('error', 'exception', 'Unsupported resource type'),
                null,
                500
            );
        }
        return $resource;
    }
}
