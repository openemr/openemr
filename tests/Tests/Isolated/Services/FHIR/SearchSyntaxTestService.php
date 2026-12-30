<?php

/**
 * A FhirServiceBase with one date and one uuid search parameter, and no records
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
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
 * @internal A FhirServiceBase with one date and one uuid search parameter, and no records.
 */
final class SearchSyntaxTestService extends FhirServiceBase
{
    public bool $searchWasReached = false;

    /**
     * @param array<string, mixed> $fhirSearchParameters
     * @return array<mixed>
     */
    public function searchFields(array $fhirSearchParameters): array
    {
        return $this->createOpenEMRSearchParameters($fhirSearchParameters);
    }

    /**
     * @return array<string, FhirSearchParameterDefinition>
     */
    protected function loadSearchParameters(): array
    {
        return [
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('uuid', ServiceField::TYPE_UUID)]),
            'birthdate' => new FhirSearchParameterDefinition('birthdate', SearchFieldType::DATE, ['DOB']),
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
     * @param array<mixed> $dataRecord
     * @param bool $encode
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false): FHIRDomainResource
    {
        return new FHIRDomainResource();
    }

    /**
     * @param mixed $openEmrRecord
     */
    protected function insertOpenEMRRecord($openEmrRecord): ProcessingResult
    {
        return new ProcessingResult();
    }

    /**
     * @param string $fhirResourceId
     * @param array<mixed> $updatedOpenEMRRecord
     */
    protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord): ProcessingResult
    {
        return new ProcessingResult();
    }

    /**
     * @param array<mixed> $openEMRSearchParameters
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        $this->searchWasReached = true;
        return new ProcessingResult();
    }

    /**
     * @param mixed $dataRecord
     * @param bool $encode
     */
    public function createProvenanceResource($dataRecord, $encode = false): null
    {
        return null;
    }
}
