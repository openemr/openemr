<?php

/**
 * Every error entry in a bulk export manifest has a type and a url.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\FHIR\Operations;

use Document;
use OpenEMR\Common\Auth\OpenIDConnect\Validators\ScopeValidatorFactory;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Export\ExportJob;
use OpenEMR\FHIR\Export\ExportWillShutdownException;
use OpenEMR\RestControllers\FHIR\Operations\FhirOperationExportRestController;
use OpenEMR\Services\FHIR\FhirExportJobService;
use OpenEMR\Services\FHIR\IFhirExportableResourceService;
use OpenEMR\Services\FHIR\Utils\FhirServiceLocator;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class FhirOperationExportErrorManifestTest extends TestCase
{
    private const BASE_URL = 'https://localhost/apis/default';
    private const RESOURCES = ['Patient', 'Encounter', 'Observation'];

    private int $jobId = 0;
    private mixed $savedStorage = null;

    protected function setUp(): void
    {
        // Teardown removes the documents from the filesystem.
        $globals = OEGlobalsBag::getInstance();
        $this->savedStorage = $globals->get('document_storage_method');
        $globals->set('document_storage_method', Document::STORAGE_METHOD_FILESYSTEM);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('document_storage_method', $this->savedStorage);
        if ($this->jobId === 0) {
            return;
        }
        $documents = QueryUtils::fetchRecords(
            "SELECT id FROM documents WHERE foreign_reference_table = 'ExportJob' AND foreign_reference_id = ?",
            [$this->jobId]
        );
        foreach ($documents as $row) {
            $id = $row['id'];
            if (!is_numeric($id)) {
                continue;
            }
            $path = substr((new Document((int) $id))->get_url() ?? '', strlen('file://'));
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM uuid_registry WHERE document_drive = 1 AND uuid IN (SELECT drive_uuid FROM documents WHERE id = ?)',
                [$id]
            );
            UuidRegistryCleanup::sweepRowsAndUuidEntries('documents', 'id = ?', [$id]);
            if (is_file($path)) {
                unlink($path);
            }
        }
        UuidRegistryCleanup::sweepRowsAndUuidEntries('export_job', 'id = ?', [$this->jobId]);
        $this->jobId = 0;
    }

    public function testResourcesSkippedAfterATimeoutShareTheTimeoutErrorFile(): void
    {
        $patient = $this->service(true);
        $patient->expects($this->once())->method('export')->willThrowException(new ExportWillShutdownException('timed out'));
        $encounter = $this->service(true);
        $encounter->expects($this->never())->method('export');
        $observation = $this->service(true);
        $observation->expects($this->never())->method('export');

        $errors = $this->export(['Patient' => $patient, 'Encounter' => $encounter, 'Observation' => $observation]);

        $this->assertCount(3, $errors);
        foreach ($errors as $error) {
            $this->assertStringContainsString('Export process timed out', $this->outcomeOf($error));
            $this->assertSame($errors[0], $error);
        }
    }

    public function testAnUnsupportedResourceGetsAnErrorFile(): void
    {
        $patient = $this->service(false);
        $patient->expects($this->never())->method('export');

        $errors = $this->export(['Patient' => $patient]);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Resource does not support this export operation', $this->outcomeOf($errors[0]));
    }

    private function service(bool $supported): IFhirExportableResourceService&MockObject
    {
        $service = $this->createMock(IFhirExportableResourceService::class);
        $service->method('supportsSystemExport')->willReturn($supported);
        return $service;
    }

    /**
     * @param array<string, IFhirExportableResourceService> $services
     * @return list<mixed>
     */
    private function export(array $services): array
    {
        $locator = $this->createStub(FhirServiceLocator::class);
        $locator->method('findServices')->willReturn($services);

        $request = HttpRestRequest::create('/apis/default/fhir/$export', 'GET');
        $request->attributes->set('_serviceLocator', $locator);
        $request->setApiBaseFullUrl(self::BASE_URL);
        $request->setAccessTokenScopeValidationArray((new ScopeValidatorFactory())->buildScopeValidatorArray(
            array_map(static fn(string $resource): string => "system/$resource.read", self::RESOURCES)
        ));

        $job = new ExportJob();
        $job->setStartTime(new \DateTime());
        $job->setResourceIncludeTime(new \DateTime('@0'));
        $job->setOutputFormat(ExportJob::OUTPUT_FORMAT_FHIR_NDJSON);
        $job->setResources(array_keys($services));
        $job->setClientId('test-fixture-export-errors-client');
        $job->setUserId('test-fixture-export-errors-user');
        $job->setAccessTokenId('test-fixture-export-errors-token');
        $job->setExportType(ExportJob::EXPORT_OPERATION_SYSTEM);
        $job->setRequestURI('/fhir/$export');
        $job->setApiBaseUrl(self::BASE_URL);
        $job = (new FhirExportJobService())->createJobRequest($job);
        $this->jobId = $job->getId();

        $controller = new FhirOperationExportRestController($request, new OEGlobalsBag(), new NullLogger());
        $processed = $controller->processResourceExportForJob($job);

        $this->assertSame('[]', $processed->getOutput());
        $decoded = Json::decode($processed->getErrors());
        $this->assertIsArray($decoded);
        return array_values($decoded);
    }

    private function outcomeOf(mixed $error): string
    {
        $this->assertIsArray($error);
        $this->assertSame('OperationOutcome', $error['type'] ?? null);
        $url = $error['url'] ?? null;
        $this->assertIsString($url);
        $prefix = self::BASE_URL . '/fhir/Binary/';
        $this->assertStringStartsWith($prefix, $url);
        $data = (new Document((int) substr($url, strlen($prefix))))->get_data();
        $this->assertIsString($data);
        return $data;
    }
}
