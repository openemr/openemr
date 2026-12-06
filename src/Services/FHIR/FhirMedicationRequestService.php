<?php

/**
 * FhirMedicationRequestService
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Syed Muhammad Minhal Rizvi <154814405+Minhal128@users.noreply.github.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Syed Muhammad Minhal Rizvi
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\FHIR;

use OpenEMR\BC\Utilities;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\DomainModels\OpenEMRFHIRDosage;
use OpenEMR\FHIR\DomainModels\OpenEMRFHIRTiming;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationRequest;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAnnotation;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRDateTime;
use OpenEMR\FHIR\R4\FHIRElement\FHIRExtension;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRInstant;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRElement\FHIRReference;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDosage\FHIRDosageDoseAndRate;
use OpenEMR\FHIR\R4\FHIRResource\FHIRMedicationRequest\FHIRMedicationRequestDispenseRequest;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\EncounterService;
use OpenEMR\Services\FHIR\Enum\FHIRMedicationIntentEnum;
use OpenEMR\Services\FHIR\Enum\FHIRMedicationStatusEnum;
use OpenEMR\Services\FHIR\Traits\BulkExportSupportAllOperationsTrait;
use OpenEMR\Services\FHIR\Traits\FhirBulkExportDomainResourceTrait;
use OpenEMR\Services\FHIR\Traits\FhirServiceBaseEmptyTrait;
use OpenEMR\Services\FHIR\Traits\PatientSearchTrait;
use OpenEMR\Services\FHIR\Traits\VersionedProfileTrait;
use OpenEMR\Services\PrescriptionService;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Validators\ProcessingResult;

/**
 * NOTE: when making modifications to this class follow all the guidance in the US Core Medication List guidance
 * here: https://www.hl7.org/fhir/us/core/medication-list-guidance.html
 *
 * Class FhirMedicationRequestService
 * @package OpenEMR\Services\FHIR
 */
class FhirMedicationRequestService extends FhirServiceBase implements IResourceUSCIGProfileService, IFhirExportableResourceService, IPatientCompartmentResourceService
{
    use PatientSearchTrait;
    use FhirServiceBaseEmptyTrait;
    use BulkExportSupportAllOperationsTrait;
    use FhirBulkExportDomainResourceTrait;
    use VersionedProfileTrait;

    /**
     * @deprecated use FHIRMedicationStatusEnum::STATUS_COMPLETED
     */
    const MEDICATION_REQUEST_STATUS_COMPLETED = "completed";
    /**
     * @deprecated use FHIRMedicationStatusEnum::STATUS_STOPPED
     */
    const MEDICATION_REQUEST_STATUS_STOPPED = "stopped";
    /**
     * @deprecated use FHIRMedicationStatusEnum::STATUS_ACTIVE
     */
    const MEDICATION_REQUEST_STATUS_ACTIVE = "active";
    /**
     * @deprecated use FHIRMedicationStatusEnum::STATUS_UNKNOWN
     */
    const MEDICATION_REQUEST_STATUS_UNKNOWN = "unknown";

    /**
     * @deprecated use FHIRMedicationStatusEnum::STATUS_PLAN
     */
    const MEDICATION_REQUEST_INTENT_PLAN = "plan";
    /**
     * @deprecated use FHIRMedicationStatusEnum::STATUS_ORDER
     */
    const MEDICATION_REQUEST_INTENT_ORDER = "order";

    const MEDICATION_REQUEST_REPORTED_PRIMARY_SOURCE = false;

    /**
     * Includes requests for medications to be administered or consumed by the patient in their home (this would include long term care or nursing homes, hospices, etc.)
     */
    const MEDICATION_REQUEST_CATEGORY_COMMUNITY = "community";

    const MEDICATION_REQUEST_CATEGORY_COMMUNITY_TITLE = "Home/Community";


    const USCGI_PROFILE_URI = "http://hl7.org/fhir/us/core/StructureDefinition/us-core-medicationrequest";
    /**
     * @deprecated use USCGI_PROFILE_URI
     */
    const PROFILE_URI = self::USCGI_PROFILE_URI;

    /**
     * @var PrescriptionService
     */
    private PrescriptionService $prescriptionService;

    private CodeTypesService $codeTypesService;

    private FhirOrganizationService $fhirOrganizationService;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Returns an array mapping FHIR Patient Resource search parameters to OpenEMR Patient search parameters
     * @return array The search parameters
     */
    protected function loadSearchParameters(): array
    {
        return  [
            'patient' => $this->getPatientContextSearchField(),
            'intent' => new FhirSearchParameterDefinition('intent', SearchFieldType::TOKEN, ['intent']),
            'status' => new FhirSearchParameterDefinition('status', SearchFieldType::TOKEN, ['status']),
            '_id' => new FhirSearchParameterDefinition('uuid', SearchFieldType::TOKEN, [new ServiceField('uuid', ServiceField::TYPE_UUID)]),
            '_lastUpdated' => $this->getLastModifiedSearchField()
        ];
    }

