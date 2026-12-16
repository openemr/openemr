<?php

/**
 * ImmunizationService
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\StringSearchField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Validators\ImmunizationValidator;
use OpenEMR\Validators\ProcessingResult;

class ImmunizationService extends BaseService
{
    private const IMMUNIZATION_TABLE = "immunizations";
    private const PATIENT_TABLE = "patient_data";
    private readonly ImmunizationValidator $immunizationValidator;

    /**
     * Default constructor.
     */
    public function __construct()
    {
        parent::__construct(self::IMMUNIZATION_TABLE);
        UuidRegistry::createMissingUuidsForTables([self::IMMUNIZATION_TABLE, self::PATIENT_TABLE]);
        $this->immunizationValidator = new ImmunizationValidator();
    }

    public function createResultRecordFromDatabaseResult($row)
    {
        $record = parent::createResultRecordFromDatabaseResult($row);

        $record['primarySource'] = $record['primarySource'] === '1';
        // A float, as the column is: intval() turned the usual 0.5 mL dose into 0.
        $record['amount_administered'] = is_numeric($record['amount_administered']) ? (float)$record['amount_administered'] : 0.0;
        // TODO: @adunsulag check with @brady.miller and @sjpadgeet on if the OpenEMR and mysql instances always in UTC time?
        $dates = ['create_date', 'administered_date', 'expiration_date', 'education_date'];

        foreach ($dates as $date) {
            if (isset($record[$date])) {
                $record[$date] = date('c', strtotime((string) $record[$date]));
            }
        }
        return $record;
    }

    public function getUuidFields(): array
    {
        return ['uuid', 'puuid', 'provider_uuid', 'euuid', 'facility_uuid', 'facility_location_uuid'];
    }

    public function search(array $search, $isAndCondition = true): ProcessingResult
    {
        $sql = "SELECT immunizations.id,
                immunizations.uuid,
                patient.puuid,
                administered_date,
                cvx_code,
                cvx.code_text as cvx_code_text,
                manufacturer,
                lot_number,
                added_erroneously,
                administered_by_id,
                administered_by,
                education_date,
                note,
                create_date,
                update_date,
                amount_administered,
                amount_administered_unit,
                dose_unit.title as amount_administered_unit_title,
                expiration_date,
                route,
                administration_site,
                site.title as site_display,
                site.notes as site_code,
                completion_status,
                immunizations.reason_code,
                immunizations.refusal_reason,
                refusal_reasons.refusal_reason_codes,
                refusal_reasons.refusal_reason_cdc_nip_code,
                refusal_reasons.refusal_reason_description,
                providers.provider_uuid,
                providers.provider_npi,
                providers.provider_username,

                IF(
                    IF(
                        information_source = 'new_immunization_record' AND
                        IF(administered_by IS NOT NULL OR administered_by_id IS NOT NULL, TRUE, FALSE),
                        TRUE,
                        FALSE
                    ) OR
                    IF(
                        information_source = 'other_provider' OR
                        information_source = 'birth_certificate' OR
                        information_source = 'school_record' OR
                        information_source = 'public_agency',
                        TRUE,
                        FALSE
                    ),
                    TRUE,
                    FALSE
                ) as primarySource,
                enc.euuid,
                enc.facility_uuid,
                enc.facility_location_uuid
                FROM immunizations
                LEFT JOIN (
                    SELECT uuid AS puuid
                    ,pid
                    FROM patient_data
                ) patient ON immunizations.patient_id = patient.pid
                LEFT JOIN code_types as cvx_type ON cvx_type.ct_key = 'CVX'
                LEFT JOIN codes as cvx ON cvx.code = immunizations.cvx_code AND cvx.code_type = cvx_type.ct_id
                LEFT JOIN list_options as site ON site.list_id = 'immunization_administered_site' AND site.option_id = immunizations.administration_site
                LEFT JOIN list_options as dose_unit ON dose_unit.list_id = 'drug_units' AND dose_unit.option_id = immunizations.amount_administered_unit
                LEFT JOIN (
                    select
                        uuid AS provider_uuid
                        ,npi AS provider_npi
                        ,username AS provider_username
                        ,id AS provider_id
                    FROM
                        users
                ) providers ON immunizations.administered_by_id = providers.provider_id
                LEFT JOIN (
                    SELECT option_id as refusal_reason_id,
                           notes AS refusal_reason_cdc_nip_code,
                           codes AS refusal_reason_codes,
                           title AS refusal_reason_description
                   FROM list_options
                   WHERE list_id = 'immunization_refusal_reason'
               ) refusal_reasons ON immunizations.refusal_reason = refusal_reasons.refusal_reason_id
               LEFT JOIN (
                   SELECT
                       form_encounter.uuid AS euuid
                        , form_encounter.encounter AS eid
                        , facility.uuid AS facility_uuid
                        , uuid_mapping.uuid AS facility_location_uuid
                   FROM
                       form_encounter
                   LEFT JOIN
                       facility ON form_encounter.facility_id = facility.id
                   LEFT JOIN
                       uuid_mapping ON facility.uuid = uuid_mapping.target_uuid
                   WHERE
                       uuid_mapping.resource = 'Location'
               ) enc ON immunizations.encounter_id = enc.eid
               ";

        $whereClause = FhirSearchWhereClauseBuilder::build($search, $isAndCondition);

        $sql .= $whereClause->getFragment();
        $sqlBindArray = $whereClause->getBoundValues();
        $statementResults =  QueryUtils::sqlStatementThrowException($sql, $sqlBindArray);


        $processingResult = new ProcessingResult();
        while ($row = sqlFetchArray($statementResults)) {
            $resultRecord = $this->createResultRecordFromDatabaseResult($row);
            $processingResult->addData($resultRecord);
        }
        return $processingResult;
    }

    /**
     * Returns a list of immunizations matching optional search criteria.
     * Search criteria is conveyed by array where key = field/column name, value = field value.
     * If no search criteria is provided, all records are returned.
     *
     * @param array<string, ISearchField|string> $search search array parameters
     * @param  $isAndCondition specifies if AND condition is used for multiple criteria. Defaults to true.
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function getAll(array $search = [], $isAndCondition = true, $puuidBind = null)
    {
        if (isset($search['patient.uuid'])) {
            $isValidEncounter = $this->immunizationValidator->validateId(
                'uuid',
                self::PATIENT_TABLE,
                $search['patient.uuid'],
                true
            );
            if ($isValidEncounter !== true) {
                return $isValidEncounter;
            }
            $search['patient.uuid'] = UuidRegistry::uuidToBytes($search['patient.uuid']);
        }

        if (!empty($puuidBind)) {
            // code to support patient binding
            $isValidEncounter = $this->immunizationValidator->validateId(
                'uuid',
                self::PATIENT_TABLE,
                $puuidBind,
                true
            );
            if ($isValidEncounter !== true) {
                return $isValidEncounter;
            }
        }

        $newSearch = [];
        foreach ($search as $key => $value) {
            if (!$value instanceof ISearchField) {
                $newSearch[$key] = new StringSearchField($key, [$value], SearchModifier::EXACT);
            } else {
                $newSearch[$key] = $value;
            }
        }

        // override puuid, this replaces anything in search if it is already specified.
        if (isset($puuidBind)) {
            $newSearch['puuid'] = new TokenSearchField('puuid', $puuidBind, true);
        }
        return $this->search($newSearch, $isAndCondition);
    }

    /**
     * Returns a single immunization record by id.
     * @param $uuid - The immunization uuid identifier in string format.
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function getOne($uuid, $puuidBind = null)
    {
        $search['uuid'] = new TokenSearchField('uuid', $uuid, true);
        if (isset($puuidBind)) {
            $search['patient'] = new TokenSearchField('puuid', $puuidBind, true);
        }
        return $this->search($search);
    }


    /**
     * Inserts a new immunization record.
     *
     * @param mixed $data The immunization fields (array) to insert.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function insert($data)
    {
        if (!is_array($data) || $data === []) {
            $processingResult = new ProcessingResult();
            $processingResult->setValidationMessages(['data' => 'Invalid Data']);
            return $processingResult;
        }

        $processingResult = $this->immunizationValidator->validate(
            $data,
            ImmunizationValidator::DATABASE_INSERT_CONTEXT
        );

        if (!$processingResult->isValid()) {
            return $processingResult;
        }

        $patientIdRaw = $data['patient_id'] ?? null;
        if (!is_numeric($patientIdRaw)) {
            $processingResult->setValidationMessages(['patient_id' => 'This field is required']);
            return $processingResult;
        }
        $encounterError = $this->encounterOwnershipError($data['encounter_id'] ?? null, (int) $patientIdRaw);
        if ($encounterError !== null) {
            return $encounterError;
        }

        // The uuid_registry row and the immunizations row are written together. createUuid()
        // commits the registry entry on its own, so an insert that failed afterwards left a
        // registered uuid pointing at no record -- the error path returned cleanly and the
        // orphan stayed behind on every retry.
        try {
            [$uuid, $results] = QueryUtils::inTransaction(function () use ($data): array {
                $uuid = (new UuidRegistry(['table_name' => self::IMMUNIZATION_TABLE]))->createUuid();
                $data['uuid'] = $uuid;

                [$set, $bind] = $this->splitColumnQuery($this->buildInsertColumns($data));
                $sql  = " INSERT INTO immunizations SET";
                $sql .= "     create_date=NOW(),";
                $sql .= $set;

                return [$uuid, QueryUtils::sqlInsert($sql, $bind)];
            });
        } catch (SqlQueryException) {
            $processingResult->addInternalError("error processing SQL Insert");
            return $processingResult;
        }

        $processingResult->addData([
            'id' => $results,
            'uuid' => UuidRegistry::uuidToString($uuid),
        ]);

        return $processingResult;
    }


    /**
     * Updates an existing immunization record.
     *
     * @param $uuid - The immunization uuid identifier in string format used for update.
     * @param mixed $data - The updated immunization data fields
     * @param int|null $expectedPatientId If provided, the stored immunization's patient_id must
     *     match -- ownership check so a leaked uuid cannot be used to mutate an immunization
     *     belonging to a patient other than the caller's resolved subject.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function update($uuid, $data, ?int $expectedPatientId = null)
    {
        if (!is_array($data) || $data === []) {
            $processingResult = new ProcessingResult();
            $processingResult->setValidationMessages(['data' => 'Invalid Data']);
            return $processingResult;
        }

        $data["uuid"] = $uuid;
        $processingResult = $this->immunizationValidator->validate(
            $data,
            ImmunizationValidator::DATABASE_UPDATE_CONTEXT
        );
        if (!$processingResult->isValid()) {
            return $processingResult;
        }

        $uuidBytes = UuidRegistry::uuidToBytes($uuid);
        $rowPatientIdRaw = QueryUtils::fetchSingleValue(
            "SELECT patient_id FROM " . self::IMMUNIZATION_TABLE . " WHERE uuid = ?",
            'patient_id',
            [$uuidBytes]
        );
        if (!is_numeric($rowPatientIdRaw)) {
            $processingResult->setValidationMessages(['uuid' => 'Immunization not found']);
            return $processingResult;
        }
        $rowPatientId = (int) $rowPatientIdRaw;

        if ($expectedPatientId !== null && $rowPatientId !== $expectedPatientId) {
            // Reported as not-found rather than forbidden so a uuid probe cannot confirm the
            // existence of another patient's immunization.
            $processingResult->setValidationMessages(['uuid' => 'Immunization not found']);
            return $processingResult;
        }

        $encounterError = $this->encounterOwnershipError($data['encounter_id'] ?? null, $rowPatientId);
        if ($encounterError !== null) {
            return $encounterError;
        }

        // The owning patient is not mutable. BaseService::buildUpdateColumns() skips `pid`, but
        // this table names its owner column `patient_id`, so it would otherwise pass straight
        // into the SET clause and move the immunization to another chart.
        unset($data['patient_id']);

        [$set, $bind] = $this->splitColumnQuery($this->buildUpdateColumns($data));
        // A payload that maps to nothing updatable -- patient_id removed above, uuid skipped by
        // buildUpdateColumns() -- would otherwise emit "UPDATE immunizations SET  WHERE ...",
        // and the resulting SqlQueryException gets reported as an internal error. It is a bad
        // request, so say so.
        if (trim($set) === '') {
            $processingResult->setValidationMessages(
                ['data' => 'No updatable Immunization fields were supplied']
            );
            return $processingResult;
        }
        $sql = " UPDATE " . self::IMMUNIZATION_TABLE . " SET ";
        $sql .= $set;
        // patient_id is part of the WHERE for belt-and-braces protection if $expectedPatientId
        // was not supplied by the caller.
        $sql .= " WHERE `uuid` = ? AND `patient_id` = ?";

        $bind[] = $uuidBytes;
        $bind[] = $rowPatientId;

        try {
            QueryUtils::sqlStatementThrowException($sql, $bind);
        } catch (SqlQueryException) {
            $processingResult->addInternalError("error processing SQL Update");
            return $processingResult;
        }

        return $this->getOne($uuid);
    }

    /**
     * Splits the payload BaseService's column builders return into the SET fragment
     * and its bind list. Those builders are untyped, so the shape is asserted here
     * rather than assumed at the call sites.
     *
     * @param mixed $query
     * @return array{0: string, 1: list<mixed>}
     */
    private function splitColumnQuery(array $query): array
    {
        $set = is_array($query) ? ($query['set'] ?? null) : null;
        $bind = is_array($query) ? ($query['bind'] ?? null) : null;

        return [
            is_string($set) ? $set : '',
            is_array($bind) ? array_values($bind) : [],
        ];
    }

    /**
     * Rejects an encounter reference that belongs to a different patient.
     *
     * The FHIR adapters resolve the subject and the encounter independently, so without this
     * a write could file an immunization for patient A against patient B's visit. Returns null when
     * there is nothing to check or the encounter checks out.
     */
    private function encounterOwnershipError(mixed $encounter, int $patientId): ?ProcessingResult
    {
        if (!is_numeric($encounter) || (int) $encounter === 0) {
            return null;
        }
        $encounterPid = QueryUtils::fetchSingleValue(
            "SELECT pid FROM form_encounter WHERE encounter = ?",
            'pid',
            [(int) $encounter]
        );
        if (is_numeric($encounterPid) && (int) $encounterPid === $patientId) {
            return null;
        }
        $result = new ProcessingResult();
        $result->setValidationMessages(['encounter' => 'Encounter reference does not belong to this patient']);

        return $result;
    }
}
