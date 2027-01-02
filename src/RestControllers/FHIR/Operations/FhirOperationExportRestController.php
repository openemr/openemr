<?php

/**
 * FHIR Bulk Data IG operation controller — handles `$export` kick-off and
 * `$bulkdata-status` poll/cancel routes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2022-2024 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\FHIR\Operations;

use OpenApi\Attributes as OA;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Http\Psr17Factory;
use OpenEMR\Common\Http\StatusCode;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\FHIR\Export\ExportException;
use OpenEMR\FHIR\Export\ExportJob;
use OpenEMR\FHIR\Export\ExportMemoryStreamWriter;
use OpenEMR\FHIR\Export\ExportWillShutdownException;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGroup;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationOutcome;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRIssueSeverity;
use OpenEMR\FHIR\R4\FHIRElement\FHIRIssueType;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRResource\FHIROperationOutcome\FHIROperationOutcomeIssue;
use OpenEMR\RestControllers\FHIR\Operations\InvalidExportHeaderException;
use OpenEMR\Services\FHIR\FhirExportJobService;
use OpenEMR\Services\FHIR\FhirExportServiceLocator;
use OpenEMR\Services\FHIR\FhirGroupService;
use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\IFhirExportableResourceService;
use OpenEMR\Services\FHIR\Utils\FhirServiceLocator;
use OpenEMR\Services\FHIR\UtilsService;
use OpenEMR\Services\IGlobalsAware;
use OpenEMR\Services\Search\DateSearchField;
use OpenEMR\Services\SessionAwareInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

class FhirOperationExportRestController
{
    /**
     * The DateInterval format that is the maximum time an export process can execute before
     * a shutdown exception is thrown.
     */
    const MAX_EXPORT_TIME_INTERVAL = "PT30S";

    /**
     * The DateInterval format that is the maximum time from our Job's start time that a generated export document can
     * be accessed in the system.
     */
    const MAX_DOCUMENT_ACCESS_TIME = "PT1H";

    /**
     * Only allowed header format for the operation outcome
     *
     * @see https://hl7.org/fhir/uv/bulkdata/export/index.html#headers
     */
    const ACCEPT_HEADER_OPERATION_OUTCOME = 'application/fhir+json';
    const PREFER_HEADER = 'respond-async';

    /**
     * The folder name that export documents are stored in.
     */
    const FHIR_DOCUMENT_FOLDER = 'system-fhir-export';

    /**
     * Name of the category we stick our exports in for ACL controls
     */
    const FHIR_DOCUMENT_CATEGORY = 'FHIR Export Document';

    private readonly LoggerInterface $logger;

    /**
     * @var IFhirExportableResourceService[] hashmap of resources to service classes that can be exported
     */
    private array $resourceRegistry = [];

    private readonly bool $isExportDisabled;

    private readonly FhirExportJobService $fhirExportJobService;

    private readonly FhirServiceLocator $fhirServiceLocator;

    /**
     * @var OEGlobalsBag The OEGlobalsBag instance that holds global configuration values.
     */
    private readonly OEGlobalsBag $globalsBag;


    /**
     * @param HttpRestRequest $request The current http request object
     */
    public function __construct(
        private readonly HttpRestRequest $request,
        OEGlobalsBag $globalsBag,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->fhirExportJobService = new FhirExportJobService();
        $this->isExportDisabled = $globalsBag->getInt('rest_system_scopes_api', 0) === 0;
        $serviceLocator = $this->request->attributes->get('_serviceLocator');
        if (!$serviceLocator instanceof FhirServiceLocator) {
            throw new \InvalidArgumentException('FhirServiceLocator must be set in the request attributes');
        }
        $this->fhirServiceLocator = $serviceLocator;
        $this->globalsBag = $globalsBag;
    }

    /**
     * Takes an HTTP $export operation and processes the operation and returns an HTTP response.  If the request is
     * invalid the response will include an OperationOutcome for the error.  If the request is valid it will return
     * an empty body with the 'Content-Location' set to the URL that the calling agent can retrieve status updates on
     * the FHIR export.
     *
     * @param array<string, mixed> $exportParams The request's query parameters (_outputFormat, _since, _type), plus groupId for a Group export.
     * @param string $exportType The type of operation this is, Group, System, or Patient.
     * @param $acceptHeader  The 'Accept' http header that any body response format should be returned in.
     * @param $preferHeader The 'Prefer' header which must be set to 'respond-async' for SMART FHIR exports.
     * @return ResponseInterface
     */
    #[OA\Get(
        path: '/fhir/$export',
        description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>",
        security: [['openemr_auth' => []]],
        tags: ['fhir'],
        responses: [
            new OA\Response(response: '200', description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>"),
            new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
            new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        ]
    )]
    #[OA\Get(
        path: '/fhir/Patient/$export',
        description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>",
        security: [['openemr_auth' => []]],
        tags: ['fhir'],
        responses: [
            new OA\Response(response: '200', description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>"),
            new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
            new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        ]
    )]
    #[OA\Get(
        path: '/fhir/Group/{id}/$export',
        description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>",
        security: [['openemr_auth' => []]],
        tags: ['fhir'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'The id for the Group resource.',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>"),
            new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
            new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        ]
    )]
    public function processExport(array $exportParams, string $exportType, $acceptHeader, $preferHeader)
    {
        if ($this->isExportDisabled) {
            return (new Psr17Factory())->createResponse(StatusCode::NOT_IMPLEMENTED);
        }

        $outputFormat = $exportParams['_outputFormat'] ?? ExportJob::OUTPUT_FORMAT_FHIR_NDJSON;
        $sinceParam = $exportParams['_since'] ?? null;
        if (is_string($sinceParam) && $sinceParam !== '' && $sinceParam !== '0') {
            $since = $this->parseFHIRInstant($sinceParam);
        } else {
            $since = new \DateTime(date(\DateTimeInterface::ATOM, 0)); // since epoch time
        }
        $type = $exportParams['_type'] ?? '';
        $groupId = $exportParams['groupId'] ?? null;
        $resources = is_string($type) && $type !== '' ? array_values(array_unique(explode(',', $type))) : [];

        $this->logger->debug(self::class . " Patient export call made", [
            '_outputFormat' => $outputFormat,
            '_since' => $since,
            '_type' => $type,
            'resources' => $resources,
            'acceptHeader' => $acceptHeader,
            'preferHeader' => $preferHeader,
            'userUUID' => $this->request->getRequestUserUUIDString()
        ]);
        try {
            $this->validateHeaders($acceptHeader, $preferHeader);
            // Reject a malformed filter: ignoring it would export every type the token can read.
            if (!is_string($type)) {
                throw new \InvalidArgumentException('_type must be a comma-separated string');
            }
            $resources = $this->getResourcesForRequest($resources, $exportType);
            $response = $this->createResponseForCode(StatusCode::ACCEPTED);

            $job = new ExportJob();
            $job->setOutputFormat($outputFormat);
            $job->setExportType($exportType);
            $job->setGroupId($groupId);
            $job->setResourceIncludeTime($since);
            $job->setClientId($this->request->getClientId());
            $job->setResources($resources);
            $job->setUserId($this->request->getRequestUserUUIDString());
            $job->setAccessTokenId($this->request->getAccessTokenId());
            $job->setRequestURI($this->request->getRequestURI());
            $job->setApiBaseUrl($this->request->getApiBaseFullUrl());

            $job = $this->fhirExportJobService->createJobRequest($job);

            // TODO: make sure the patient ids are returned
            // need to add patient ids to the export job
            // need to modify fhir bulk export domain resource trait to use the patient ids and verify that is all working.
            if ($exportType == ExportJob::EXPORT_OPERATION_GROUP) {
                $job->setPatientUuidsToExport($this->getPatientUuidsForGroup($groupId));
            }

            $completedJob = $this->processResourceExportForJob($job);
            $response = $response->withAddedHeader("Content-Location", $completedJob->getStatusReportURL());
        } catch (\InvalidArgumentException $exception) {
            $this->logger->error(
                "FhirExportRestController->processExport() invalid request",
                ['exception' => $exception->getMessage()]
            );
            $response = $this->createResponseForCode(StatusCode::BAD_REQUEST);
            $operationOutcome = $this->createOperationOutcomeError($exception->getMessage());
            $response->getBody()->write(json_encode($operationOutcome));
        } catch (AccessDeniedException $exception) {
            $response = $this->createResponseForCode(StatusCode::UNAUTHORIZED);
            $operationOutcome = $this->createOperationOutcomeError($exception->getMessage());
            $response->getBody()->write(json_encode($operationOutcome));
        } catch (InvalidExportHeaderException $header) {
            $response = $this->createResponseForCode(StatusCode::BAD_REQUEST);
            $operationOutcome = $this->createOperationOutcomeError($header->getMessage());
            $response->getBody()->write(json_encode($operationOutcome));
        } catch (\Throwable $exception) {
            $this->logger->error(
                "FhirExportRestController->processExport() failed to process job",
                ['exception' => $exception->getMessage(), 'trace' => $exception->getTraceAsString()]
            );
            $response = $this->createResponseForCode(StatusCode::INTERNAL_SERVER_ERROR);
            $operationOutcome = $this->createOperationOutcomeError(xlt("An internal server error occurred"));
            $response->getBody()->write(json_encode($operationOutcome));
        }
        return $response;
    }

    /**
     * Returns an HTTP response with the body including the status of the export.  If the export has not been completed
     * it will return an HTTP status code of StatusCode::ACCEPTED with no body.  If the export is completed it will
     * return the output and errors in the response body.  The output and errors results will include links for the
     * calling Agent to go and download the results from.
     *
     * @param $jobUuidString The unique id of the job to retrieve the status report for
     * @return ResponseInterface
     */
    #[OA\Get(
        path: '/fhir/$bulkdata-status',
        description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>",
        security: [['openemr_auth' => []]],
        tags: ['fhir'],
        responses: [
            new OA\Response(response: '200', description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>"),
            new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
            new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        ]
    )]
    public function processExportStatusRequestForJob($jobUuidString)
    {
        if ($this->isExportDisabled) {
            return (new Psr17Factory())->createResponse(StatusCode::NOT_IMPLEMENTED);
        }

        if (!is_string($jobUuidString) || $jobUuidString === '') {
            $response = $this->createResponseForCode(StatusCode::BAD_REQUEST);
            $operationOutcome = $this->createOperationOutcomeError(xlt("The 'job' query parameter is required"));
            $response->getBody()->write(Json::encode($operationOutcome));
            return $response;
        }

        // simulate async process
        // if job is still going we would return a 202
        // return's 202 that we are starting the process
        try {
            $status = StatusCode::ACCEPTED;

            $job = $this->fhirExportJobService->getJobForUuid($jobUuidString, $this->request->getClientId(), $this->request->getRequestUserUUIDString());
            if ($job->isComplete()) {
                $status = StatusCode::OK;
                // need to construct our FHIR complete object here
                $jobOutput = json_decode($job->getOutput());
                $jobError = json_decode($job->getErrors());
                $result = [
                    "transactionTime" => $job->getStartTime(),
                    "request" => $job->getRequestURI(),
                    "requiresAccessToken" => true,
                    "output" => $jobOutput,
                    "error" => $jobError
                ];
                $response = $this->createResponseForCode($status);
                $response->getBody()->write(json_encode($result));
            } else {
                $response = (new Psr17Factory())->createResponse($status);
            }
            $this->logger->debug(
                "FhirExportRestController->processExportStatusRequestForJob() status request exit",
                ['jobUuid' => $jobUuidString, 'status' => $job->getStatus(), 'request' => $job->getRequestURI()]
            );
            return $response;
        } catch (\InvalidArgumentException $exception) {
            $this->logger->error(
                "FhirExportRestController->processExport() invalid request",
                ['jobUuid' => $jobUuidString, 'exception' => $exception->getMessage()]
            );
            $response = $this->createResponseForCode(StatusCode::NOT_FOUND);
            $operationOutcome = $this->createOperationOutcomeError(xlt("The job id you submitted was not found"));
            $response->getBody()->write(json_encode($operationOutcome));
            return $response;
        } catch (\Throwable $exception) {
            $this->logger->error(
                "FhirExportRestController->processExport() failed to process job",
                ['jobUuid' => $jobUuidString, 'exception' => $exception->getMessage(), 'trace' => $exception->getTraceAsString()]
            );
            $response = $this->createResponseForCode(StatusCode::INTERNAL_SERVER_ERROR);
            $operationOutcome = $this->createOperationOutcomeError(xlt("An internal server error occurred"));
            $response->getBody()->write(json_encode($operationOutcome));
            return $response;
        }
    }

    /**
     * Return's an HTTP response with the result of the delete operation.  The delete response returns a status
     * code of StatusCode::ACCEPTED.  Subsequent calls to the DELETE will return a StatusCode::BAD_REQUEST as the
     * export job has been deleted or marked for deleted.
     *
     * @param $jobUuidString The unique id of the job.
     * @return ResponseInterface
     */
    #[OA\Delete(
        path: '/fhir/$bulkdata-status',
        description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>",
        security: [['openemr_auth' => []]],
        tags: ['fhir'],
        responses: [
            new OA\Response(response: '200', description: "The BULK FHIR Exports documentation can be found at <a href='https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API' target='_blank' rel='noopener'>https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#API</a>"),
            new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
            new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        ]
    )]
    public function processDeleteExportForJob($jobUuidString)
    {
        if ($this->isExportDisabled) {
            return (new Psr17Factory())->createResponse(StatusCode::NOT_IMPLEMENTED);
        }

        if (!is_string($jobUuidString) || $jobUuidString === '') {
            $response = $this->createResponseForCode(StatusCode::BAD_REQUEST);
            $operationOutcome = $this->createOperationOutcomeError(xlt("The 'job' query parameter is required"));
            $response->getBody()->write(Json::encode($operationOutcome));
            return $response;
        }
        // if a request is completed do we want to allow the operation to be deleted ie remove the trace of the export?

        try {
            $job = $this->fhirExportJobService->getJobForUuid($jobUuidString, $this->request->getClientId(), $this->request->getRequestUserUUIDString());

            $documents = Document::getDocumentsForForeignReferenceId(ExportJob::TABLE_NAME, $job->getId());
            if ($documents !== []) {
                foreach ($documents as $document) {
                    $this->logger->debug(
                        "FhirExportRestController->processDeleteExportForJob deleting document",
                        ['job' => $jobUuidString, $document->get_id()]
                    );
                    // we are deleting the export job so we unlink the document
                    $document->set_foreign_reference_table(null);
                    $document->set_foreign_reference_id(null);
                    $document->process_deleted();
                }
            }
            $this->fhirExportJobService->deleteJob($job);
            $response = (new Psr17Factory())->createResponse(StatusCode::ACCEPTED);
        } catch (\InvalidArgumentException) {
            $this->logger->error(
                "FhirExportRestController->processDeleteExportForJob failed to delete job for nonexistent job id",
                ['job' => $jobUuidString]
            );
            $response = $this->createResponseForCode(StatusCode::NOT_FOUND);
            $operationOutcome = $this->createOperationOutcomeError(xlt("The job id you submitted was not found"));
            $response->getBody()->write(json_encode($operationOutcome));
            return $response;
        } catch (\Throwable $ex) {
            $this->logger->error(
                "FhirExportRestController->processDeleteExportForJob failed to delete job and documents",
                ['job' => $jobUuidString, 'exception' => $ex->getMessage(), 'trace' => $ex->getTraceAsString()]
            );
            $response = $this->createResponseForCode(StatusCode::INTERNAL_SERVER_ERROR);
            $operationOutcome = $this->createOperationOutcomeError(xlt("The job id you submitted failed to delete"));
            $response->getBody()->write(json_encode($operationOutcome));
            return $response;
        }

        return $response;
    }

    /**
     * Given a job that contains a list of resources to export, process each of those resources and save their results
     * into Documents stored inside OpenEMR in the ndjson format.  There will be one file per resource and the resources
     * are saved in the FHIR_DOCUMENT_FOLDER under the file name of <resource>-<jobUuidString>.ndjson with the ndjson
     * mimetype.  The results and any errors of the export are saved back into the ExportJob.  The ExportJob's status
     * is marked as completed upon completion.
     *
     * @param ExportJob $job The job to start processing the resource exports for.
     * @return ExportJob
     * @see ExportJob::OUTPUT_FORMAT_FHIR_NDJSON
     * @see FhirOperationExportRestController::FHIR_DOCUMENT_FOLDER
     */
    public function processResourceExportForJob(ExportJob $job)
    {

        $processedJob = clone $job;
        // we will generate a bunch of documents here and then save them out to our folder....
        $categoryId = null;
        $outputResult = [];
        $errorResult = [];
        $shutdownTime = new \DateTime();
        // don't allow the export to take longer than 2 minutes
        $shutdownTime->add(new \DateInterval("PT2M"));

        $timeoutError = null;

        foreach ($job->getResources() as $resource) {
            // since we send job into a bunch of services that we have no control over, we copy it in order to make sure
            // one service doesn't mess with the export object.
            $jobForResource = clone $job;
            if (!$this->isValidResource($resource, $jobForResource->getExportType())) {
                $errorResult[] = $this->createErrorResultForOutcomeOperation(
                    $job,
                    $this->createOperationOutcomeError("Resource does not support this export operation")
                );
                continue;
            }
            // if we've reached our shutdown point, every subsequent resource we just fail immediately
            if ($timeoutError !== null) {
                // Every skipped resource points at the timeout file that is already written.
                $errorResult[] = $timeoutError;
                continue;
            }

            $output = null;
            $error = null;
            // if we had an async process we would be able to resume off of the last id that was exported for this
            // resource
            $lastResourceIdExported = null;
            $exportWriter = null;
            try {
                $service = $this->getExportServiceForResource($resource);
                $this->populateServiceWithDependencies($service, $this->request, $this->globalsBag);
                // make sure our service is session aware so it can get user context if needed
                if ($service instanceof SessionAwareInterface) {
                    $service->setSession($this->request->getSession());
                }
                // this could be a file pointer, or whatever else we wanted to be able to handle this
                // for now we assume that OpenEMR data can all fit inside memory per resource.... if that changes
                // we should be able to rewrite just a little bit of this to be more efficient.
                $exportWriter = new ExportMemoryStreamWriter($shutdownTime);
                $service->export($exportWriter, $jobForResource, $lastResourceIdExported);
                $contents = $exportWriter->getContents();
                // we are grabbing the contents to write out to our document
                $output = $this->createOutputResultForData($jobForResource, $resource, $contents);
                $this->logger->debug("FhirExportRestController->processResourceExportForJob() resource outputted", [
                    'resource' => $resource, 'recordsExported' => $exportWriter->getRecordsWritten()
                ]);
            } catch (ExportWillShutdownException $exception) {
                // we ran out of time and need to mark everything as failed
                $errorOutcome = $this->getExportTimeoutExportError();
                $error = $this->createErrorResultForOutcomeOperation($job, $errorOutcome);
                $timeoutError = $error;
                $this->logger->error("FhirExportRestController->processResourceExportForJob() Export reached "
                    . "maximum execution time.", [
                    'exception' => $exception->getMessage(),
                    'trace' => $exception->getTraceAsString(), 'job' => $job->getUuidString(), 'resource' => $resource]);
            } catch (\Throwable $exception) {
                $errorMessage = xlt("An unknown system error occurred during the export for resource") . ' ' . $resource;
                $errorOutcome = $this->createOperationOutcomeError($errorMessage);
                $error = $this->createErrorResultForOutcomeOperation($job, $errorOutcome);
                $this->logger->error("FhirExportRestController->processResourceExportForJob() Unknown system error"
                    . " occurred during export", ['exception' => $exception->getMessage(),
                    'trace' => $exception->getTraceAsString(), 'job' => $job->getUuidString(), 'resource' => $resource]);
            } finally {
                if ($exportWriter !== null) {
                    $this->logger->debug("FhirExportRestController->processResourceExportForJob() closing resource", [
                        'resource' => $resource, 'recordsExported' => $exportWriter->getRecordsWritten()
                    ]);
                    $exportWriter->close();
                }
            }

            if ($output !== null) {
                $outputResult[] = $output;
            } else {
                $errorResult[] = $error;
            }
        }

        $processedJob->setOutput(json_encode($outputResult));
        $processedJob->setErrors(json_encode($errorResult));
        $processedJob->setStatus(ExportJob::STATUS_COMPLETED);

        return $this->fhirExportJobService->updateJob($processedJob);
    }

    private function createErrorResultForOutcomeOperation(ExportJob $job, FHIROperationOutcome $errorOutcome): array
    {
        $jobUuidString = $job->getUuidString();
        $resource = $errorOutcome->get_fhirElementName();
        $fileName = $resource . "-" . $jobUuidString . "-" . $errorOutcome->getId() . ".ndjson";
        $data = Json::encode($errorOutcome);
        $document = $this->createExportJobFile($job, $fileName, $data);
        return $this->getResultForResourceDocument($resource, $document);
    }

    private function createOutputResultForData(ExportJob $job, $resource, string $data): array
    {
        $jobUuidString = $job->getUuidString();
        $fileName = $resource . "-" . $jobUuidString . ".ndjson";
        $document = $this->createExportJobFile($job, $fileName, $data);
        return $this->getResultForResourceDocument($resource, $document);
    }

    private function getResultForResourceDocument($resource, Document $document): array
    {
        return [
            'url' => $this->request->getApiBaseFullUrl() . '/fhir/Binary/' . $document->get_id()
            , "type" => $resource
        ];
    }

    private function createExportJobFile(ExportJob $job, string $fileName, string $data): Document
    {
        $document = new Document();
        $folder = self::FHIR_DOCUMENT_FOLDER;
        $categoryId = sqlQuery('Select `id` FROM categories WHERE name=?', [self::FHIR_DOCUMENT_CATEGORY]);
        if ($categoryId === false) {
            throw new ExportException("document category id does not exist in system");
        }

        $mimeType = "application/fhir+ndjson";
        $higherLevelPath = "";
        $pathDepth = 1;
        $owner = 0;  // userID
        $tmpFile = null;

        // Copy the start time: add() would change it for every later file of the job.
        $expirationDate = \DateTimeImmutable::createFromMutable($job->getStartTime())
            ->add(new \DateInterval(self::MAX_DOCUMENT_ACCESS_TIME))
            ->format("Y-m-d H:i:s");

        // set the foreign key so we can track documents connected to a specific export
        $result = $document->createDocument(
            $folder,
            $categoryId,
            $fileName,
            $mimeType,
            $data,
            $higherLevelPath,
            $pathDepth,
            $owner,
            $tmpFile,
            $expirationDate,
            $job->getId(),
            'ExportJob'
        );
        if ($result !== '') {
            throw new \RuntimeException("Failed to save document for job. Message: " . $result);
        }
        return $document;
    }

    /**
     * check's that the export request headers(Accept,Prefer) matches with the SMART Bulk FHIR requirements.
     *
     * @param $acceptHeader The request 'Accept' header
     * @param $preferHeader The request 'Prefer' header
     * @throws InvalidExportHeaderException if the header is invalid.
     */
    private function validateHeaders($acceptHeader, $preferHeader): void
    {
        if ($acceptHeader !== self::ACCEPT_HEADER_OPERATION_OUTCOME) {
            throw new InvalidExportHeaderException("'Accept' " . xlt("header invalid"));
        }
        if ($preferHeader !== self::PREFER_HEADER) {
            throw new InvalidExportHeaderException("'Prefer' " . xlt("header invalid"));
        }
    }

    /**
     * Create a response object for the given status code with our default set of headers.
     *
     * @return ResponseInterface
     */
    private function createResponseForCode(int $statusCode)
    {
        $response = (new Psr17Factory())->createResponse($statusCode);
        return $response->withAddedHeader('Content-Type', 'application/json');
    }

    /**
     * Checks if the passed in resource is valid and can be exported as part of this request.
     *
     * @param $resource string The name of the resource to check
     * @param $exportType string The export operation type that is being requested.
     * @throws AccessDeniedException if the resource is not valid or the user does not have access to it.
     * @return bool true if the resource can be exported, false otherwise.
     */
    private function isValidResource($resource, string $exportType)
    {
        $scope = 'system/' . $resource . '.read';
        // export cannot filter by constraint, so a category-restricted scope does not qualify
        if (!$this->request->requestHasUnconstrainedScopeEntity(ScopeEntity::createFromString($scope))) {
            throw new AccessDeniedException($scope, '', 'You do not have permission to access this resource');
        }
        $resourceRegistry = $this->getExportServiceRegistry();
        $service = $resourceRegistry[$resource] ?? null;
        if (isset($service)) {
            switch ($exportType) {
                case ExportJob::EXPORT_OPERATION_SYSTEM:
                    return $service->supportsSystemExport();
                    break;
                case ExportJob::EXPORT_OPERATION_GROUP:
                    return $service->supportsGroupExport();
                    break;
                case ExportJob::EXPORT_OPERATION_PATIENT:
                    return $service->supportsPatientExport();
                    break;
            }
        }
        return false;
    }

    /**
     * Return's the list of resources to be exported for the given request.  If the initial resources are empty it
     * returns all the resources possible for the system.
     *
     * @param list<string> $resources
     * @param string $exportType The export operation type that is being requested.
     * @throws AccessDeniedException if the token does not grant access to a requested resource, or to any at all.
     * @throws \InvalidArgumentException if a requested resource does not support the export operation.
     * @return list<string>
     */
    private function getResourcesForRequest(array $resources, string $exportType): array
    {
        // TODO: if we start adding a bunch more FHIR resources and need to filter for just the patient compartment we could do that here
        $approvedResources = [];
        $registry = $this->getExportServiceRegistry();
        $validResources = array_keys($registry);
        // if no resources are sent we are supposed to return the resources that the client has access to in their
        // access token
        if ($resources === []) {
            foreach ($validResources as $resource) {
                $resource = (string) $resource;
                if ($this->hasAccessToResource($resource) && $this->isValidResource($resource, $exportType)) {
                    $approvedResources[] = $resource;
                }
            }
        } else {
            $approvedResources = $resources;
            // if they requested specifically a resource they do not have access to we will deny the request
            foreach ($resources as $resource) {
                $resource = (string) $resource;
                if (!$this->hasAccessToResource($resource)) {
                    throw new AccessDeniedException('system', $resource . '.read', 'AccessToken does not grant access to resource ' . $resource);
                }
            }
            // check every type's access first, so the order of the list does not decide the status code
            foreach ($resources as $resource) {
                if (!$this->isValidResource($resource, $exportType)) {
                    throw new \InvalidArgumentException('Resource does not support this export operation: ' . $resource);
                }
            }
        }
        if ($approvedResources === []) {
            throw new AccessDeniedException('system', '', 'AccessToken does not grant access to any supported system resources');
        }
        return $approvedResources;
    }

    /**
     * Checks if the current user agent has access to the resource.
     * TODO: @adunsulag we need to write tests cases for these methods.
     *
     * @param $resource The resource being checked
     * @return bool true if the user agent has access, false otherwise
     */
    private function hasAccessToResource(string $resource): bool
    {

        $permission = 'system/' . $resource . '.read';
        // export cannot filter by constraint, so a category-restricted scope does not qualify
        $hasAccess = $this->request->requestHasUnconstrainedScopeEntity(ScopeEntity::createFromString($permission));
        $this->logger->debug(
            "FhirExportRestController->hasAccessToResource() Checking resource access",
            ['permission' => $permission, 'hasAccess' => $hasAccess]
        );
        return $hasAccess;
    }

    /**
     * Return the array hashmap of resources to Fhir resource services that can export resources
     *
     * @return IFhirExportableResourceService[]
     */
    private function getExportServiceRegistry(): array
    {
        if ($this->resourceRegistry !== []) {
            return $this->resourceRegistry;
        }
        $serviceLocator = new FhirExportServiceLocator($this->fhirServiceLocator);
        $this->resourceRegistry = $serviceLocator->findExportServices();
        // TODO: @adunsulag is there a better way to handle this... because Provenance uses its own service locator and we need the rest config...
        if (isset($this->resourceRegistry['Provenance'])) {
            $this->resourceRegistry['Provenance']->setServiceLocator($this->fhirServiceLocator);
        }
        return $this->resourceRegistry;
    }

    private function getExportServiceForResource($resource): IFhirExportableResourceService
    {
        $resourceRegistry = $this->getExportServiceRegistry();
        $service = $resourceRegistry[$resource] ?? null;
        if (!isset($service)) {
            throw new \LogicException("Method should not be called with invalid service resource");
        }
        return $service;
    }

    private function getExportTimeoutExportError(): FHIROperationOutcome
    {
        return $this->createOperationOutcomeError(xlt("Export process timed out"));
    }

    /**
     * Given an error outcome text create a Fhir Outcome issue for the error and return it.
     */
    private function createOperationOutcomeError(string $text): FHIROperationOutcome
    {
        $issue = new FHIROperationOutcomeIssue();
        $issueType = new FHIRIssueType();
        $issueType->setValue("processing");
        $issueSeverity = new FHIRIssueSeverity();
        $issueSeverity->setValue("error");
        $issue->setSeverity($issueSeverity);
        $issue->setCode($issueType);
        $details = new FHIRCodeableConcept();
        $details->setText(new FHIRString($text));
        $issue->setDetails($details);
        $operationOutcome = new FHIROperationOutcome();
        $operationOutcome->setId(Uuid::uuid4()); // not sure we care about storing these
        $operationOutcome->addIssue($issue);
        return $operationOutcome;
    }

    private function getPatientUuidsForGroup($groupId): array
    {
        if ($groupId === null || $groupId === '') {
            throw new \InvalidArgumentException("Group ID cannot be empty");
        }
        $patientUuids = [];
        $fhirGroupService = new FhirGroupService();
        $result = $fhirGroupService->getOne($groupId);
        if ($result->hasData()) {
            foreach ($result->getData() as $group) {
                if (!$group instanceof FHIRGroup) {
                    continue;
                }
                $members = $group->getMember();
                if ($members === []) {
                    continue;
                }
                foreach ($members as $member) {
                    // getEntity() can be null despite its @var; getUuidFromReference() now
                    // tolerates null and skips absent references, so no guard is needed here.
                    $uuid = UtilsService::getUuidFromReference($member->getEntity()) ?? '';
                    if ($uuid !== '') {
                        $patientUuids[] = $uuid;
                    }
                }
            }
        }
        return $patientUuids;
    }

    private function parseFHIRInstant(string $_since)
    {
        // concievably they could send us a date that is not an actual INSTANCE of a date, but we'll just convert it
        // to a regular date anyways, if the format is invalid DateSearchField will error out.
        $dateField = new DateSearchField("_since", [$_since], DateSearchField::DATE_TYPE_DATETIME);
        $values = $dateField->getValues();
        $comparable = reset($values);
        $value = $comparable->getValue();
        if ($value instanceof \DatePeriod) {
            return $value->getStartDate();
        }

        throw new \InvalidArgumentException("Invalid date format for _since parameter");
    }

    protected function populateServiceWithDependencies(IFhirExportableResourceService $service, HttpRestRequest $request, OEGlobalsBag $globalsBag)
    {
        if ($service instanceof SessionAwareInterface) {
            $service->setSession($request->getSession());
        }
        if ($service instanceof IGlobalsAware) {
            $service->setGlobalsBag($globalsBag);
        }
        // would be better if this was an interface... but we'll run with it for now
        if ($service instanceof FhirServiceBase) {
            $service->setLogger($this->logger);
        }
    }
}