    public function getLastModifiedSearchField(): ?FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['date_modified']);
    }

    /**
     * Parses an OpenEMR prescription record, returning the equivalent FHIR Patient Resource
     *
     * @param array $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to false.
     * @return FHIRMedicationRequest|string
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false): FHIRMedicationRequest|string
    {
        $medRequestResource = new FHIRMedicationRequest();

        // meta required 1..1
        $this->populateMeta($medRequestResource, $dataRecord);

        // id required 1..1
        $this->populateId($medRequestResource, $dataRecord);

        // status required 1..1
        $this->populateStatus($medRequestResource, $dataRecord);

        // intent required 1..1
        $this->populateIntent($medRequestResource, $dataRecord);

        // category:us-core must support
        $this->populateCategory($medRequestResource, $dataRecord);

        // reported must support
        // we will treat everything as a primary source as OpenEMR has no way of differentiating right now primary versus secondary.
        $this->populateReported($medRequestResource, $dataRecord);

        // medication[x] required 1..1
        /**
         * US Core Requirements
         * The MedicationRequest resources can represent a medication using either a code, or reference a Medication resource.
         * When referencing a Medication resource, the resource may be contained or an external resource.
         * The server systems are not required to support both a code and a reference, but SHALL support at least one of these methods.
         * If an external reference to Medication is used, the server SHALL support the _include parameter for searching this element.
         * The client application SHALL support all methods.
         *
         * NOTE: for our requirements we support ONLY the medicationCodeableConcept requirement ie code option and NOT the
         * embedded medication.
         */
        $this->populateMedication($medRequestResource, $dataRecord);

        // subject required 1..1 DAR if not there
        $this->populateSubject($medRequestResource, $dataRecord);

        // encounter must support 0..1
        $this->populateEncounter($medRequestResource, $dataRecord);

        // authoredOn must support 0..1
        $this->populateAuthoredOn($medRequestResource, $dataRecord);

        // requester required 0..1
        $this->populateRequestor($medRequestResource, $dataRecord);

        // must support
        // reasonCode, reasonReference, dosageInstruction.timing,
        // dosageInstruction.doseAndRate,
        // dosageInstruction.doseAndRate.doseQuantity,
        // dispenseRequest,
        // dispenseRequest.numberOfRepeatsAllowed,
        // dispenseRequest.quantity,
        // MedicationRequest.extension:medicationAdherence
        $this->populateReasonCodeAndReference($medRequestResource, $dataRecord);
        $this->populateDosageInstruction($medRequestResource, $dataRecord);
        $this->populateDispenseRequest($medRequestResource, $dataRecord);
        $this->populateMedicationAdherenceExtension($medRequestResource, $dataRecord);

        // optional
        $this->populateNote($medRequestResource, $dataRecord);

        if ($encode) {
            return json_encode($medRequestResource);
        } else {
            return $medRequestResource;
        }
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * @param array<string, ISearchField> $openEMRSearchParameters OpenEMR search fields
     * @return ProcessingResult
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        return $this->getPrescriptionService()->getAll($openEMRSearchParameters);
    }

    /**
     * Parses a FHIR MedicationRequest, returning the equivalent prescriptions-table row.
     *
     * FHIR MedicationRequest is much richer than the prescriptions table (timing, dispense
     * request, dosage instructions, adherence extensions). For write paths we map a
     * deliberate subset matched to the columns that PrescriptionService::insert/update
     * actually persist; ignored fields round-trip via FHIR but do not survive.
     *
     * Subject/encounter/requester references are left as uuid strings here; they are
     * resolved to numeric ids inside insertOpenEMRRecord/updateOpenEMRRecord.
     *
     * @param FHIRDomainResource $fhirResource
     * @return array<string, mixed>
     */
    public function parseFhirResource(FHIRDomainResource $fhirResource): array
    {
        if (!($fhirResource instanceof FHIRMedicationRequest)) {
            throw new \InvalidArgumentException(
                'Expected FHIRMedicationRequest resource, got ' . $fhirResource::class
            );
        }

        $json = $fhirResource->jsonSerialize();
        $data = [];

        $resourceId = $json['id'] ?? null;
        if (is_string($resourceId) && $resourceId !== '') {
            $data['uuid'] = $resourceId;
        }

        // status (FHIR enum) -> (active, end_date). The read side recovers FHIR status with a
        // CASE over both columns -- see PrescriptionService::getBaseSql():
        //     end_date IS NOT NULL AND active = '1' -> completed
        //     active = '1'                          -> active
        //     otherwise                             -> stopped
        // so writing `active` alone cannot express 'completed': active = 0 reads back as
        // 'stopped', and the caller got a 200 for a status the server did not store.
        //
        // 'cancelled' still collapses to 'stopped' on read. OpenEMR's prescriptions table has
        // no state that distinguishes "never started" from "discontinued", so there is nothing
        // to write that would round-trip it; the value is accepted as an end-of-life status
        // rather than rejected, and reads back as the closest state the schema has.
        $status = $json['status'] ?? null;
        if (is_string($status) && $status !== '') {
            if ($status === 'completed') {
                // end_date is written nowhere else on this path, so it is set unconditionally.
                // Date, not datetime: the column is a date and the read side compares it with
                // IS NOT NULL only, so any time component would be noise.
                $data['active'] = 1;
                $data['end_date'] = date('Y-m-d');
            } else {
                $data['active'] = in_array($status, ['stopped', 'cancelled'], true) ? 0 : 1;
                // and cleared when leaving it. The read derives 'completed' from
                // end_date IS NOT NULL AND active = '1', so a request written completed and then
                // updated back to active kept its end_date and still read as completed -- the
                // status the caller just replaced. buildUpdateColumns() binds a null on a key
                // containing 'date' as SQL NULL, so this clears the column rather than skipping it.
                $data['end_date'] = null;
            }
        }

        // intent -> request_intent + request_intent_title
        // request_intent_title is NOT NULL in the schema; default to 'Order' (matches the
        // SQL COALESCE on the read side).
        $intent = is_string($json['intent'] ?? null) ? $json['intent'] : 'order';
        $data['request_intent'] = $intent;
        $data['request_intent_title'] = ucfirst($intent);

        // category[0] -> usage_category. usage_category_title is NOT NULL; default to
        // 'community'/'Home/Community' (matches the read-side COALESCE).
        $categoryCoding = FhirPayloadReader::firstCoding(
            FhirPayloadReader::get($json['category'] ?? null, 0)
        );
        $categoryCode = $categoryCoding['code'] ?? null;
        $categoryDisplay = $categoryCoding['display'] ?? null;
        if (is_string($categoryCode) && $categoryCode !== '') {
            $data['usage_category'] = $categoryCode;
            $data['usage_category_title'] = is_string($categoryDisplay) && $categoryDisplay !== ''
                ? $categoryDisplay
                : ucfirst($categoryCode);
        } else {
            $data['usage_category'] = self::MEDICATION_REQUEST_CATEGORY_COMMUNITY;
            $data['usage_category_title'] = self::MEDICATION_REQUEST_CATEGORY_COMMUNITY_TITLE;
        }

        // medicationCodeableConcept -> drug + rxnorm_drugcode
        $medicationConcept = $json['medicationCodeableConcept'] ?? null;
        $medicationCodings = is_array($medicationConcept) ? ($medicationConcept['coding'] ?? null) : null;
        $medCoding = is_array($medicationCodings) ? ($medicationCodings[0] ?? null) : null;
        if (is_array($medCoding)) {
            $medDisplay = $medCoding['display'] ?? null;
            if (is_string($medDisplay) && $medDisplay !== '') {
                $data['drug'] = $medDisplay;
            }
            $system = $medCoding['system'] ?? '';
            $medCode = $medCoding['code'] ?? null;
            if ($system === FhirCodeSystemConstants::RXNORM && is_string($medCode) && $medCode !== '') {
                $data['rxnorm_drugcode'] = $medCode;
            }
        }
        $medicationText = is_array($medicationConcept) ? ($medicationConcept['text'] ?? null) : null;
        if (!isset($data['drug']) && is_string($medicationText) && $medicationText !== '') {
            $data['drug'] = $medicationText;
        }

        // medication[x] is a required choice, and only the medicationCodeableConcept arm maps to
        // prescriptions.drug (see the class docblock). A medicationReference is not merely
        // unsupported on the way in -- the read side always re-emits medicationCodeableConcept,
        // so accepting it would silently keep the stored medication and report success on a PUT
        // whose whole point was to change the drug. Surface the gap; the insert and update
        // paths turn it into a 422.
        if (!isset($data['drug']) && isset($json['medicationReference'])) {
            $data['__validation_error__'] =
                'MedicationRequest.medicationReference is not supported; supply medicationCodeableConcept';
        }

        // subject -> puuid (resolved to patient_id downstream)
        $subjectRef = FhirPayloadReader::reference($json['subject'] ?? null);
        if ($subjectRef !== null) {
            $subjectUuid = UtilsService::parseReferenceString($subjectRef, 'Patient')['uuid'] ?? null;
            if (is_string($subjectUuid) && $subjectUuid !== '' && UuidRegistry::isValidStringUUID($subjectUuid)) {
                $data['puuid'] = $subjectUuid;
            }
        }

        // encounter -> euuid (resolved to form_encounter.encounter downstream)
        $encounterRef = FhirPayloadReader::reference($json['encounter'] ?? null);
        if ($encounterRef !== null) {
            $encounterUuid = UtilsService::parseReferenceString($encounterRef, 'Encounter')['uuid'] ?? null;
            if (is_string($encounterUuid) && $encounterUuid !== '' && UuidRegistry::isValidStringUUID($encounterUuid)) {
                $data['euuid'] = $encounterUuid;
            }
        }

        // requester -> pruuid (resolved to users.id downstream)
        $requesterRef = FhirPayloadReader::reference($json['requester'] ?? null);
        if ($requesterRef !== null) {
            $requesterUuid = UtilsService::parseReferenceString($requesterRef, 'Practitioner')['uuid'] ?? null;
            if (is_string($requesterUuid) && $requesterUuid !== '' && UuidRegistry::isValidStringUUID($requesterUuid)) {
                $data['pruuid'] = $requesterUuid;
            }
        }

        // authoredOn -> date_added (normalized for MySQL DATETIME)
        $dateAdded = FhirDateTimeParser::toDbDateTime(
            $json['authoredOn'] ?? null,
            'MedicationRequest.authoredOn'
        );
        if ($dateAdded !== null) {
            $data['date_added'] = $dateAdded;
        }

        // dosageInstruction[0].text -> drug_dosage_instructions
        $dosageInstructions = $json['dosageInstruction'] ?? null;
        $firstDosage = is_array($dosageInstructions) ? ($dosageInstructions[0] ?? null) : null;
        $dosageText = is_array($firstDosage) ? ($firstDosage['text'] ?? null) : null;
        if (is_string($dosageText) && $dosageText !== '') {
            $data['drug_dosage_instructions'] = $dosageText;
        }

        // dispenseRequest.quantity.value -> quantity
        $dispenseQuantity = FhirPayloadReader::get(
            FhirPayloadReader::get($json['dispenseRequest'] ?? null, 'quantity'),
            'value'
        );
        if (is_numeric($dispenseQuantity)) {
            $data['quantity'] = (string) $dispenseQuantity;
        }

        // note[0].text -> note
        $notes = $json['note'] ?? null;
        $firstNote = is_array($notes) ? ($notes[0] ?? null) : null;
        $noteText = is_array($firstNote) ? ($firstNote['text'] ?? null) : null;
        if (is_string($noteText) && $noteText !== '') {
            $data['note'] = $noteText;
        }

        return $data;
    }

    /**
     * Inserts a prescriptions row from a parsed FHIR MedicationRequest.
     *
     * @param mixed $openEmrRecord The parsed record from parseFhirResource()
     * @return ProcessingResult
     */
    protected function insertOpenEMRRecord($openEmrRecord): ProcessingResult
    {
        if (!is_array($openEmrRecord)) {
            throw new \InvalidArgumentException('Expected a parsed OpenEMR MedicationRequest record array');
        }

        $validationError = $openEmrRecord['__validation_error__'] ?? null;
        if (is_string($validationError)) {
            $result = new ProcessingResult();
            $result->setValidationMessages(['medication' => $validationError]);
            return $result;
        }

        $resolveResult = $this->resolveReferences($openEmrRecord);
        if ($resolveResult !== null) {
            return $resolveResult;
        }

        // txDate is NOT NULL with no default; populate from authoredOn if available,
        // else today.
        if (($openEmrRecord['txDate'] ?? '') === '') {
            $authored = $openEmrRecord['date_added'] ?? null;
            if (is_string($authored) && $authored !== '') {
                $authoredDt = date_create_immutable($authored);
                $openEmrRecord['txDate'] = $authoredDt !== false
                    ? $authoredDt->format('Y-m-d')
                    : date('Y-m-d');
            } else {
                $openEmrRecord['txDate'] = date('Y-m-d');
            }
        }

        return $this->getPrescriptionService()->insert(FhirPayloadReader::stringKeyed($openEmrRecord));
    }

    /**
     * Updates a prescriptions row from a parsed FHIR MedicationRequest.
     *
     * @param string $fhirResourceId The OpenEMR record's FHIR Resource ID (uuid)
     * @param array<array-key, mixed> $updatedOpenEMRRecord
     * @return ProcessingResult
     */
    protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord): ProcessingResult
    {
        $validationError = $updatedOpenEMRRecord['__validation_error__'] ?? null;
        if (is_string($validationError)) {
            $result = new ProcessingResult();
            $result->setValidationMessages(['medication' => $validationError]);
            return $result;
        }

        $resolveResult = $this->resolveReferences($updatedOpenEMRRecord);
        if ($resolveResult !== null) {
            return $resolveResult;
        }

        $record = FhirPayloadReader::stringKeyed($updatedOpenEMRRecord);

        // The subject the caller asserts has to be the prescription's actual owner. Without this
        // the resolved patient_id would simply be written, moving the record to another chart.
        //
        // It is also required, not merely checked when present: a payload with no subject left
        // $expectedPatientId null, and PrescriptionService::update() skips the ownership
        // comparison on null. A leaked prescription uuid was then enough to mutate the record
        // without ever naming whose chart it is in. MedicationRequest.subject is 1..1 in R4, so
        // rejecting the omission is also what the spec asks for.
        $patientId = $record['patient_id'] ?? null;
        if (!is_numeric($patientId)) {
            $result = new ProcessingResult();
            $result->setValidationMessages([
                'subject' => 'MedicationRequest.subject is required and must reference a known patient',
            ]);
            return $result;
        }
        $expectedPatientId = (int) $patientId;

        return $this->getPrescriptionService()->update($fhirResourceId, $record, $expectedPatientId);
    }

    /**
     * Resolves opaque FHIR uuids (puuid, euuid, pruuid) into the numeric ids that the
     * prescriptions table requires (patient_id, encounter, provider_id). Returns a
     * ProcessingResult with a 422-style error if a required reference is unresolvable;
     * null on success.
     *
     * @param array<array-key, mixed> $record (mutated in place)
     * @return ProcessingResult|null
     */
    private function resolveReferences(array &$record): ?ProcessingResult
    {
        $puuid = $record['puuid'] ?? null;
        if (is_string($puuid) && $puuid !== '') {
            $puuidBytes = UuidRegistry::uuidToBytes($puuid);
            $pid = QueryUtils::fetchSingleValue(
                "SELECT pid FROM patient_data WHERE uuid = ?",
                'pid',
                [$puuidBytes]
            );
            if (!is_numeric($pid)) {
                $result = new ProcessingResult();
                $result->setValidationMessages([
                    'subject' => 'Patient reference could not be resolved: ' . $puuid,
                ]);
                return $result;
            }
            $record['patient_id'] = (int) $pid;
            unset($record['puuid']);
        }

        $euuid = $record['euuid'] ?? null;
        if (is_string($euuid) && $euuid !== '') {
            // The encounter is optional, but one the client names has to exist: dropping an
            // unresolvable reference would save the prescription unlinked and answer success.
            // A soft-deleted encounter resolves to null, like an unknown one.
            $encounter = EncounterService::getActiveEncounterByUuid($euuid);
            if ($encounter === null) {
                $result = new ProcessingResult();
                $result->setValidationMessages([
                    'encounter' => 'Encounter reference could not be resolved: ' . $euuid,
                ]);
                return $result;
            }
            $record['encounter'] = $encounter['encounter'];
            unset($record['euuid']);
        }

        $pruuid = $record['pruuid'] ?? null;
        if (is_string($pruuid) && $pruuid !== '') {
            // prescriptions.provider_id is the prescriber of record. A caller may only name
            // themselves unless they hold admin/users -- see PractitionerAttributionPolicy.
            $record['provider_id'] = (new PractitionerAttributionPolicy($this->getSession()))
                ->resolveAndAssert(
                    $pruuid,
                    'MedicationRequest.requester',
                    static fn(string $bytes) => QueryUtils::fetchSingleValue(
                        "SELECT id FROM users WHERE uuid = ?",
                        'id',
                        [$bytes]
                    )
                );
            unset($record['pruuid']);
        }

        return null;
    }

    public function createProvenanceResource($dataRecord = [], $encode = false): FHIRProvenance|string|false
    {
        if (!($dataRecord instanceof FHIRMedicationRequest)) {
            throw new \BadMethodCallException("Data record should be correct instance class");
        }
        $fhirProvenance = $this->getFhirProvenanceService()->createProvenanceForDomainResource($dataRecord, $dataRecord->getRequester());
        if ($fhirProvenance === null) {
            // Provenance can legitimately be unavailable (e.g. no resolvable organization/author
            // reference); FhirServiceBase::getAll() treats a falsy return as "no provenance
            // available" and continues (see issue #13054).
            return false;
        }
        return $encode ? json_encode($fhirProvenance) : $fhirProvenance;
    }

    /**
     * Seam so unit tests can substitute the provenance factory.
     */
    protected function getFhirProvenanceService(): FhirProvenanceService
    {
        return new FhirProvenanceService();
    }

    /**
     * Returns the Canonical URIs for the FHIR resource for each of the US Core Implementation Guide Profiles that the
     * resource implements.  Most resources have only one profile, but several like DiagnosticReport and Observation
     * has multiple profiles that must be conformed to.
     * @see https://www.hl7.org/fhir/us/core/CapabilityStatement-us-core-server.html for the list of profiles
     * @return string[]
     */
    public function getProfileURIs(): array
    {
        return $this->getProfileForVersions(self::USCGI_PROFILE_URI, $this->getSupportedVersions());
    }

    public function populateReasonCodeAndReference(FHIRMedicationRequest $medRequestResource, array $dataRecord): void
    {
        if (empty($dataRecord['puuid'])) {
            return;
        }
        if (!empty($dataRecord['diagnosis'])) {
            $codes = $this->getCodeTypesService()->parseCodesIntoCodeableConcepts($dataRecord['diagnosis']);
            $medRequestResource->addReasonCode(UtilsService::createCodeableConcept($codes, FhirCodeSystemConstants::SNOMED_CT, ''));
        }
        // TODO: if we want a linkage to the Condition resource we need to implement that in OpenEMR first
    }

    public function populateDosageInstruction(FHIRMedicationRequest $medRequestResource, array $dataRecord): void
    {
        if (empty($dataRecord['drug_dosage_instructions']) && empty($dataRecord['dosage']) && empty($dataRecord['prescription_route'])) {
            return;
        }

        $dosage = new OpenEMRFHIRDosage();
        // need to support text 0..1, timing 0..1, route 0..1, doseAndRate 0..*

        // Text instruction (prescription will set dosage to be a single numeric value even though its a textfield)
        // simple prescriptions will put the entire SIG in the dosage field
        $dosageInstructions = $dataRecord['drug_dosage_instructions'] ?? $dataRecord['dosage'];
        if (!empty($dosageInstructions) && !is_numeric($dosageInstructions)) {
            $dosage->setText($dosageInstructions);
            // TODO: @adunsulag if we have a SIG text should we just return it even if we might have some structured data?
        }
        // Dose and Rate
        $intervalCode = $dataRecord['interval_codes'] ?? null;
        if (is_string($intervalCode) && $intervalCode !== '') {
            $intervalConcept = UtilsService::createCodeableConcept([
                $intervalCode => [
                    'code' => $intervalCode,
                    // the list's notes are free text, so they go in text, not the coding's display
                    'description' => FhirCodeSystemConstants::HL7_TIMING_ABBREVIATION_DISPLAYS[$intervalCode] ?? '',
                    'system' => FhirCodeSystemConstants::HL7_TIMING_ABBREVIATION
                ]
            ]);
            $intervalConcept->setText($dataRecord['interval_notes'] ?? $dataRecord['interval_title']);
            $fhirTiming = new OpenEMRFHIRTiming();
            $fhirTiming->setCode($intervalConcept);
            $dosage->setTiming($fhirTiming);
        } elseif (!empty($dataRecord['interval_notes'])) {
            // if we have notes but no corresponding code, just set the text
            $intervalConcept = new FHIRCodeableConcept();
            $intervalConcept->setText($dataRecord['interval_notes']);
            $fhirTiming = new OpenEMRFHIRTiming();
            $fhirTiming->setCode($intervalConcept);
            $dosage->setTiming($fhirTiming);
        }

        if (!empty($dataRecord['prescription_drug_size']) && is_numeric($dataRecord['prescription_drug_size'])) {
            $quantity = intval($dataRecord['prescription_drug_size']); // should be an integer value for dosage
            $doseQuantity = UtilsService::createQuantity($quantity, $dataRecord['unit_title'] ?? '', $dataRecord['unit_title'] ?? '');
            $doseAndRate = new FHIRDosageDoseAndRate();
            $doseAndRate->setDoseQuantity($doseQuantity);
            $dosage->addDoseAndRate($doseAndRate);
        }

        // Route if available
        if (!empty($dataRecord['route_codes']) || !empty($dataRecord['route_title'])) {
            // we only add the route if we have something to put in there
            if (!empty($dataRecord['route_codes'])) {
                $codeTypesService = $this->getCodeTypesService();
                $parsedCodes = $codeTypesService->parseCodesIntoCodeableConcepts($dataRecord['route_codes']);
                $route = UtilsService::createCodeableConcept($parsedCodes);
            } else {
                $route = new FHIRCodeableConcept();
            }
            $route->setText($dataRecord['route_title']);
            $dosage->setRoute($route);
        }

        $medRequestResource->addDosageInstruction($dosage);
    }

    public function populateDispenseRequest(FHIRMedicationRequest $medRequestResource, array $dataRecord): void
    {
        $dispenseRequest = new FHIRMedicationRequestDispenseRequest();
        $dispenseRequest->setNumberOfRepeatsAllowed($dataRecord['refills'] ?? 0);
        if (!empty($dataRecord['quantity']) && is_numeric($dataRecord['quantity'])) {
            $quantity = intval($dataRecord['quantity']);
            // dispenseRequest.quantity is the amount one fill dispenses, which the prescription counts
            // in its form (30 tablet), not in the dose unit (10 mg). Fall back to the dose unit only
            // when the prescription has no form, so those prescriptions keep their earlier output.
            $formTitle = $dataRecord['drug_form_title'] ?? null;
            $dispenseUnit = is_string($formTitle) && trim($formTitle) !== ''
                ? $formTitle
                : ($dataRecord['unit_title'] ?? '');
            $dispenseRequest->setQuantity(UtilsService::createQuantity(
                $quantity,
                $dispenseUnit,
                $dispenseUnit
            ));
        }
        $medRequestResource->setDispenseRequest($dispenseRequest);
    }

    public function populateMedicationAdherenceExtension(FHIRMedicationRequest $medRequestResource, array $dataRecord): void
    {
        // INFERNO doesn't like data absence reasons on the base types even though FHIR allows it.
        // so we are going to skip adding the extension if ANY of the required elements are missing
        if (
            empty($dataRecord['medication_adherence'])
            || empty($dataRecord['medication_adherence_date_asserted'])
            || empty($dataRecord['medication_adherence_information_source'])
        ) {
            return;
        }
        $codeTypeService = $this->getCodeTypesService();
        $extension = new FHIRExtension();
        $extension->setUrl("http://hl7.org/fhir/us/core/StructureDefinition/us-core-medication-adherence");
        $adherenceExtension = new FHIRExtension();
        $adherenceExtension->setUrl("medicationAdherence");

        if (!empty($dataRecord['medication_adherence']) && !empty($dataRecord['medication_adherence_title'])) {
            $parsedCode = $codeTypeService->parseCode($dataRecord['medication_adherence_codes']);
            $concept = UtilsService::createCodeableConcept([
                $parsedCode['code'] => [
                    'code' => $parsedCode['code'],
                    'description' => $dataRecord['medication_adherence_title'],
                    'system' => $codeTypeService->getSystemForCodeType($parsedCode['code_type'])
                ]
            ]);
            $adherenceExtension->setValueCodeableConcept($concept);
        } else {
            $adherenceExtension->setValueCodeableConcept(UtilsService::createDataAbsentUnknownCodeableConcept());
        }
        $extension->addExtension($adherenceExtension);

        $dateExtension = new FHIRExtension();
        $dateExtension->setUrl("dateAsserted");
        $dateAsserted = $dataRecord['medication_adherence_date_asserted'];
        // empty date
        if (!Utilities::isDateEmpty($dateAsserted)) {
            $formattedDate = UtilsService::getLocalDateAsUTC($dataRecord['medication_adherence_date_asserted']);
            $dateExtension->setValueDateTime(new FHIRDateTime($formattedDate));
            $extension->addExtension($dateExtension);
        }

        $sourceExtension = new FHIRExtension();
        $sourceExtension->setUrl("informationSource");
        if (!empty($dataRecord['medication_adherence_information_source']) && !empty($dataRecord['medication_adherence_information_source_title'])) {
            $parsedCode = $codeTypeService->parseCode($dataRecord['medication_adherence_information_source']);
            $concept = UtilsService::createCodeableConcept([
                $parsedCode['code'] => [
                    'code' => $parsedCode['code'],
                    'description' => $dataRecord['medication_adherence_information_source_title'],
                    'system' => $codeTypeService->getSystemForCodeType($parsedCode['code_type'])
                ]
            ]);
            $sourceExtension->setValueCodeableConcept($concept);
        } else {
            $sourceExtension->setValueCodeableConcept(UtilsService::createDataAbsentUnknownCodeableConcept());
        }
        $extension->addExtension($sourceExtension);
        $medRequestResource->addExtension($extension);
    }

    public function populateReported(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        // reported 0..1  should ONLY have a valueBoolean or valueReference NOT both
        if (!empty($dataRecord['reporting_source_type'])) {
            $resourceType = match ($dataRecord['reporting_source_type']) {
                'user' => 'Practitioner',
                'patient_data' => 'Patient',
                'facility' => 'Organization',
                default => null,
            };
            if (!empty($resourceType) && !empty($dataRecord['reporting_source_uuid'])) {
                $medRequestResource->setReportedReference(UtilsService::createRelativeReference($resourceType, $dataRecord['reporting_source_uuid']));
            }
        } else {
            // reporter needs to be the primary organization
            $orgService = $this->getFhirOrganizationService();
            $primaryBusinessEntity = $orgService->getPrimaryBusinessEntityReference();
            if (empty($primaryBusinessEntity)) {
                $this->getSystemLogger()->error("No primary organization found for reported field population in MedicationRequest FHIR resource");
                // as a fallback we will set reported to true
                $medRequestResource->setReportedBoolean('0' === ($dataRecord['is_primary_record'] ?? '1'));
            } else {
                $medRequestResource->setReportedReference($primaryBusinessEntity);
            }
        }
    }

    public function populateSubject(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        if (!empty($dataRecord['puuid'])) {
            $medRequestResource->setSubject(UtilsService::createRelativeReference('Patient', $dataRecord['puuid']));
        } else {
            $fhirReference = new FHIRReference();
            $fhirReference->addExtension(UtilsService::createDataAbsentReasonExtension());
            $medRequestResource->setSubject($fhirReference);
        }
    }

    public function populateEncounter(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        if (!empty($dataRecord['euuid'])) {
            $medRequestResource->setEncounter(UtilsService::createRelativeReference("Encounter", $dataRecord['euuid']));
        }
    }

    public function populateAuthoredOn(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        if (!empty($dataRecord['date_added'])) {
            $authored_on = new FHIRDateTime();
            $authored_on->setValue(UtilsService::getLocalDateAsUTC($dataRecord['date_added']));
            $medRequestResource->setAuthoredOn($authored_on);
        }
    }

    public function populateRequestor(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        if (!empty($dataRecord['pruuid'])) {
            $medRequestResource->setRequester(UtilsService::createRelativeReference('Practitioner', $dataRecord['pruuid']));
        } else {
            // if we have no practitioner we need to default it to the organization
            $fhirOrgService = new FhirOrganizationService();
            $medRequestResource->setRequester($fhirOrgService->getPrimaryBusinessEntityReference());
        }
    }

    public function populateMedication(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        if (!empty($dataRecord['drugcode'])) {
            $rxnormCode = UtilsService::createCodeableConcept($dataRecord['drugcode'], FhirCodeSystemConstants::RXNORM);
            $medRequestResource->setMedicationCodeableConcept($rxnormCode);
        } elseif (!empty($dataRecord['drug'])) {
            $textOnlyCode = new FHIRCodeableConcept();
            $textOnlyCode->setText($dataRecord['drug']);
            $medRequestResource->setMedicationCodeableConcept($textOnlyCode);
        }
    }

    public function populateCategory(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        // The coding's display must be the code system's; OpenEMR's own (translated) title goes in text.
        $categoryCode = $dataRecord['category'] ?? null;
        if (is_string($categoryCode) && $categoryCode !== '') {
            $categoryTitle = is_string($dataRecord['category_title'] ?? null) ? $dataRecord['category_title'] : '';
            $category = UtilsService::createCodeableConcept(
                [
                    $categoryCode => [
                        'code' => $categoryCode,
                        'description' => FhirCodeSystemConstants::HL7_MEDICATION_REQUEST_CATEGORY_DISPLAYS[$categoryCode] ?? '',
                        'system' => FhirCodeSystemConstants::HL7_MEDICATION_REQUEST_CATEGORY
                    ]
                ]
            );
            if ($categoryTitle !== '') {
                // @phpstan-ignore argument.type (legacy on-the-fly translation of dynamic value; migration tracked in #11498)
                $category->setText(new FHIRString(xl($categoryTitle)));
            }
        } else {
            // if no category has been sent then the default is home usage
            $category = UtilsService::createCodeableConcept(
                [
                    self::MEDICATION_REQUEST_CATEGORY_COMMUNITY => [
                        'code' => self::MEDICATION_REQUEST_CATEGORY_COMMUNITY,
                        'description' => FhirCodeSystemConstants::HL7_MEDICATION_REQUEST_CATEGORY_DISPLAYS[self::MEDICATION_REQUEST_CATEGORY_COMMUNITY],
                        'system' => FhirCodeSystemConstants::HL7_MEDICATION_REQUEST_CATEGORY
                    ]
                ],
            );
            $category->setText(new FHIRString(xl(self::MEDICATION_REQUEST_CATEGORY_COMMUNITY_TITLE)));
        }
        $medRequestResource->addCategory($category);
    }

    public function populateIntent(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        $intent = FHIRMedicationIntentEnum::tryFrom($dataRecord['intent'] ?? 'plan');
        if ($intent != null) {
            $medRequestResource->setIntent($intent->value);
        } else {
            // if we are missing the intent for whatever reason we should convey the code that does the least harm
            // which is that this is a plan but does not have authorization
            $medRequestResource->setIntent(FHIRMedicationIntentEnum::PLAN);
        }
    }

    public function populateStatus(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        $enum = FHIRMedicationStatusEnum::tryFrom($dataRecord['status'] ?? 'unknown');
        if ($enum != null) {
            $medRequestResource->setStatus($enum->value);
        } else {
            $medRequestResource->setStatus(FHIRMedicationStatusEnum::UNKNOWN);
        }
    }

    public function populateMeta(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        $meta = new FHIRMeta();
        $meta->setVersionId('1');
        if (!empty($dataRecord['date_modified'])) {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getLocalDateAsUTC($dataRecord['date_modified'])));
        } else {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getDateFormattedAsUTC()));
        }
        $medRequestResource->setMeta($meta);
    }

    public function populateId(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        $id = new FHIRId();
        $id->setValue($dataRecord['uuid']);
        $medRequestResource->setId($id);
    }

    public function populateNote(FHIRMedicationRequest $medRequestResource, array $dataRecord)
    {
        if (!empty($dataRecord['note'])) {
            $note = new FHIRAnnotation();
            $note->setText($dataRecord['note']);
            $medRequestResource->addNote($note);
        }
    }

    public function getCodeTypesService(): CodeTypesService
    {
        $this->codeTypesService ??= new CodeTypesService();
        return $this->codeTypesService;
    }

    /**
     * @param CodeTypesService $codeTypesService
     */
    public function setCodeTypesService(CodeTypesService $codeTypesService): void
    {
        $this->codeTypesService = $codeTypesService;
    }

    /**
     * @return PrescriptionService
     */
    public function getPrescriptionService(): PrescriptionService
    {
        $this->prescriptionService ??= new PrescriptionService();
        return $this->prescriptionService;
    }

    /**
     * @param PrescriptionService $prescriptionService
     */
    public function setPrescriptionService(PrescriptionService $prescriptionService): void
    {
        $this->prescriptionService = $prescriptionService;
    }

    public function getFhirOrganizationService(): FhirOrganizationService
    {
        $this->fhirOrganizationService ??= new FhirOrganizationService();
        return $this->fhirOrganizationService;
    }

    /**
     * @param FhirOrganizationService $fhirOrganizationService
     */
    public function setFhirOrganizationService(FhirOrganizationService $fhirOrganizationService): void
    {
        $this->fhirOrganizationService = $fhirOrganizationService;
    }
}
