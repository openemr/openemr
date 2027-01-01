<?php

/**
 * FhirSpecimenService.php
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2025 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\FHIR;

use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimen;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCoding;
use OpenEMR\FHIR\R4\FHIRElement\FHIRDateTime;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRIdentifier;
use OpenEMR\FHIR\R4\FHIRElement\FHIRInstant;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRElement\FHIRPeriod;
use OpenEMR\FHIR\R4\FHIRResource\FHIRSpecimen\FHIRSpecimenCollection;
use OpenEMR\FHIR\R4\FHIRResource\FHIRSpecimen\FHIRSpecimenContainer;
use OpenEMR\Services\FHIR\Traits\BulkExportSupportAllOperationsTrait;
use OpenEMR\Services\FHIR\Traits\FhirBulkExportDomainResourceTrait;
use OpenEMR\Services\FHIR\Traits\FhirServiceBaseEmptyTrait;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldException;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Search\TokenSearchValue;
use OpenEMR\Validators\ProcessingResult;

class FhirSpecimenService extends FhirServiceBase implements
    IPatientCompartmentResourceService,
    IResourceUSCIGProfileService,
    IFhirExportableResourceService
{
    use FhirServiceBaseEmptyTrait;
    use BulkExportSupportAllOperationsTrait;
    use FhirBulkExportDomainResourceTrait;

    const USCDI_PROFILE = 'http://hl7.org/fhir/us/core/StructureDefinition/us-core-specimen';

    public function __construct($fhirApiURL = null)
    {
        parent::__construct($fhirApiURL);
        // Search reads ps.uuid and p.uuid, so backfill any rows still missing one.
        UuidRegistry::createMissingUuidsForTables(['procedure_specimen', 'patient_data']);
    }

    /**
     * Returns an array mapping FHIR Resource search parameters to OpenEMR search parameters
     */
    protected function loadSearchParameters(): array
    {
        return [
            'patient' => $this->getPatientContextSearchField(),
            'identifier' => new FhirSearchParameterDefinition('identifier', SearchFieldType::TOKEN, ['ps.specimen_identifier']),
            'accession' => new FhirSearchParameterDefinition('accession', SearchFieldType::TOKEN, ['ps.accession_identifier']),
            'type' => new FhirSearchParameterDefinition('type', SearchFieldType::TOKEN, ['ps.specimen_type_code']),
            'collected' => new FhirSearchParameterDefinition('collected', SearchFieldType::DATETIME, ['ps.collected_date']),
            // unqualified 'deleted' so the field is keyed 'deleted', which searchForOpenEMRRecords() translates
            'status' => new FhirSearchParameterDefinition('status', SearchFieldType::TOKEN, ['deleted']),
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('ps.uuid', ServiceField::TYPE_UUID)]),
            '_lastUpdated' => new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['ps.updated_at'])
        ];
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * @param array<string, ISearchField> $openEMRSearchParameters OpenEMR search fields
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        $processingResult = new ProcessingResult();

        try {
            $status = $openEMRSearchParameters['deleted'] ?? null;
            $id = $openEMRSearchParameters['ps.uuid'] ?? null;
            // status:missing is read as for any token: every specimen has a status
            if ($status instanceof TokenSearchField && $status->getModifier() !== SearchModifier::MISSING) {
                // Translate FHIR status values to database values before search
                $deletedValues = $this->translateStatusToDeleted($status);
                if ($deletedValues === []) {
                    // no stored specimen can have any of the requested statuses
                    return $processingResult;
                }
                $openEMRSearchParameters['deleted'] = new TokenSearchField('deleted', $deletedValues);
            } elseif ($status === null && (!$id instanceof TokenSearchField || $id->getModifier() === SearchModifier::MISSING)) {
                // Default: exclude deleted specimens (only show 'available' status).
                // Not when the search names specimens by _id: whatever a search can return must
                // be readable by id, and the read (getOne()) goes through _id. _id:missing names none.
                $openEMRSearchParameters['deleted'] = new TokenSearchField('deleted', ['0']);
            }

            // Get specimens from procedure service
            $specimens = $this->searchSpecimens($openEMRSearchParameters);

            foreach ($specimens as $specimen) {
                $processingResult->addData($specimen);
            }
        } catch (SearchFieldException $exception) {
            $processingResult->setValidationMessages([$exception->getField() => $exception->getMessage()]);
        }

        return $processingResult;
    }

    /**
     * Translate the FHIR statuses a search asks for to values of the database 'deleted' column
     *
     * @return list<string> '0' and/or '1'; empty when no stored specimen can have any of them, as for
     *                      'unavailable': a deleted specimen reads back as entered-in-error
     */
    private function translateStatusToDeleted(TokenSearchField $statusField): array
    {
        $deletedValues = [];
        foreach (['0', '1'] as $deleted) {
            $status = $this->mapDeletedToFhirStatus($deleted);
            foreach ($statusField->getValues() as $value) {
                if (!$value instanceof TokenSearchValue) {
                    continue;
                }
                $system = $value->getSystem();
                $isSpecimenStatus = $system === FhirCodeSystemConstants::SPECIMEN_STATUS;
                // a code alone matches in any system; system| (no code) is any status of that system
                if (
                    ($value->getCode() === $status && ($system === null || $isSpecimenStatus))
                    || ($value->getCode() === '' && $isSpecimenStatus)
                ) {
                    $deletedValues[] = $deleted;
                    break;
                }
            }
        }
        return $deletedValues;
    }

    /**
     * Search for specimens across all procedure orders
     *
     * @param array $searchParams OpenEMR search parameters (as ISearchField objects)
     */
    private function searchSpecimens(array $searchParams): array
    {
        $sql = "SELECT
            ps.procedure_specimen_id,
            ps.uuid,
            ps.procedure_order_id,
            ps.procedure_order_seq,
            ps.specimen_identifier,
            ps.accession_identifier,
            ps.specimen_type_code,
            ps.specimen_type,
            ps.collection_method_code,
            ps.collection_method,
            ps.specimen_location_code,
            ps.specimen_location,
            ps.collected_date,
            ps.collection_date_low,
            ps.collection_date_high,
            ps.volume_value,
            ps.volume_unit,
            ps.condition_code,
            ps.specimen_condition,
            ps.comments,
            ps.deleted,
            ps.created_at,
            ps.updated_at,
            po.patient_id,
            p.uuid AS patient_uuid
        FROM procedure_specimen ps
        INNER JOIN procedure_order po ON po.procedure_order_id = ps.procedure_order_id
        INNER JOIN patient_data p ON p.pid = po.patient_id";
        // Use FhirSearchWhereClauseBuilder to build WHERE clause
        // Status has been translated to 'deleted' field with proper values
        $whereClause = FhirSearchWhereClauseBuilder::build($searchParams, true);
        $sql .= $whereClause->getFragment();
        $sqlBindArray = $whereClause->getBoundValues();

        $sql .= " ORDER BY ps.collected_date DESC, ps.procedure_specimen_id DESC";

        $result = sqlStatement($sql, $sqlBindArray);
        $specimens = [];

        while ($row = sqlFetchArray($result)) {
            $specimens[] = $this->createSpecimenRecordFromDatabaseResult($row);
        }

        return $specimens;
    }

    /**
     * Create specimen record from database result
     * Maps database columns to internal array structure
     */
    private function createSpecimenRecordFromDatabaseResult(array $row): array
    {
        return [
            'id' => $row['procedure_specimen_id'],
            'uuid' => \OpenEMR\Common\Uuid\UuidRegistry::uuidToString($row['uuid']),
            'procedure_order_id' => $row['procedure_order_id'],
            'procedure_order_seq' => $row['procedure_order_seq'],
            'identifier' => $row['specimen_identifier'],
            'accession' => $row['accession_identifier'],
            'type_code' => $row['specimen_type_code'],
            'type' => $row['specimen_type'],
            'method_code' => $row['collection_method_code'],
            'method' => $row['collection_method'],
            'location_code' => $row['specimen_location_code'],
            'location' => $row['specimen_location'],
            'collected_date' => $row['collected_date'],
            'collection_start' => $row['collection_date_low'],
            'collection_end' => $row['collection_date_high'],
            'volume' => $row['volume_value'],
            'volume_unit' => $row['volume_unit'],
            'condition_code' => $row['condition_code'],
            'condition' => $row['specimen_condition'],
            'comments' => $row['comments'],
            'deleted' => $row['deleted'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'patient_id' => $row['patient_id'],
            'patient_uuid' => \OpenEMR\Common\Uuid\UuidRegistry::uuidToString($row['patient_uuid'])
        ];
    }

    /**
     * Parses an OpenEMR data record, returning the equivalent FHIR Resource
     *
     * @param array $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string
     * @return FHIRSpecimen
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false)
    {
        $specimen = new FHIRSpecimen();

        // Set metadata
        $meta = new FHIRMeta();
        $meta->setVersionId('1');

        if (!empty($dataRecord['updated_at'])) {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getLocalDateAsUTC($dataRecord['updated_at'])));
        } elseif (!empty($dataRecord['created_at'])) {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getLocalDateAsUTC($dataRecord['created_at'])));
        } else {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getDateFormattedAsUTC()));
        }

        $meta->addProfile(self::USCDI_PROFILE);
        $specimen->setMeta($meta);

        // Set ID
        if (!empty($dataRecord['uuid'])) {
            $id = new FHIRId();
            $id->setValue($dataRecord['uuid']);
            $specimen->setId($id);
        }

        // Set status based on deleted flag
        $status = $this->mapDeletedToFhirStatus($dataRecord['deleted'] ?? '0');
        $specimen->setStatus($status);

        // Set identifier
        if (!empty($dataRecord['identifier'])) {
            $identifier = new FHIRIdentifier();
            $identifier->setValue($dataRecord['identifier']);
            $identifier->setSystem(FhirCodeSystemConstants::SPECIMEN_IDENTIFIER);
            $specimen->addIdentifier($identifier);
        }

        // Set accession identifier
        if (!empty($dataRecord['accession'])) {
            $accession = new FHIRIdentifier();
            $accessionType = UtilsService::createCodeableConcept([
                'ACSN' => [
                    'code' => 'ACSN',
                    'system' => FhirCodeSystemConstants::SPECIMEN_IDENTIFIER,
                    'display' => 'Accession ID'
                ]
            ]);
            $accession->setType($accessionType);
            $accession->setValue($dataRecord['accession']);
            $specimen->setAccessionIdentifier($accession);
        }

        // Set type - Manual creation to ensure display works
        if (!empty($dataRecord['type_code']) || !empty($dataRecord['type'])) {
            $type = new FHIRCodeableConcept();
            $coding = new FHIRCoding();

            if (!empty($dataRecord['type_code'])) {
                $coding->setCode($dataRecord['type_code']);
            }
            if (!empty($dataRecord['type'])) {
                $coding->setDisplay($dataRecord['type']);
            }
            $coding->setSystem(FhirCodeSystemConstants::SNOMED_CT);

            $type->addCoding($coding);
            $specimen->setType($type);
        }

        // Set subject (patient reference)
        if (!empty($dataRecord['patient_uuid'])) {
            $specimen->setSubject(
                UtilsService::createRelativeReference('Patient', $dataRecord['patient_uuid'])
            );
        }

        // Set collection details
        if (!empty($dataRecord['collected_date']) || !empty($dataRecord['collection_start']) || !empty($dataRecord['collection_end']) || !empty($dataRecord['method']) || !empty($dataRecord['location'])) {
            $collection = new FHIRSpecimenCollection();

            // Collection time
            if (!empty($dataRecord['collected_date'])) {
                $collection->setCollectedDateTime(
                    new FHIRDateTime(UtilsService::getLocalDateAsUTC($dataRecord['collected_date']))
                );
            } elseif (!empty($dataRecord['collection_start']) || !empty($dataRecord['collection_end'])) {
                // Use period if available
                $period = new FHIRPeriod();
                if (!empty($dataRecord['collection_start'])) {
                    $period->setStart(new FHIRDateTime(UtilsService::getLocalDateAsUTC($dataRecord['collection_start'])));
                }
                if (!empty($dataRecord['collection_end'])) {
                    $period->setEnd(new FHIRDateTime(UtilsService::getLocalDateAsUTC($dataRecord['collection_end'])));
                }
                $collection->setCollectedPeriod($period);
            }

            // Collection method - Manual creation to ensure display works
            if (!empty($dataRecord['method_code']) || !empty($dataRecord['method'])) {
                $method = new FHIRCodeableConcept();
                $coding = new FHIRCoding();

                if (!empty($dataRecord['method_code'])) {
                    $coding->setCode($dataRecord['method_code']);
                }
                if (!empty($dataRecord['method'])) {
                    $coding->setDisplay($dataRecord['method']);
                }
                $coding->setSystem(FhirCodeSystemConstants::SNOMED_CT);

                $method->addCoding($coding);
                $collection->setMethod($method);
            }

            // Body site (specimen location) - Manual creation to ensure display works
            if (!empty($dataRecord['location_code']) || !empty($dataRecord['location'])) {
                $bodySite = new FHIRCodeableConcept();
                $coding = new FHIRCoding();

                if (!empty($dataRecord['location_code'])) {
                    $coding->setCode($dataRecord['location_code']);
                }
                if (!empty($dataRecord['location'])) {
                    $coding->setDisplay($dataRecord['location']);
                }
                $coding->setSystem(FhirCodeSystemConstants::SNOMED_CT);

                $bodySite->addCoding($coding);
                $collection->setBodySite($bodySite);
            }

            $specimen->setCollection($collection);
        }

        // Set container/volume if available
        if (!empty($dataRecord['volume']) && is_numeric($dataRecord['volume'])) {
            $container = new FHIRSpecimenContainer();
            // FHIR requires an actual numeric value
            $value = floatval($dataRecord['volume']);
            $capacity = UtilsService::createQuantity(
                $value,
                $dataRecord['volume_unit'] ?? 'mL',
                $dataRecord['volume_unit'] ?? 'mL'
            );
            $container->setCapacity($capacity);

            $specimen->addContainer($container);
        }

        // Set condition - Manual creation to ensure display works
        if (!empty($dataRecord['condition_code']) || !empty($dataRecord['condition'])) {
            $condition = new FHIRCodeableConcept();
            $coding = new FHIRCoding();

            if (!empty($dataRecord['condition_code'])) {
                $coding->setCode($dataRecord['condition_code']);
            }
            if (!empty($dataRecord['condition'])) {
                $coding->setDisplay($dataRecord['condition']);
            }
            $coding->setSystem(FhirCodeSystemConstants::SPECIMEN_CONDITION);

            $condition->addCoding($coding);
            $specimen->addCondition($condition);
        }

        // Add note for comments
        if (!empty($dataRecord['comments'])) {
            $specimen->addNote(['text' => $dataRecord['comments']]);
        }

        // Add note if deleted
        if (!empty($dataRecord['deleted']) && $dataRecord['deleted'] == '1') {
            $specimen->addNote([
                'text' => 'This specimen was marked as entered-in-error or unavailable'
            ]);
        }

        if ($encode) {
            return json_encode($specimen);
        }

        return $specimen;
    }

    /**
     * Map OpenEMR deleted flag to FHIR Specimen status
     *
     * @param string $deleted The deleted flag ('0' or '1')
     * @return string FHIR Specimen status code
     */
    private function mapDeletedToFhirStatus(string $deleted): string
    {
        if ($deleted == '1') {
            return 'entered-in-error';
        }
        return 'available';
    }

    /**
     * Check if FHIR status matches requested status parameter
     *
     * @param mixed $requestedStatus
     */
    private function matchesRequestedStatus(string $fhirStatus, $requestedStatus): bool
    {
        if (is_object($requestedStatus) && method_exists($requestedStatus, 'getValues')) {
            $values = $requestedStatus->getValues();
            foreach ($values as $value) {
                if (method_exists($value, 'getCode') && $value->getCode() === $fhirStatus) {
                    return true;
                }
            }
            return false;
        }

        return $fhirStatus === $requestedStatus;
    }

    /**
     * Creates the Provenance resource for the equivalent FHIR Resource
     *
     * @param mixed $dataRecord The source data record (FHIRSpecimen or array)
     * @param bool $encode Indicates if the returned resource is encoded into a string
     * @return FHIRProvenance|null
     */
    public function createProvenanceResource($dataRecord, $encode = false)
    {
        if (!($dataRecord instanceof FHIRSpecimen)) {
            throw new \BadMethodCallException("Data record should be FHIRSpecimen instance");
        }

        $fhirProvenanceService = new FhirProvenanceService();
        $fhirProvenance = $fhirProvenanceService->createProvenanceForDomainResource($dataRecord);

        if ($encode) {
            return json_encode($fhirProvenance);
        }

        return $fhirProvenance;
    }

    public function getPatientContextSearchField(): FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition(
            'patient',
            SearchFieldType::REFERENCE,
            [new ServiceField('p.uuid', ServiceField::TYPE_UUID)]
        );
    }

    /**
     * Get profile URIs for US Core Specimen
     */
    public function getProfileURIs(): array
    {
        return [self::USCDI_PROFILE];
    }
}
