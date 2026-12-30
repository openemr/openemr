<?php

/**
 * Shared skeleton for the three FhirServiceBase test fixtures — implements the
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Validators\ProcessingResult;

/**
 * Shared skeleton for the three FhirServiceBase test fixtures — implements the
 * abstract methods with strict types so the parent's contract stays satisfied
 * without pulling in FhirServiceBaseEmptyTrait (whose loose parameter typing
 * would spray missingType.iterableValue / parameter.defaultValue errors across
 * each concrete fixture).
 *
 * @internal Test fixture — not production code.
 *
 * @codeCoverageIgnore Test fixture — not production code.
 */
abstract class FailClosedTestServiceBase extends FhirServiceBase
{
    public bool $searchWasReached = false;

    /** @var array<string, mixed> */
    public array $lastSearchParams = [];

    /**
     * @return array<string, FhirSearchParameterDefinition>
     */
    protected function loadSearchParameters(): array
    {
        return [
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('uuid', ServiceField::TYPE_UUID)]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function parseFhirResource(FHIRDomainResource $fhirResource): array
    {
        return [];
    }

    /**
     * @phpstan-ignore missingType.iterableValue
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false): FHIRDomainResource
    {
        // Never invoked in these tests — return an empty resource to satisfy
        // the parent's non-nullable return type.
        return new FHIRDomainResource();
    }

    /**
     * @phpstan-ignore missingType.parameter
     */
    protected function insertOpenEMRRecord($openEmrRecord): ProcessingResult
    {
        return new ProcessingResult();
    }

    /**
     * @phpstan-ignore missingType.iterableValue
     */
    protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord): ProcessingResult
    {
        return new ProcessingResult();
    }

    /**
     * @phpstan-ignore missingType.iterableValue
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        $this->searchWasReached = true;
        // @phpstan-ignore assign.propertyType
        $this->lastSearchParams = $openEMRSearchParameters;
        return new ProcessingResult();
    }

    public function createProvenanceResource($dataRecord, $encode = false): null
    {
        return null;
    }
}
