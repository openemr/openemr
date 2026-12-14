<?php

namespace OpenEMR\Services\FHIR;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAllergyIntolerance;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAllergyIntoleranceCategory;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAllergyIntoleranceCriticality;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAnnotation;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCode;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCoding;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRInstant;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMarkdown;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRElement\FHIRReference;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRResource\FHIRAllergyIntolerance\FHIRAllergyIntoleranceReaction;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\AllergyIntoleranceService;
use OpenEMR\Services\BaseService;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\FHIR\PractitionerAttributionPolicy;
use OpenEMR\Services\FHIR\Traits\BulkExportSupportAllOperationsTrait;
use OpenEMR\Services\FHIR\Traits\FhirBulkExportDomainResourceTrait;
use OpenEMR\Services\FHIR\Traits\FhirServiceBaseEmptyTrait;
use OpenEMR\Services\FHIR\Traits\VersionedProfileTrait;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Validators\ProcessingResult;

/**
 * FHIR AllergyIntolerance Service
 *
 * @package   OpenEMR
 * @author    Yash Bothra <yashrajbothra786gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class FhirAllergyIntoleranceService extends FhirServiceBase implements IResourceUSCIGProfileService, IPatientCompartmentResourceService, IFhirExportableResourceService
{
    use FhirServiceBaseEmptyTrait;
    use BulkExportSupportAllOperationsTrait;
    use FhirBulkExportDomainResourceTrait;
    use VersionedProfileTrait;

    /**
     * @var AllergyIntoleranceService
     */
    private $allergyIntoleranceService;

    const USCGI_PROFILE_URI = 'http://hl7.org/fhir/us/core/StructureDefinition/us-core-allergyintolerance';

    public function __construct($fhirAPIURL = null)
    {
        parent::__construct($fhirAPIURL);
        $this->allergyIntoleranceService = new AllergyIntoleranceService();
    }

    /**
     * Returns an array mapping FHIR AllergyIntolerance Resource search parameters to OpenEMR AllergyIntolerance search parameters
     * @return array The search parameters
     */
    protected function loadSearchParameters(): array
    {
        return  [
            'patient' => $this->getPatientContextSearchField(),
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('allergy_uuid', ServiceField::TYPE_UUID)]),
            '_lastUpdated' => $this->getLastModifiedSearchField(),
        ];
    }

    public function getLastModifiedSearchField(): ?FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['modifydate']);
    }

    /**
     * Parses an OpenEMR allergyIntolerance record, returning the equivalent FHIR AllergyIntolerance Resource
     *
     * @param array $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to false.
     * @return FHIRAllergyIntolerance
     */
    public function createProvenanceResource($dataRecord, $encode = false)
    {
        if (!($dataRecord instanceof FHIRAllergyIntolerance)) {
            throw new \BadMethodCallException("Data record should be correct instance class");
        }
        $fhirProvenanceService = new FhirProvenanceService();
        $fhirProvenance = $fhirProvenanceService->createProvenanceForDomainResource($dataRecord, $dataRecord->getRecorder());
        if ($encode) {
            return json_encode($fhirProvenance);
        } else {
            return $fhirProvenance;
        }
    }

    /**
     * Parses an OpenEMR allergyIntolerance record, returning the equivalent FHIR AllergyIntolerance Resource
     *
     * @param array $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to false.
     * @return FHIRAllergyIntolerance
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false)
    {
        $allergyIntoleranceResource = new FHIRAllergyIntolerance();
        $fhirMeta = new FHIRMeta();
        $fhirMeta->setVersionId("1");
        if (!empty($dataRecord['date'])) {
            $fhirMeta->setLastUpdated(new FHIRInstant(UtilsService::getLocalDateAsUTC($dataRecord['modifydate'])));
        } else {
            $fhirMeta->setLastUpdated(new FHIRInstant(UtilsService::getDateFormattedAsUTC()));
        }
        $allergyIntoleranceResource->setMeta($fhirMeta);

        $id = new FHIRId();
        $id->setValue($dataRecord['uuid']);
        $allergyIntoleranceResource->setId($id);

        $clinicalStatus = "inactive";
        if ($dataRecord['outcome'] == '1' && isset($dataRecord['enddate'])) {
            $clinicalStatus = "resolved";
        } elseif (!isset($dataRecord['enddate'])) {
            $clinicalStatus = "active";
        }
        $clinical_Status = new FHIRCodeableConcept();
        $clinical_Status->addCoding(
            [
            'system' => "http://terminology.hl7.org/CodeSystem/allergyintolerance-clinical",
            'code' => $clinicalStatus,
            'display' => ucwords($clinicalStatus),
            ]
        );
        $allergyIntoleranceResource->setClinicalStatus($clinical_Status);

        $allergyIntoleranceCategory = new FHIRAllergyIntoleranceCategory();
        // @see https://www.hl7.org/fhir/us/core/StructureDefinition-us-core-allergyintolerance-definitions.html#AllergyIntolerance.category
        $allergyIntoleranceCategory->setValue("medication");
        $allergyIntoleranceResource->addCategory($allergyIntoleranceCategory);

        if (isset($dataRecord['severity_al'])) {
            $criticalityCode = [
                "mild" => ["code" => "low", "display" => "Low Risk"],
                "mild_to_moderate" => ["code" => "low", "display" => "Low Risk"],
                "moderate" => ["code" => "low", "display" => "Low Risk"],
                "moderate_to_severe" => ["code" => "high", "display" => "High Risk"],
                "severe" => ["code" => "high", "display" => "High Risk"],
                "life_threatening_severity" => ["code" => "high", "display" => "High Risk"],
                "fatal" => ["code" => "high", "display" => "High Risk"],
                "unassigned" => ["code" => "unable-to-assess", "display" => "Unable to Assess Risk"],
            ];
            $criticality = new FHIRAllergyIntoleranceCriticality();
            $criticality->setValue($criticalityCode[$dataRecord['severity_al']]['code']);
            $allergyIntoleranceResource->setCriticality($criticality);
        }

        if (isset($dataRecord['puuid'])) {
            $patient = new FHIRReference();
            $patient->setReference('Patient/' . $dataRecord['puuid']);
            $allergyIntoleranceResource->setPatient($patient);
        }

        if (isset($dataRecord['practitioner']) && !empty($dataRecord['practitioner_npi'])) {
            $recorder = new FHIRReference();
            $recorder->setReference('Practitioner/' . $dataRecord['practitioner']);
            $allergyIntoleranceResource->setRecorder($recorder);
        }

        // OpenEMR stores one reaction; coded values are persisted as typed code strings and
        // expanded by AllergyIntoleranceService when read.
        $reactionCodings = $dataRecord['reaction'] ?? null;
        if (is_array($reactionCodings) && $reactionCodings !== []) {
            $reaction = new FHIRAllergyIntoleranceReaction();
            $reactionConcept = new FHIRCodeableConcept();
            $reactionTitle = $dataRecord['reaction_title'] ?? '';
            if (!is_string($reactionTitle)) {
                throw new \UnexpectedValueException('Allergy reaction title must be a string');
            }

            foreach ($reactionCodings as $code => $codeValues) {
                $reactionCoding = new FHIRCoding();
                // some of our codes are parsed as numbers on the underlying service.. and we need to force them as
                // strings
                if (is_numeric($code)) {
                    $code = "$code";
                }

                // setCode() is declared as taking a FHIRCode; FHIRCode::jsonSerialize() returns
                // the raw value, so the emitted resource is unchanged.
                $reactionCoding->setCode(new FHIRCode($code));
                $display = !empty($codeValues['description']) ? $codeValues['description'] : $reactionTitle;
                // we trim as some of the database values have white space which violates ONC spec
                $reactionCoding->setDisplay(trim((string) $display));
                // @see http://hl7.org/fhir/R4/valueset-clinical-findings.html
                $reactionCoding->setSystem($codeValues['system']);
                $reactionConcept->addCoding($reactionCoding);
            }
            if ($reactionTitle !== '') {
                $reactionConcept->setText(new FHIRString($reactionTitle));
            }
            $reaction->addManifestation($reactionConcept);
            $allergyIntoleranceResource->addReaction($reaction);
        } elseif (
            is_string($dataRecord['reaction'] ?? null)
            && $dataRecord['reaction'] !== ''
            && $dataRecord['reaction'] !== 'unassigned'
        ) {
            $reaction = new FHIRAllergyIntoleranceReaction();
            $reactionConcept = new FHIRCodeableConcept();
            $reactionTitle = $dataRecord['reaction_title'] ?? $dataRecord['reaction'];
            if (!is_string($reactionTitle)) {
                throw new \UnexpectedValueException('Allergy reaction title must be a string');
            }
            $reactionConcept->setText(new FHIRString($reactionTitle));
            $reaction->addManifestation($reactionConcept);
            $allergyIntoleranceResource->addReaction($reaction);
        } else {
            $reaction = new FHIRAllergyIntoleranceReaction();
            $reaction->addManifestation(UtilsService::createDataAbsentUnknownCodeableConcept());
            $allergyIntoleranceResource->addReaction($reaction);
        }

        if (is_string($dataRecord['comments'] ?? null) && $dataRecord['comments'] !== '') {
            $note = new FHIRAnnotation();
            $note->setText(new FHIRMarkdown($dataRecord['comments']));
            $allergyIntoleranceResource->addNote($note);
        }

        if (!empty($dataRecord['diagnosis'])) {
            $diagnosisCoding = new FHIRCoding();
            $diagnosisCode = new FHIRCodeableConcept();
            foreach ($dataRecord['diagnosis'] as $code => $codeValues) {
                // some of our codes are parsed as numbers on the underlying service.. and we need to force them as
                // strings
                if (is_numeric($code)) {
                    $code = "$code";
                }
                $diagnosisCoding->setCode($code);
                // if we have no display value we will just show the code value here
                $display = !empty($codeValues['description']) ? $codeValues['description'] : $dataRecord['title'];
                // we trim as some of the database values have white space which violates ONC spec
                $diagnosisCoding->setDisplay(trim((string) $display));
                $diagnosisCoding->setSystem($codeValues['system']);
                $diagnosisCode->addCoding($diagnosisCoding);
            }
            $allergyIntoleranceResource->setCode($diagnosisCode);
        } else {
            $allergyIntoleranceResource->setCode(UtilsService::createDataAbsentUnknownCodeableConcept());
        }
        // we don't have title anywhere else so we mark it as an additional narrative.  If we don't have an actual code
        // this becomes very helpful.
        $allergyIntoleranceResource->setText(UtilsService::createNarrative($dataRecord['title'], "additional"));

        $verificationStatus = new FHIRCodeableConcept();
        $verificationCoding = [
            'system' => "http://terminology.hl7.org/CodeSystem/allergyintolerance-verification",
            'code' => 'unconfirmed',
            'display' => 'Unconfirmed',
        ];
        if (!empty($dataRecord['verification'])) {
            $verificationCoding = [
                'system' => "http://terminology.hl7.org/CodeSystem/allergyintolerance-verification",
                'code' => $dataRecord['verification'],
                'display' => $dataRecord['verification_title']
            ];
        }
        $verificationStatus->addCoding($verificationCoding);
        $allergyIntoleranceResource->setVerificationStatus($verificationStatus);

        if ($encode) {
            return json_encode($allergyIntoleranceResource);
        } else {
            return $allergyIntoleranceResource;
        }
    }

    /**
     * Parses a FHIR AllergyIntolerance resource, returning the equivalent OpenEMR record.
     *
     * @param FHIRDomainResource $fhirResource The source FHIR resource
     * @return array a mapped OpenEMR data record
     */
    public function parseFhirResource(FHIRDomainResource $fhirResource): array
    {
        if (!($fhirResource instanceof FHIRAllergyIntolerance)) {
            throw new \InvalidArgumentException(
                'Expected FHIRAllergyIntolerance resource, got ' . $fhirResource::class
            );
        }

        $json = $this->resourcePayload($fhirResource);
        $data = [];

        $resourceId = $json['id'] ?? null;
        if (is_string($resourceId) && $resourceId !== '') {
            $data['uuid'] = $resourceId;
        }

        // Patient reference -> puuid (required in US Core)
        $patientRef = FhirPayloadReader::reference($json['patient'] ?? null);
        if ($patientRef !== null) {
            $parsedUuid = UtilsService::parseReferenceString($patientRef, 'Patient')['uuid'] ?? null;
            if (
                is_string($parsedUuid) && $parsedUuid !== ''
                && \OpenEMR\Common\Uuid\UuidRegistry::isValidStringUUID($parsedUuid)
            ) {
                $data['puuid'] = $parsedUuid;
            }
        }

        // Code -> title and diagnosis
        $code = $json['code'] ?? null;
        $codeCodings = FhirPayloadReader::codings($code);
        if ($codeCodings !== []) {
            $codeTypesService = new CodeTypesService();
            $diagnosisParts = [];
            foreach ($codeCodings as $coding) {
                $systemValue = $coding['system'] ?? null;
                $system = is_string($systemValue) ? $systemValue : '';
                $codeValue = $coding['code'] ?? null;
                if (is_scalar($codeValue) && $codeValue !== '' && $codeValue !== false) {
                    $diagnosisParts[] = $codeTypesService->getOpenEMRCodeForSystemAndCode($system, $codeValue);
                }
                $display = $coding['display'] ?? null;
                if (is_string($display) && $display !== '' && !isset($data['title'])) {
                    $data['title'] = $display;
                }
            }
            if ($diagnosisParts !== []) {
                $data['diagnosis'] = implode(';', $diagnosisParts);
            }
        }
        $codeText = is_array($code) ? ($code['text'] ?? null) : null;
        if (!isset($data['title']) && is_string($codeText) && $codeText !== '') {
            $data['title'] = $codeText;
        }

        // ClinicalStatus -> outcome
        $clinicalStatus = FhirPayloadReader::firstCodingCode($json['clinicalStatus'] ?? null);
        if ($clinicalStatus !== '') {
            $data['outcome'] = ($clinicalStatus === 'resolved') ? '1' : '0';
            // enddate carries the other half of the status. parseOpenEMRRecord() reads 'active'
            // whenever enddate is unset and needs it set (with outcome '1') to read 'resolved',
            // so writing outcome alone meant every non-active status read back as active.
            if ($clinicalStatus !== 'active') {
                // Date, not datetime: AllergyIntoleranceValidator declares
                // optional('enddate')->datetime('Y-m-d'), so a value carrying a time component
                // fails validation and the whole write comes back 422. The column is a datetime
                // and stores the midnight that results, which is what the read side compares.
                $data['enddate'] = date('Y-m-d');
            } else {
                // Cleared when returning to active. The read reports 'active' only while enddate
                // is unset, so an allergy written resolved and then updated back to active kept
                // its enddate and still read as inactive -- the status the caller just replaced.
                // buildUpdateColumns() binds a null on a key containing 'date' as SQL NULL.
                $data['enddate'] = null;
            }
        }

        // Criticality -> severity_al
        $criticality = $json['criticality'] ?? null;
        if (is_string($criticality) && $criticality !== '') {
            $data['severity_al'] = match ($criticality) {
                'low' => 'mild',
                'high' => 'severe',
                'unable-to-assess' => 'unassigned',
                default => 'unassigned',
            };
        }

        // VerificationStatus -> verification
        $verification = FhirPayloadReader::firstCodingCode($json['verificationStatus'] ?? null);
        if ($verification !== '') {
            $data['verification'] = $verification;
        }

        // Recorder -> lists.user. The read side joins the practitioner on
        // `users.username = lists.user` (see AllergyIntoleranceService::getAll), and
        // `practitioner_uuid` is only a read alias -- not a `lists` column -- so storing the
        // uuid under that key would be silently dropped by the BaseService column builders
        // and the recorder would be lost. Resolve it to the username here instead.
        //
        // The reference goes through PractitionerAttributionPolicy first, the same as
        // Immunization.performer and MedicationRequest.requester: recorder is an attribution
        // claim, so without it any caller holding AllergyIntolerance.write could file an allergy
        // under another clinician's name. The policy resolves the uuid to a users.id and rejects
        // anyone but the authenticated user unless the caller holds admin/users.
        $recorderRef = FhirPayloadReader::reference($json['recorder'] ?? null);
        if ($recorderRef !== null) {
            $recorderUuid = UtilsService::parseReferenceString($recorderRef, 'Practitioner')['uuid'] ?? null;
            if (is_string($recorderUuid) && $recorderUuid !== '') {
                $recorderId = (new PractitionerAttributionPolicy($this->getSession()))
                    ->resolveAndAssert(
                        $recorderUuid,
                        'AllergyIntolerance.recorder',
                        static fn(string $bytes) => BaseService::getIdByUuid($bytes, 'users', 'id')
                    );
                $username = QueryUtils::fetchSingleValue(
                    'SELECT username FROM users WHERE id = ?',
                    'username',
                    [$recorderId]
                );
                if (is_string($username) && $username !== '') {
                    $data['user'] = $username;
                }
            }
        }

        // OnsetDateTime -> begdate (validator expects Y-m-d H:i:s). Partial
        // precision is rejected rather than widened, matching the policy
        // FhirConditionService applies to the same lists.begdate column: a
        // year-only onset cannot be stored faithfully, so the caller gets a 400
        // instead of a fabricated day.
        $begdate = FhirDateTimeParser::toDbDateTime(
            $json['onsetDateTime'] ?? null,
            'AllergyIntolerance.onsetDateTime'
        );
        if ($begdate !== null) {
            $data['begdate'] = $begdate;
        }

        // Note -> comments
        $note = $json['note'] ?? null;
        $firstNote = is_array($note) ? ($note[0] ?? null) : null;
        $noteText = is_array($firstNote) ? ($firstNote['text'] ?? null) : null;
        if (is_string($noteText) && $noteText !== '') {
            $data['comments'] = $noteText;
        }

        // Reaction -> reaction code
        $reaction = $json['reaction'] ?? null;
        $firstReaction = is_array($reaction) ? ($reaction[0] ?? null) : null;
        $manifestation = is_array($firstReaction) ? ($firstReaction['manifestation'] ?? null) : null;
        $firstManifestation = is_array($manifestation) ? ($manifestation[0] ?? null) : null;
        $reactionCodings = FhirPayloadReader::codings($firstManifestation);
        if ($reactionCodings !== []) {
            $codeTypesService = new CodeTypesService();
            $reactionParts = [];
            foreach ($reactionCodings as $coding) {
                $codeValue = $coding['code'] ?? null;
                if (is_scalar($codeValue) && $codeValue !== '' && $codeValue !== false) {
                    $systemValue = $coding['system'] ?? null;
                    $system = is_string($systemValue) ? $systemValue : '';
                    $reactionParts[] = $codeTypesService->getOpenEMRCodeForSystemAndCode($system, $codeValue);
                }
            }
            if ($reactionParts !== []) {
                $data['reaction'] = implode(';', $reactionParts);
            }
        } elseif (is_array($firstManifestation)) {
            $manifestationText = $firstManifestation['text'] ?? null;
            if (is_string($manifestationText) && $manifestationText !== '') {
                $data['reaction'] = $manifestationText;
            }
        }

        // Final title fallback from narrative text
        $text = $json['text'] ?? null;
        $narrative = is_array($text) ? ($text['div'] ?? null) : null;
        if (!isset($data['title']) && is_string($narrative) && $narrative !== '') {
            $data['title'] = strip_tags($narrative);
        }

        return $data;
    }

    /**
     * Inserts an OpenEMR record into the system.
     *
     * @param mixed $openEmrRecord The parsed record from parseFhirResource()
     * @return ProcessingResult
     */
    protected function insertOpenEMRRecord($openEmrRecord)
    {
        if (!is_array($openEmrRecord)) {
            throw new \InvalidArgumentException('Expected a parsed OpenEMR AllergyIntolerance record array');
        }

        $unsupportedReaction = $this->validateStoredReaction($openEmrRecord);
        if ($unsupportedReaction !== null) {
            return $unsupportedReaction;
        }
        return $this->allergyIntoleranceService->insert($openEmrRecord);
    }

    /**
     * Updates an existing OpenEMR record.
     *
     * @param string $fhirResourceId The OpenEMR record's FHIR Resource ID (uuid)
     * @param array $updatedOpenEMRRecord The updated OpenEMR record
     * @return ProcessingResult
     */
    protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord)
    {
        $unsupportedReaction = $this->validateStoredReaction($updatedOpenEMRRecord);
        if ($unsupportedReaction !== null) {
            return $unsupportedReaction;
        }
        // The patient the caller asserts has to be the allergy's actual owner. parseFhirResource()
        // sets puuid only when AllergyIntolerance.patient resolves, and without it update() has
        // nothing to compare the stored row against. AllergyIntolerance.patient is 1..1 in R4, so
        // rejecting the omission is also what the spec asks for, and it matches how
        // MedicationRequest and ServiceRequest already handle their subject on this path.
        $puuid = $updatedOpenEMRRecord['puuid'] ?? null;
        if (!is_string($puuid) || $puuid === '') {
            $result = new ProcessingResult();
            $result->setValidationMessages([
                'patient' => 'AllergyIntolerance.patient is required and must reference a known patient',
            ]);
            return $result;
        }

        $pid = BaseService::getIdByUuid(UuidRegistry::uuidToBytes($puuid), 'patient_data', 'pid');
        if (!is_numeric($pid)) {
            $result = new ProcessingResult();
            $result->setValidationMessages([
                'patient' => 'Patient reference could not be resolved: ' . $puuid,
            ]);
            return $result;
        }

        return $this->allergyIntoleranceService->update($fhirResourceId, $updatedOpenEMRRecord, (int) $pid);
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * @param array<string, ISearchField> $openEMRSearchParameters OpenEMR search fields
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        return $this->allergyIntoleranceService->search($openEMRSearchParameters, true);
    }

    public function getProfileURIs(): array
    {
        return $this->getProfileForVersions(self::USCGI_PROFILE_URI, $this->getSupportedVersions());
    }

    public function getPatientContextSearchField(): FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('patient', SearchFieldType::REFERENCE, [new ServiceField('puuid', ServiceField::TYPE_UUID)]);
    }

    public function insert(FHIRDomainResource $fhirResource): ProcessingResult
    {
        $unsupportedInput = $this->validateAllergyWriteInput($fhirResource);
        return $unsupportedInput ?? parent::insert($fhirResource);
    }

    /** @param mixed $fhirResourceId */
    public function update($fhirResourceId, FHIRDomainResource $fhirResource): ProcessingResult
    {
        if (!is_string($fhirResourceId)) {
            throw new \InvalidArgumentException('FHIR resource ID must be a string');
        }
        $unsupportedInput = $this->validateAllergyWriteInput($fhirResource);
        return $unsupportedInput ?? parent::update($fhirResourceId, $fhirResource);
    }

    private function validateAllergyWriteInput(FHIRDomainResource $fhirResource): ?ProcessingResult
    {
        $resource = $this->resourcePayload($fhirResource);
        $notes = $resource['note'] ?? [];
        if (is_array($notes)) {
            if (count($notes) > 1) {
                return $this->unsupportedAllergyResult(
                    'note',
                    'Only one AllergyIntolerance.note can be stored'
                );
            }
            $note = $notes[0] ?? null;
            if (is_array($note)) {
                foreach ($note as $field => $value) {
                    if ($field !== 'text' && $value !== null && $value !== '' && $value !== []) {
                        return $this->unsupportedAllergyResult(
                            'note',
                            'AllergyIntolerance.note metadata cannot be stored'
                        );
                    }
                }
            }
        }
        $reactions = $resource['reaction'] ?? [];
        if (!is_array($reactions)) {
            return null;
        }

        if (count($reactions) > 1) {
            return $this->unsupportedAllergyResult(
                'reaction',
                'Only one AllergyIntolerance.reaction can be stored'
            );
        }

        foreach ($reactions as $reaction) {
            if (!is_array($reaction)) {
                continue;
            }
            foreach (['substance', 'description', 'onset', 'severity', 'exposureRoute', 'note'] as $field) {
                $value = $reaction[$field] ?? null;
                if ($value !== null && $value !== '' && $value !== []) {
                    return $this->unsupportedAllergyResult(
                        'reaction.' . $field,
                        'AllergyIntolerance.reaction.' . $field . ' is not supported'
                    );
                }
            }
            $manifestations = $reaction['manifestation'] ?? [];
            if (is_array($manifestations) && count($manifestations) > 1) {
                return $this->unsupportedAllergyResult(
                    'reaction.manifestation',
                    'Only one AllergyIntolerance.reaction.manifestation can be stored'
                );
            }
            $manifestation = is_array($manifestations) ? ($manifestations[0] ?? null) : null;
            $text = FhirPayloadReader::getString($manifestation, 'text');
            $codings = FhirPayloadReader::codings($manifestation);
            if ($codings !== []) {
                $unsupportedCoding = $this->validateReactionCodings($codings);
                if ($unsupportedCoding !== null) {
                    return $unsupportedCoding;
                }
            } elseif ($text !== null) {
                if ($text === 'unassigned' || str_contains($text, ':')) {
                    return $this->unsupportedAllergyResult(
                        'reaction.manifestation.text',
                        'AllergyIntolerance.reaction.manifestation.text cannot be stored unambiguously'
                    );
                }
                if (mb_strlen($text, 'UTF-8') > 255) {
                    return $this->unsupportedAllergyResult(
                        'reaction.manifestation.text',
                        'AllergyIntolerance.reaction.manifestation.text exceeds the 255-character storage limit'
                    );
                }
            }
        }

        return null;
    }

    /** @param list<array<array-key, mixed>> $codings */
    private function validateReactionCodings(array $codings): ?ProcessingResult
    {
        $codeTypes = new CodeTypesService();
        $seenCodes = [];
        foreach ($codings as $coding) {
            $system = FhirPayloadReader::getString($coding, 'system');
            $code = FhirPayloadReader::getString($coding, 'code');
            $type = $system !== null ? $codeTypes->getCodeTypeForSystemUrl($system) : null;
            if (
                $type === null
                || $codeTypes->getSystemForCodeType($type) !== $system
                || $code === null
                || $code === '0'
                || str_contains($code, ':')
                || str_contains($code, ';')
                || in_array($code, $seenCodes, true)
            ) {
                return $this->unsupportedAllergyResult(
                    'reaction.manifestation.coding',
                    'AllergyIntolerance.reaction.manifestation.coding cannot be stored without losing information'
                );
            }
            $seenCodes[] = $code;
        }
        return null;
    }

    /** @param array<array-key, mixed> $record */
    private function validateStoredReaction(array $record): ?ProcessingResult
    {
        $reaction = $record['reaction'] ?? null;
        if (is_string($reaction) && mb_strlen($reaction, 'UTF-8') > 255) {
            return $this->unsupportedAllergyResult(
                'reaction.manifestation',
                'The encoded allergy reaction exceeds the 255-character storage limit'
            );
        }
        return null;
    }

    /** @return array<array-key, mixed> */
    private function resourcePayload(FHIRDomainResource $resource): array
    {
        $payload = json_decode(json_encode($resource, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new \UnexpectedValueException('FHIR resource must serialize to an object');
        }
        return $payload;
    }

    private function unsupportedAllergyResult(string $field, string $message): ProcessingResult
    {
        return new FhirAllergyValidationResult($field, $message);
    }
}
