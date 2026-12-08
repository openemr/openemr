<?php

/**
 * FhirCareTeamService
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2025-2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\FHIR;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCareTeam;
use OpenEMR\FHIR\R4\FHIRElement\FHIRDateTime;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRInstant;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRElement\FHIRPeriod;
use OpenEMR\FHIR\R4\FHIRResource\FHIRCareTeam\FHIRCareTeamParticipant;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\BaseService;
use OpenEMR\Services\CareTeamService;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\FHIR\Traits\BulkExportSupportAllOperationsTrait;
use OpenEMR\Services\FHIR\Traits\FhirBulkExportDomainResourceTrait;
use OpenEMR\Services\FHIR\Traits\FhirServiceBaseEmptyTrait;
use OpenEMR\Services\FHIR\Traits\VersionedProfileTrait;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Validators\ProcessingResult;

class FhirCareTeamService extends FhirServiceBase implements IResourceUSCIGProfileService, IFhirExportableResourceService
    , IPatientCompartmentResourceService
{
    use FhirServiceBaseEmptyTrait;
    use BulkExportSupportAllOperationsTrait;
    use FhirBulkExportDomainResourceTrait;
    use VersionedProfileTrait;

    // Care Team status values per FHIR R4 spec
    // @see http://hl7.org/fhir/R4/valueset-care-team-status.html
    private const CARE_TEAM_STATUS_ACTIVE = "active";
    private const CARE_TEAM_STATUS_PROPOSED = "proposed";
    private const CARE_TEAM_STATUS_SUSPENDED = "suspended";
    private const CARE_TEAM_STATUS_INACTIVE = "inactive";
    private const CARE_TEAM_STATUS_ENTERED_IN_ERROR = "entered-in-error";
    private const CARE_TEAM_STATII = [
        self::CARE_TEAM_STATUS_ACTIVE,
        self::CARE_TEAM_STATUS_INACTIVE,
        self::CARE_TEAM_STATUS_PROPOSED,
        self::CARE_TEAM_STATUS_SUSPENDED,
        self::CARE_TEAM_STATUS_ENTERED_IN_ERROR
    ];

    // US Core 8.0 Profile URI
    const USCGI_PROFILE_URI = 'http://hl7.org/fhir/us/core/StructureDefinition/us-core-careteam';

    // USCDI v5 Care Team Member Function codes from SNOMED CT
    // @see http://hl7.org/fhir/us/core/ValueSet/us-core-careteam-provider-roles
    const CARE_TEAM_MEMBER_FUNCTION_SYSTEM = 'http://snomed.info/sct';

    /**
     * @var CareTeamService
     */
    private CareTeamService $careTeamService;

    public function __construct()
    {
        parent::__construct();
        $this->careTeamService = new CareTeamService();
    }

    /**
     * Returns an array mapping FHIR CareTeam Resource search parameters to OpenEMR CareTeam search parameters
     *
     * @return array The search parameters
     */
    protected function loadSearchParameters(): array
    {
        return [
            'patient' => $this->getPatientContextSearchField(),
            'status' => new FhirSearchParameterDefinition('status', SearchFieldType::TOKEN, ['status']),
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('uuid', ServiceField::TYPE_UUID)]),
            '_lastUpdated' => $this->getLastModifiedSearchField(),
        ];
    }

    public function getLastModifiedSearchField(): ?FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['date_updated']);
    }

    /**
     * Parses an OpenEMR careTeam record, returning the equivalent FHIR CareTeam Resource
     * Compliant with US Core 8.0 and USCDI v5 requirements
     *
     * @param  array   $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to false.
     * @return FHIRCareTeam|string|false
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false)
    {
        $careTeamResource = new FHIRCareTeam();

        // Set metadata
        $fhirMeta = new FHIRMeta();
        $fhirMeta->setVersionId('1');

        // Add US Core 8.0 profile
        $fhirMeta->addProfile(self::USCGI_PROFILE_URI);

        if (!empty($dataRecord['date'])) {
            $fhirMeta->setLastUpdated(new FHIRInstant(UtilsService::getLocalDateAsUTC($dataRecord['date'])));
        } else {
            $fhirMeta->setLastUpdated(new FHIRInstant(UtilsService::getDateFormattedAsUTC()));
        }
        $careTeamResource->setMeta($fhirMeta);

        // Set resource ID
        $id = new FHIRId();
        $id->setValue($dataRecord['uuid']);
        $careTeamResource->setId($id);

        // Set status (required by US Core)
        if (array_search($dataRecord['care_team_status'], self::CARE_TEAM_STATII) !== false) {
            $careTeamResource->setStatus($dataRecord['care_team_status']);
        } else {
            $careTeamResource->setStatus(self::CARE_TEAM_STATUS_ACTIVE);
        }

        // Set subject (required by US Core) - must be a Patient reference
        $careTeamResource->setSubject(UtilsService::createRelativeReference("Patient", $dataRecord['puuid']));

        // Set name if available (optional but useful)
        if (!empty($dataRecord['team_name'])) {
            $careTeamResource->setName($dataRecord['team_name']);
        }

        $codeTypesService = new CodeTypesService();

        // Add participants (practitioners with roles)
        $this->populateProviderTeamMembers($careTeamResource, $dataRecord, $codeTypesService);
        $this->populateFacilityTeamMembers($careTeamResource, $dataRecord, $codeTypesService);
        $this->populateRelatedPersonTeamMembers($careTeamResource, $dataRecord, $codeTypesService);
        $this->populateManagingOrganization($careTeamResource, $dataRecord);
        // inferno is having issues with the subject not validating.  I'm wondering if it has a bug with
        // the subject and a patient team member being the same reference.
        //        $this->populatePatientMember($careTeamResource, $dataRecord, $codeTypesService);

        if ($encode) {
            return json_encode($careTeamResource);
        } else {
            return $careTeamResource;
        }
    }

    protected function getRoleMappings(): array
    {
        $roleMapping = [
            'physician' => '158965000', // Medical practitioner
            'attending' => '309343006', // Attending physician
            'consulting' => '309345004', // Consultant physician
            'nurse' => '224535009', // Registered nurse
            'nurse_practitioner' => '224571005', // Nurse practitioner
            'physician_assistant' => '449161006', // Physician assistant
            'therapist' => '224538006', // Clinical therapist
            'social_worker' => '106328005', // Social worker
            'case_manager' => '768832004', // Case manager
            'primary_care' => '446050000', // Primary care provider
            'specialist' => '69280009', // Specialist physician
            'pharmacist' => '46255001', // Clinical pharmacist
            'dietitian' => '159033005', // Dietitian
            'mental_health' => '224597008', // Mental health professional
            'care_coordinator' => '768820003', // Care coordinator
            'patient_navigator' => '768821004', // Patient navigator
            'caregiver' => '133932002',
        ];
        return $roleMapping;
    }
    /**
     * Create role CodeableConcept for a provider participant
     * Uses SNOMED CT codes per US Core 8.0 requirements
     */
    private function createRoleCodeableConcept($dataRecordProvider, $codeTypesService): \OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept
    {
        // Map common roles to SNOMED CT codes for USCDI v5 compliance
        $roleMapping = $this->getRoleMappings();

        // Try to use physician_type_codes if available
        if (!empty($dataRecordProvider['physician_type_codes'])) {
            $codes = $codeTypesService->parseCode($dataRecordProvider['physician_type_codes']);
            $codes['system'] = self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM;

            // Get description from various sources
            if (!empty($dataRecordProvider['physician_type_title'])) {
                $codes['description'] = $dataRecordProvider['physician_type_title'];
            } elseif (!empty($dataRecordProvider['role_title'])) {
                $codes['description'] = $dataRecordProvider['role_title'];
            } else {
                $fullCode = $codeTypesService->getCodeWithType($codes['code'], CodeTypesService::CODE_TYPE_SNOMED_CT);
                $codes['description'] = $codeTypesService->lookup_code_description($fullCode);
            }

            if (empty($codes['description'])) {
                $codes['description'] = xlt('Healthcare professional');
            }

            return UtilsService::createCodeableConcept([$codes['code'] => $codes]);
        }

        // Try to map role to SNOMED CT code
        if (!empty($dataRecordProvider['role'])) {
            $role = strtolower((string)$dataRecordProvider['role']);
            if (isset($roleMapping[$role])) {
                $codes = [
                    'code' => $roleMapping[$role],
                    'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM,
                    'description' => $dataRecordProvider['role_title'] ?? '',
                ];
                return UtilsService::createCodeableConcept([$codes['code'] => $codes]);
            }
        }

        // Default to generic healthcare professional code
        $codes = [
            'code' => '223366009', // Healthcare professional (general)
            'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM,
            'description' => $dataRecordProvider['role_title'] ?? xlt('Healthcare professional')
        ];

        return UtilsService::createCodeableConcept([$codes['code'] => $codes]);
    }

    /**
     * Create role CodeableConcept for an organization participant
     */
    private function createOrganizationRoleCodeableConcept($dataRecordFacility, $codeTypesService): \OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept
    {
        // Default to healthcare facility code - ensure no prefix
        $defaultCode = '43741000'; // Healthcare facility (general)

        if (!empty($dataRecordFacility['facility_taxonomy'])) {
            // Ensure we're using clean SNOMED codes without prefixes
            $code = preg_replace('/^SNOMED-CT:/', '', (string)$dataRecordFacility['facility_taxonomy']);

            $codes = [
                'code' => $code,
                'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM,
                'description' => null
            ];

            // Validate the code is numeric and looks like SNOMED
            if (!preg_match('/^\d+$/', (string) $code)) {
                $codes['code'] = $defaultCode;
            }
        } else {
            $codes = [
                'code' => $defaultCode,
                'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM,
                'description' => xlt('Healthcare facility')
            ];
        }

        // Get description
        $fullCode = $codeTypesService->getCodeWithType($codes['code'], CodeTypesService::CODE_TYPE_SNOMED_CT);
        $codes['description'] = $codeTypesService->lookup_code_description($fullCode);

        if (empty($codes['description'])) {
            $codes['description'] = xlt('Healthcare facility');
        }

        return UtilsService::createCodeableConcept([$codes['code'] => $codes]);
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * @param  array<string, ISearchField> $openEMRSearchParameters OpenEMR search fields
     * @return ProcessingResult
     */
    /**
     * Parses a FHIR CareTeam into the shape consumed by CareTeamService::saveCareTeam.
     *
     * CareTeam is patient-scoped (subject is REQUIRED). Each participant.member that
     * references a Practitioner becomes a user_id-keyed team entry; each participant
     * with a CareTeam.participant.role[].coding[0].code gets that as the entry's role.
     * Other participant types (Organization, RelatedPerson) are not supported on write
     * in this implementation — the FHIR resource still parses, but only Practitioner
     * members are written. This matches the typical OpenEMR care-team data model.
     *
     * @param FHIRDomainResource $fhirResource
     * @return array<string, mixed>
     */
    public function parseFhirResource(FHIRDomainResource $fhirResource): array
    {
        if (!($fhirResource instanceof FHIRCareTeam)) {
            throw new \InvalidArgumentException(
                'Expected FHIRCareTeam resource, got ' . $fhirResource::class
            );
        }

        $json = $fhirResource->jsonSerialize();
        $data = [];

        $resourceId = $json['id'] ?? null;
        if (is_string($resourceId) && $resourceId !== '') {
            $data['uuid'] = $resourceId;
        }

        // subject.reference -> puuid (REQUIRED; resolved to pid downstream)
        $subjectRef = FhirPayloadReader::reference($json['subject'] ?? null);
        if ($subjectRef !== null) {
            $subjectUuid = UtilsService::parseReferenceString($subjectRef, 'Patient')['uuid'] ?? null;
            if (is_string($subjectUuid) && $subjectUuid !== '' && UuidRegistry::isValidStringUUID($subjectUuid)) {
                $data['puuid'] = $subjectUuid;
            }
        }

        $data['status'] = (is_string($json['status'] ?? null) && in_array($json['status'], self::CARE_TEAM_STATII, true))
            ? $json['status']
            : self::CARE_TEAM_STATUS_ACTIVE;

        $data['team_name'] = is_string($json['name'] ?? null) ? $json['name'] : '';

        // participants[].member (Practitioner) -> {user_id, role}
        // user_id resolution happens in insertOpenEMRRecord.
        $members = [];
        $participants = $json['participant'] ?? null;
        foreach (is_array($participants) ? $participants : [] as $participant) {
            if (!is_array($participant)) {
                continue;
            }
            $memberRef = FhirPayloadReader::reference($participant['member'] ?? null);
            if ($memberRef === null) {
                continue;
            }
            $memberUuid = UtilsService::parseReferenceString($memberRef, 'Practitioner')['uuid'] ?? null;
            if (!is_string($memberUuid) || $memberUuid === '' || !UuidRegistry::isValidStringUUID($memberUuid)) {
                // Rejected rather than skipped. Only Practitioner members are writable here, but
                // parseOpenEMRRecord() emits Organization and RelatedPerson participants too
                // (populateFacilityTeamMembers / populateRelatedPersonTeamMembers). Dropping them
                // silently is destructive on PUT: saveCareTeam() reconciles the full member set
                // and calls markMemberAsInactive() on every stored row missing from the submitted
                // list, so a client that GETs a team, renames it and PUTs it back would deactivate
                // every facility and contact member and still receive 200. Same reasoning as the
                // unresolvable-practitioner rejection in saveCareTeamRecord().
                throw new \InvalidArgumentException(
                    'CareTeam.participant.member supports only Practitioner references on write'
                );
            }
            $roles = $participant['role'] ?? null;
            $firstRole = is_array($roles) ? ($roles[0] ?? null) : null;
            $roleCodings = is_array($firstRole) ? ($firstRole['coding'] ?? null) : null;
            $firstRoleCoding = is_array($roleCodings) ? ($roleCodings[0] ?? null) : null;
            $role = is_array($firstRoleCoding) ? ($firstRoleCoding['code'] ?? null) : null;
            $members[] = [
                'practitioner_uuid' => $memberUuid,
                'role' => is_string($role) ? $role : '',
            ];
        }
        $data['members'] = $members;

        return $data;
    }

    /**
     * @param mixed $openEmrRecord The parsed record from parseFhirResource()
     */
    protected function insertOpenEMRRecord($openEmrRecord): ProcessingResult
    {
        if (!is_array($openEmrRecord)) {
            throw new \InvalidArgumentException('Expected a parsed OpenEMR CareTeam record array');
        }

        return $this->saveCareTeamRecord($openEmrRecord, null);
    }

    /**
     * @param string $fhirResourceId
     * @param array<array-key, mixed> $updatedOpenEMRRecord
     */
    protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord): ProcessingResult
    {
        if (!UuidRegistry::isValidStringUUID($fhirResourceId)) {
            $result = new ProcessingResult();
            $result->setValidationMessages(['uuid' => 'invalid uuid format']);
            return $result;
        }
        $teamRow = QueryUtils::querySingleRow(
            "SELECT id, pid FROM care_teams WHERE uuid = ?",
            [UuidRegistry::uuidToBytes($fhirResourceId)]
        );
        if (!is_array($teamRow)) {
            $result = new ProcessingResult();
            $result->setValidationMessages(['uuid' => 'CareTeam not found']);
            return $result;
        }
        $teamIdRaw = $teamRow['id'] ?? 0;
        $teamPidRaw = $teamRow['pid'] ?? 0;
        $teamPid = is_numeric($teamPidRaw) ? (int) $teamPidRaw : 0;

        // PUT cannot rebind a CareTeam to a different patient, and a body that tries is refused
        // rather than quietly written against the stored one -- answering 200 for a subject the
        // server ignored tells the caller their change was accepted. FhirCoverageService and
        // FhirCarePlanService already reject the same mismatch on their own update paths.
        $puuid = $updatedOpenEMRRecord['puuid'] ?? null;
        if (is_string($puuid) && $puuid !== '') {
            $bodyPid = BaseService::getIdByUuid(UuidRegistry::uuidToBytes($puuid), 'patient_data', 'pid');
            if (!is_numeric($bodyPid) || (int) $bodyPid !== $teamPid) {
                $result = new ProcessingResult();
                $result->setValidationMessages(
                    ['subject' => 'CareTeam.subject does not match the stored care team\'s patient']
                );
                return $result;
            }
        }

        return $this->saveCareTeamRecord(
            $updatedOpenEMRRecord,
            is_numeric($teamIdRaw) ? (int) $teamIdRaw : 0,
            $teamPid
        );
    }

    /**
     * Common path: resolve patient + practitioner uuids, then call
     * CareTeamService::saveCareTeam. On insert teamId is null; on update it's the
     * existing care_teams.id.
     *
     * @param array<array-key, mixed> $record
     */
    private function saveCareTeamRecord(array $record, ?int $teamId, ?int $existingPid = null): ProcessingResult
    {
        $result = new ProcessingResult();

        $pid = $existingPid;
        if ($pid === null || $pid === 0) {
            $puuid = $record['puuid'] ?? null;
            if (!is_string($puuid) || $puuid === '') {
                $result->setValidationMessages(['subject' => 'FHIR CareTeam requires a Patient subject reference']);
                return $result;
            }
            $resolved = QueryUtils::fetchSingleValue(
                'SELECT pid FROM patient_data WHERE uuid = ?',
                'pid',
                [UuidRegistry::uuidToBytes($puuid)]
            );
            if (!is_numeric($resolved)) {
                $result->setValidationMessages(['subject' => 'Patient reference could not be resolved: ' . $puuid]);
                return $result;
            }
            $pid = (int) $resolved;
        }

        $membersRaw = $record['members'] ?? [];
        $members = is_array($membersRaw) ? $membersRaw : [];
        $resolvedMembers = [];
        foreach ($members as $member) {
            if (!is_array($member)) {
                continue;
            }
            $practitionerUuid = $member['practitioner_uuid'] ?? null;
            if (!is_string($practitionerUuid) || $practitionerUuid === '') {
                continue;
            }
            $userId = QueryUtils::fetchSingleValue(
                'SELECT id FROM users WHERE uuid = ?',
                'id',
                [UuidRegistry::uuidToBytes($practitionerUuid)]
            );
            if (!is_numeric($userId)) {
                // A participant the caller named but we cannot resolve fails the save. Skipping
                // it returned success for a team that is missing a member the client believes it
                // asked for -- and worse on PUT, where the member list is reconciled: every
                // existing member absent from the surviving list gets deactivated, so one
                // unresolvable reference could empty a team and still report 200.
                $result->setValidationMessages([
                    'participant' => 'Practitioner reference could not be resolved: ' . $practitionerUuid,
                ]);
                return $result;
            }
            $role = is_string($member['role'] ?? null) ? $member['role'] : '';
            $resolvedMembers[] = [
                'user_id' => (int) $userId,
                'role' => $role,
            ];
        }

        $status = is_string($record['status'] ?? null) ? $record['status'] : self::CARE_TEAM_STATUS_ACTIVE;
        $teamName = is_string($record['team_name'] ?? null) ? $record['team_name'] : '';

        try {
            // The constructor already built one; a second costs another uuid backfill scan
            // across four tables on every write that reaches here.
            $savedTeamId = $this->careTeamService->saveCareTeam($pid, $teamId, $teamName, $resolvedMembers, $status);
        } catch (SqlQueryException | \RuntimeException | \LogicException $e) {
            // The class list is deliberate and stays narrow. ForbiddenCatchTypeRule rejects any
            // catch related to \Error or \ErrorException -- which rules out \Throwable and
            // \Exception alike -- because an Error here is a bug in this code, not a failed
            // request, and it belongs in the global handler rather than dressed up as a tidy
            // CareTeam error. These three are what a save can legitimately fail with.
            ServiceContainer::getLogger()->error('CareTeam save failed', ['pid' => $pid, 'exception' => $e]);
            $result->addInternalError('CareTeam could not be saved');
            return $result;
        }

        // Keyed on the id saveCareTeam() actually wrote. Selecting the patient's newest row
        // instead would let two concurrent POSTs for one patient both read back the later
        // insert.
        $uuid = QueryUtils::fetchSingleValue(
            "SELECT uuid FROM care_teams WHERE id = ?",
            'uuid',
            [$savedTeamId]
        );
        if (!is_string($uuid)) {
            $result->addInternalError('CareTeam row could not be located after save');
            return $result;
        }

        // Read the team back through the search path. FhirServiceBase::update() feeds this
        // result into parseOpenEMRRecord(), which reads care_team_status and puuid unguarded
        // -- neither of which a hand-built ['uuid', 'pid'] row carries.
        return $this->careTeamService->getAll(
            ['uuid' => new TokenSearchField('uuid', UuidRegistry::uuidToString($uuid), true)],
            true
        );
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * @param array<array-key, mixed> $openEMRSearchParameters OpenEMR search fields
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        // FhirServiceBase declares the parameter as a bare array; CareTeamService::getAll
        // accepts only search fields, so anything else is dropped rather than forwarded.
        $search = [];
        foreach ($openEMRSearchParameters as $key => $value) {
            if ($value instanceof ISearchField || is_string($value)) {
                $search[(string) $key] = $value;
            }
        }

        return $this->careTeamService->getAll($search, true);
    }

    /**
     * Create Provenance resource for the Care Team
     */
    public function createProvenanceResource($dataRecord = [], $encode = false)
    {
        if (!($dataRecord instanceof FHIRCareTeam)) {
            throw new \BadMethodCallException("Data record should be correct instance class");
        }
        $fhirProvenanceService = new FhirProvenanceService();
        $fhirProvenance = $fhirProvenanceService->createProvenanceForDomainResource($dataRecord);
        if ($encode) {
            return json_encode($fhirProvenance);
        } else {
            return $fhirProvenance;
        }
    }

    public function getSupportedVersions(): array
    {
        // version 3.1.1 DOES NOT support RelatedPerson as care team members so we can't compatible across all versions
        if ($this->getHighestCompatibleUSCoreProfileVersion() == self::PROFILE_VERSION_3_1_1) {
            return self::PROFILE_VERSIONS_V1;
        } else {
            return self::PROFILE_VERSIONS_V2;
        }
    }

    /**
     * Get profile URIs for US Core 8.0
     */
    public function getProfileURIs(): array
    {
        return $this->getProfileForVersions(self::USCGI_PROFILE_URI, $this->getSupportedVersions());
    }

    /**
     * Get patient context search field definition
     */
    public function getPatientContextSearchField(): FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition(
            'patient',
            SearchFieldType::REFERENCE,
            [new ServiceField('puuid', ServiceField::TYPE_UUID)]
        );
    }

    public function populateProviderTeamMembers(FHIRCareTeam $careTeamResource, array $dataRecord, CodeTypesService $codeTypesService)
    {
        if (!empty($dataRecord['providers'])) {
            foreach ($dataRecord['providers'] as $dataRecordProvider) {
                $participant = new FHIRCareTeamParticipant();

                // Set period if provider_since is available
                $providerSince = $dataRecordProvider['provider_since'] ?? null;
                if (is_string($providerSince) && $providerSince !== '') {
                    $period = new FHIRPeriod();
                    // provider_since is a DATE; a date-only dateTime keeps its precision.
                    $period->setStart(new FHIRDateTime($providerSince));
                    $participant->setPeriod($period);
                }

                // Set role (required by US Core)
                $roleCodeableConcept = $this->createRoleCodeableConcept(
                    $dataRecordProvider,
                    $codeTypesService
                );
                $participant->addRole($roleCodeableConcept);

                // Set member reference (required by US Core)
                $participant->setMember(
                    UtilsService::createRelativeReference("Practitioner", $dataRecordProvider['provider_uuid'])
                );

                // Set onBehalfOf if facility is present (US Core allows this for Practitioners)
                if (!empty($dataRecordProvider['facility_uuid'])) {
                    $participant->setOnBehalfOf(
                        UtilsService::createRelativeReference("Organization", $dataRecordProvider['facility_uuid'])
                    );
                }

                $careTeamResource->addParticipant($participant);
            }
        }
    }

    public function populateFacilityTeamMembers(FHIRCareTeam $careTeamResource, array $dataRecord, CodeTypesService $codeTypesService)
    {
        // Add organizations as participants (facilities)
        if (!empty($dataRecord['facilities'])) {
            foreach ($dataRecord['facilities'] as $dataRecordFacility) {
                $organization = new FHIRCareTeamParticipant();

                // Set member reference for organization
                $organization->setMember(
                    UtilsService::createRelativeReference("Organization", $dataRecordFacility['uuid'])
                );

                // Set role for organization
                $roleCodeableConcept = $this->createOrganizationRoleCodeableConcept(
                    $dataRecordFacility,
                    $codeTypesService
                );
                $organization->addRole($roleCodeableConcept);

                $careTeamResource->addParticipant($organization);
            }
        }
    }
    public function populateRelatedPersonTeamMembers(FHIRCareTeam $careTeamResource, array $dataRecord, CodeTypesService $codeTypesService)
    {
        if ($this->getHighestCompatibleUSCoreProfileVersion() == self::PROFILE_VERSION_3_1_1) {
            return;
        }
        // Add RelatedPerson as participants (contacts)
        // for now we only support RelatedPerson type contacts but this could be expanded in future
        if (!empty($dataRecord['contacts'])) {
            foreach ($dataRecord['contacts'] as $person) {
                $participant = new FHIRCareTeamParticipant();

                // Set member reference for organization
                $participant->setMember(
                    UtilsService::createRelativeReference("RelatedPerson", $person['uuid'])
                );
                $roleMapping = $this->getRoleMappings();

                if (!empty($person['role'])) {
                    $role = strtolower((string)$person['role']);
                    if (isset($roleMapping[$role])) {
                        $codes = [
                            'code' => $roleMapping[$role],
                            'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM,
                            'description' => $person['role_title'] ?? '',
                        ];
                        $participant->addRole(UtilsService::createCodeableConcept([$codes['code'] => $codes]));
                    }
                } else {
                    $code = '407542009'; // if we don't have anything to match then we default to informal caregiver as the safest approach
                    $fullCode = CodeTypesService::CODE_TYPE_SNOMED_CT . ':' . $code;
                    $description = $codeTypesService->lookup_code_description($fullCode);
                    $participant->addRole(
                        UtilsService::createCodeableConcept(
                            [
                            $code => [
                            'code' => $code
                            ,'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM
                            ,'description' => !empty($description) ? $description : $person['role_title']
                            ]
                            ]
                        )
                    );
                }

                $careTeamResource->addParticipant($participant);
            }
        }
    }

    public function populateManagingOrganization(FHIRCareTeam $careTeamResource, array $dataRecord)
    {
        // Set managing organization if primary facility is set
        if (!empty($dataRecord['primary_facility_uuid'])) {
            $careTeamResource->addManagingOrganization(UtilsService::createRelativeReference("Organization", $dataRecord['primary_facility_uuid']));
        }
    }

    /**
     * in FHIR terminology the patient is part of the care team even though the resource still populates the identified patient
     *
     * @param  FHIRCareTeam     $careTeamResource
     * @param  array            $dataRecord
     * @param  CodeTypesService $codeTypesService
     * @return void
     */
    private function populatePatientMember(FHIRCareTeam $careTeamResource, array $dataRecord, CodeTypesService $codeTypesService)
    {
        $participant = new FHIRCareTeamParticipant();

        // Set member reference for organization
        $participant->setMember(
            UtilsService::createRelativeReference("Patient", $dataRecord['puuid'])
        );
        $code = '116154003'; // if we don't have anything to match then we default to informal caregiver as the safest approach
        $fullCode = CodeTypesService::CODE_TYPE_SNOMED_CT . ':' . $code;
        $description = $codeTypesService->lookup_code_description($fullCode);
        $participant->addRole(
            UtilsService::createCodeableConcept(
                [
                $code => [
                'code' => $code
                ,'system' => self::CARE_TEAM_MEMBER_FUNCTION_SYSTEM
                ,'description' => !empty($description) ? $description : 'Patient (person)'
                ]
                ]
            )
        );
        $careTeamResource->addParticipant($participant);
    }
}
