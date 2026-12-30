<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Matthew Vita <matthewvita48@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Matthew Vita <matthewvita48@gmail.com>
 * @copyright Copyright (c) 2018 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Search\{
    DateSearchField,
    FhirSearchWhereClauseBuilder,
    SearchFieldException,
    TokenSearchField,
    TokenSearchValue
};
use OpenEMR\Events\Services\ServiceSaveEvent;
use OpenEMR\Services\Traits\ServiceEventTrait;
use OpenEMR\Validators\EncounterValidator;
use OpenEMR\Validators\ProcessingResult;
use Particle\Validator\Validator;
use OpenEMR\BC\ServiceContainer;

class EncounterService extends BaseService implements EncounterSensitivityLookupInterface
{
    use ServiceEventTrait;

    private readonly EncounterValidator $encounterValidator;

    public const ENCOUNTER_TABLE = "form_encounter";
    private const PATIENT_TABLE = "patient_data";
    private const PROVIDER_TABLE = "users";
    private const FACILITY_TABLE = "facility";

    /**
     * Default class_code from list_options.  Defaults to outpatient ambulatory care.
     */
    const DEFAULT_CLASS_CODE = 'AMB';

    /**
     * Resolves an encounter uuid to its encounter number and patient, treating a soft-deleted
     * encounter as absent.
     *
     * Deleting an encounter flags its 'newpatient' forms row and leaves the form_encounter row
     * in place, so a lookup against form_encounter alone still finds a deleted encounter and
     * lets a write attach new data to it. Encounters with no newpatient row at all are still
     * returned, since older data may lack one; an encounter with any newpatient row flagged
     * deleted is treated as gone.
     *
     * @return array{encounter: int, pid: int}|null Null when the uuid is malformed, unknown or deleted.
     */
    public static function getActiveEncounterByUuid(string $uuid): ?array
    {
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT fe.`encounter`, fe.`pid` FROM `form_encounter` fe'
            . ' WHERE fe.`uuid` = ?'
            // NOT EXISTS rather than a LEFT JOIN filter: forms allows more than one newpatient
            // row per encounter, and a join would let a surviving row outvote a deleted one.
            . " AND NOT EXISTS (SELECT 1 FROM `forms` f WHERE f.`encounter` = fe.`encounter`"
            . " AND f.`pid` = fe.`pid` AND f.`formdir` = 'newpatient' AND f.`deleted` <> 0)"
            . ' LIMIT 1',
            [UuidRegistry::uuidToBytes($uuid)]
        );
        if (!is_array($row)) {
            return null;
        }
        $encounter = $row['encounter'] ?? null;
        $pid = $row['pid'] ?? null;
        if (!is_numeric($encounter) || !is_numeric($pid)) {
            return null;
        }

        return ['encounter' => (int) $encounter, 'pid' => (int) $pid];
    }

    public function __construct()
    {
        parent::__construct('form_encounter');
        UuidRegistry::createMissingUuidsForTables([self::ENCOUNTER_TABLE, self::PATIENT_TABLE, self::PROVIDER_TABLE,
            self::FACILITY_TABLE]);
        $this->encounterValidator = new EncounterValidator();
    }

    /**
     * Returns a list of encounters matching the encounter identifier.
     *
     * @param  $eid     The encounter identifier of particular encounter
     * @param  $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     *                    payload.
     */
    public function getEncounterById($eid, $puuidBind = null)
    {
        $search = ['eid' => new TokenSearchField('eid', [new TokenSearchValue($eid)])];
        return $this->search($search, true, $puuidBind);
    }

    /**
     * Returns a list of encounters matching the encounter identifier.
     *
     * @param  $euuid     The encounter identifier of particular encounter
     * @param  $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     *                    payload.
     */
    public function getEncounter($euuid, $puuidBind = null)
    {
        $search = ['euuid' => new TokenSearchField('euuid', [new TokenSearchValue($euuid, null, true)])];
        return $this->search($search, true, $puuidBind);
    }

    /**
     * Returns an encounter matching the patient and encounter identifier.
     *
     * @param  $pid          The legacy identifier of particular patient
     * @param  $encounter_id The identifier of a particular encounter
     * @return array         first row of encounter data
     */
    public function getOneByPidEid($pid, $encounter_id)
    {
        $encounterResult = $this->search(['pid' => $pid, 'eid' => $encounter_id], $options = ['limit' => '1']);
        if ($encounterResult->hasData()) {
            return $encounterResult->getData()[0];
        }
        return [];
    }

    public function getUuidFields(): array
    {
        return ['provider_uuid', 'facility_uuid', 'euuid', 'puuid', 'billing_facility_uuid'
            , 'facility_location_uuid', 'billing_location_uuid', 'referrer_uuid'];
    }

    /**
     * Given a patient pid return the most recent patient encounter for that patient
     *
     * @param $pid The unique public id (pid) for the patient.
     * @return array|null Returns the encounter if found, null otherwise
     */
    public function getMostRecentEncounterForPatient($pid): ?array
    {
        $pid = new TokenSearchField('pid', [new TokenSearchValue($pid, null)]);
        // we discovered that most queries were ordering by encounter id which may NOT be the most recent encounter as
        // an older historical encounter may be entered after a more recent encounter, so ordering be encounter id screws
        // this up.
        $result = $this->search(['pid' => $pid], true, '', ['limit' => 1, 'order' => '`date` DESC']);
        if ($result->hasData()) {
            return array_pop($result->getData());
        }
        return null;
    }

    /**
     * Returns a list of encounters matching optional search criteria.
     * Search criteria is conveyed by array where key = field/column name, value = field value.
     * If no search criteria is provided, all records are returned.
     *
     * @param array  $search         search array parameters
     * @param bool   $isAndCondition specifies if AND condition is used for multiple criteria. Defaults to true.
     * @param string $puuidBindValue - Optional puuid to only allow visibility of the patient with this puuid.
     * @param array  $options        - Optional array of sql clauses like LIMIT, ORDER, etc
     */
    public function search($search = [], $isAndCondition = true, $puuidBindValue = '', $options = []): ProcessingResult
    {
        $limit = $options['limit'] ?? null;
        $sqlBindArray = [];
        $processingResult = new ProcessingResult();

        // Validating and Converting _id to UUID byte
        if (isset($search['uuid'])) {
            $isValidEncounter = $this->encounterValidator->validateId(
                'uuid',
                self::ENCOUNTER_TABLE,
                $search['uuid'],
                true
            );
            if ($isValidEncounter !== true) {
                return $isValidEncounter;
            }
            $search['uuid'] = UuidRegistry::uuidToBytes($search['uuid']);
        }
        // passed in uuid string to bind patient via their uuid.
        // confusing ...
        if (!empty($puuidBindValue)) {
            // code to support patient binding
            $isValidPatient = $this->encounterValidator->validateId('uuid', self::PATIENT_TABLE, $puuidBindValue, true);
            if ($isValidPatient !== true) {
                return $isValidPatient;
            }
            $pid = $this->getIdByUuid(UuidRegistry::uuidToBytes($puuidBindValue), self::PATIENT_TABLE, "pid");
            if (empty($pid)) {
                $processingResult->setValidationMessages("Invalid pid");
                return $processingResult;
            }
            $search['puuid'] = new TokenSearchField('puuid', [new TokenSearchValue($puuidBindValue, null, true)]);
        }

        $sql = "SELECT fe.eid,
                       fe.euuid,
                       fe.date,
                       fe.reason,
                       fe.onset_date,
                       fe.sensitivity,
                       fe.billing_note,
                       fe.pc_catid,
                       fe.last_level_billed,
                       fe.last_level_closed,
                       fe.last_stmt_date,
                       fe.stmt_count,
                       fe.supervisor_id,
                       fe.invoice_refno,
                       fe.referral_source,
                       fe.billing_facility,
                       fe.external_id,
                       fe.last_update,
                       fe.pos_code,
                       fe.class_code,
                       class.notes as class_title,
                       opc.pc_catname,

                       patient.pid,
                       patient.puuid,
                       facilities.facility_id,
                       facilities.facility_uuid,
                       facilities.facility_name,
                       facilities.facility_location_uuid,

                       fa.billing_facility_id,
                       fa.billing_facility_uuid,
                       fa.billing_facility_name,
                       fa.billing_location_uuid,

                       fe.provider_id,
                       fe.referring_provider_id,
                       fe.ordering_provider_id,
                       fe.provider_taxonomy,
                       providers.provider_uuid,
                       providers.provider_username,
                       referrers.referrer_uuid,
                       referrers.referrer_username,
                       fe.discharge_disposition,
                       discharge_list.discharge_disposition_text


                       FROM (
                           select
                               encounter as eid,
                               uuid as euuid,
                               `date`,
                               reason,
                               onset_date,
                               sensitivity,
                               billing_note,
                               pc_catid,
                               last_level_billed,
                               last_level_closed,
                               last_stmt_date,
                               stmt_count,
                               provider_id,
                               supervisor_id,
                               invoice_refno,
                               referral_source,
                               billing_facility,
                               external_id,
                               pos_code,
                               class_code,
                               facility_id,
                               discharge_disposition,
                               pid as encounter_pid,
                               referring_provider_id,
                               ordering_provider_id,
                               provider_taxonomy,
                               last_update
                           FROM form_encounter
                       ) fe
                       LEFT JOIN openemr_postcalendar_categories as opc
                       ON opc.pc_catid = fe.pc_catid
                       LEFT JOIN list_options as class ON class.option_id = fe.class_code
                       LEFT JOIN (
                           select
                                facility.id AS billing_facility_id
                                ,facility.uuid AS billing_facility_uuid
                                ,facility.`name` AS billing_facility_name
                                ,locations.uuid AS billing_location_uuid
                           from facility
                           LEFT JOIN uuid_mapping AS locations
                               ON locations.target_uuid = facility.uuid AND locations.resource='Location'
                       ) fa ON fa.billing_facility_id = fe.billing_facility
                       LEFT JOIN (
                           select
                                  pid
                                 ,uuid AS puuid
                           FROM patient_data
                       ) patient ON fe.encounter_pid = patient.pid
                       LEFT JOIN (
                           select
                                id AS provider_provider_id
                                ,uuid AS provider_uuid
                                ,`username` AS provider_username
                            FROM users
                            WHERE
                                npi IS NOT NULL and npi != ''
                       ) providers ON fe.provider_id = providers.provider_provider_id
                       LEFT JOIN (
                           select
                                id AS referring_provider_id
                                ,uuid AS referrer_uuid
                                ,`username` AS referrer_username
                            FROM users
                            WHERE
                                npi IS NOT NULL and npi != ''
                       ) referrers ON fe.referring_provider_id = referrers.referring_provider_id
                       LEFT JOIN (
                           select
                                facility.id AS facility_id
                                ,facility.uuid AS facility_uuid
                                ,facility.`name` AS facility_name
                                ,`locations`.`uuid` AS facility_location_uuid
                           from facility
                           LEFT JOIN uuid_mapping AS locations
                               ON locations.target_uuid = facility.uuid AND locations.resource='Location'
                       ) facilities ON facilities.facility_id = fe.facility_id
                       LEFT JOIN (
                           select option_id AS discharge_option_id
                           ,title AS discharge_disposition_text
                           FROM list_options
                           WHERE list_id = 'discharge-disposition'
                       ) discharge_list ON fe.discharge_disposition = discharge_list.discharge_option_id";

        try {
            $whereFragment = FhirSearchWhereClauseBuilder::build($search, $isAndCondition);
            $sql .= $whereFragment->getFragment();

            if (empty($options['order'])) {
                $sql .= " ORDER BY fe.eid DESC";
            } else {
                $sql .= " ORDER BY " . $options['order'];
            }


            if (is_int($limit) && $limit > 0) {
                $sql .= " LIMIT " . $limit;
            }

            $records = QueryUtils::fetchRecords($sql, $whereFragment->getBoundValues());

            foreach ($records as $row) {
                $resultRecord = $this->createResultRecordFromDatabaseResult($row);
                $processingResult->addData($resultRecord);
            }
        } catch (SqlQueryException $exception) {
            // we shouldn't hit a query exception
            ServiceContainer::getLogger()->error($exception->getMessage(), ['trace' => $exception->getTraceAsString()]);
            $processingResult->addInternalError("Error selecting data from database");
        } catch (SearchFieldException $exception) {
            ServiceContainer::getLogger()->error($exception->getMessage(), ['trace' => $exception->getTraceAsString(), 'field' => $exception->getField()]);
            $processingResult->setValidationMessages([$exception->getField() => $exception->getMessage()]);
        }

        return $processingResult;
    }

    /**
     * Inserts a new Encounter record.
     *
     * @param $puuid The patient identifier of particular encounter
     * @param $data  The encounter fields (array) to insert.
     * @param ?string $authorized the encounter form's `forms.authorized` value; when null (every caller but the
     *               arrival path), the provider id is stored there, as before
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     *               payload.
     */
    public function insertEncounter($puuid, $data, ?string $authorized = null)
    {
        $processingResult = new ProcessingResult();
        $processingResult = $this->encounterValidator->validate(
            array_merge($data, ["puuid" => $puuid]),
            EncounterValidator::DATABASE_INSERT_CONTEXT
        );

        if (!$processingResult->isValid()) {
            return $processingResult;
        }

        $encounter = QueryUtils::generateId();
        $data['encounter'] = $encounter;
        $data['uuid'] = UuidRegistry::getRegistryForTable(self::ENCOUNTER_TABLE)->createUuid();
        if (empty($data['date'])) {
            $data['date'] = date("Y-m-d");
        }
        $puuidBytes = UuidRegistry::uuidToBytes($puuid);
        $data['pid'] = $this->getIdByUuid($puuidBytes, self::PATIENT_TABLE, "pid");

        if (is_array($data) && array_key_exists('provider_taxonomy', $data)) {
            $data['provider_taxonomy'] = $this->resolveEncounterTaxonomy($data['provider_id'] ?? null, $data['provider_taxonomy']);
        }
        $data = $this->dispatchSaveEvent(ServiceSaveEvent::EVENT_PRE_SAVE, $data);
        $query = $this->buildInsertColumns($data);
        $sql = " INSERT INTO form_encounter SET ";
        $sql .= $query['set'];

        $results = sqlInsert(
            $sql,
            $query['bind']
        );

        (new FormService())->addForm(
            $encounter,
            "New Patient Encounter",
            $results,
            "newpatient",
            $data['pid'],
            $authorized ?? $data["provider_id"],
            $data["date"],
            $data['user'],
            $data['group']
        );

        if ($results) {
            $processingResult = $this->getEncounter(UuidRegistry::uuidToString($data['uuid']), $puuid);
            if ($processingResult->hasData()) {
                $data = $processingResult->getFirstDataResult();
                $data['encounter'] = $encounter; // make sure to be backwards compatible
                $record = $this->dispatchSaveEvent(ServiceSaveEvent::EVENT_POST_SAVE, $data);
                $processingResult->setData([$record]);
            } else {
                $processingResult->addInternalError("Failed to retrieve record after insert");
            }
        } else {
            $processingResult->addInternalError("error processing SQL Insert");
        }

        return $processingResult;
    }

    /**
     * The taxonomy code to store for an encounter: the chosen code when it is one of the encounter provider's
     * codes, otherwise an empty string, which means the provider's primary taxonomy applies. The empty string
     * (not null) is deliberate: the update builder skips null values, so null could not clear an earlier choice.
     * When the data does not name a provider (an update), the encounter's current provider is used.
     */
    private function resolveEncounterTaxonomy(mixed $providerId, mixed $chosen, mixed $encounter = null, mixed $pid = null): string
    {
        if ($providerId === null && $encounter !== null) {
            $providerId = QueryUtils::fetchSingleValue(
                'SELECT `provider_id` FROM `form_encounter` WHERE `encounter` = ? AND `pid` = ?',
                'provider_id',
                [$encounter, $pid]
            );
        }
        $userId = filter_var($providerId, FILTER_VALIDATE_INT);
        if ($userId === false || !is_string($chosen)) {
            return '';
        }
        return (new UserTaxonomyService())->resolveChoice($userId, $chosen) ?? '';
    }

    /**
     * Updates an existing Encounter record.
     *
     * @param $puuid The patient identifier of particular encounter.
     * @param $euuid - The Encounter identifier used for update.
     * @param $data  - The updated Encounter data fields
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     *               payload.
     */
    public function updateEncounter($puuid, $euuid, $data)
    {
        $processingResult = new ProcessingResult();
        $processingResult = $this->encounterValidator->validate(
            array_merge($data, ["puuid" => $puuid, "euuid" => $euuid]),
            EncounterValidator::DATABASE_UPDATE_CONTEXT
        );

        if (!$processingResult->isValid()) {
            return $processingResult;
        }

        $puuidBytes = UuidRegistry::uuidToBytes($puuid);
        $euuidBytes = UuidRegistry::uuidToBytes($euuid);
        $pid = $this->getIdByUuid($puuidBytes, self::PATIENT_TABLE, "pid");
        $encounter = $this->getIdByUuid($euuidBytes, self::ENCOUNTER_TABLE, "encounter");

        $facilityService = new FacilityService();
        $facilityresult = $facilityService->getById($data["facility_id"]);
        $facility = $facilityresult['name'];
        $result = sqlQuery("SELECT sensitivity FROM form_encounter WHERE encounter = ?", [$encounter]);
        if ($result['sensitivity'] && !AclMain::aclCheckCore('sensitivities', $result['sensitivity'])) {
            return "You are not authorized to see this encounter.";
        }

        // See view.php to allow or disallow updates of the encounter date.
        if (!AclMain::aclCheckCore('encounters', 'date_a')) {
            unset($data["date"]);
        }

        $data['facility'] = $facility;
        if (is_array($data) && array_key_exists('provider_taxonomy', $data)) {
            $data['provider_taxonomy'] = $this->resolveEncounterTaxonomy($data['provider_id'] ?? null, $data['provider_taxonomy'], $encounter, $pid);
        } elseif (is_array($data) && isset($data['provider_id'])) {
            // The provider changed and no taxonomy was submitted: the stored code was chosen for the previous
            // provider, so clear it (empty means the new provider's primary applies).
            $storedProvider = QueryUtils::fetchSingleValue(
                'SELECT `provider_id` FROM `form_encounter` WHERE `encounter` = ? AND `pid` = ?',
                'provider_id',
                [$encounter, $pid]
            );
            if (UserTaxonomyService::providerChanged($storedProvider, $data['provider_id'])) {
                $data['provider_taxonomy'] = '';
            }
        }
        $data = $this->dispatchSaveEvent(ServiceSaveEvent::EVENT_PRE_SAVE, $data);

        $query = $this->buildUpdateColumns($data);
        $sql = " UPDATE form_encounter SET ";
        $sql .= $query['set'];
        $sql .= " WHERE encounter = ?";
        $sql .= " AND pid = ?";

        $query['bind'][] = $encounter;
        $query['bind'][] = $pid;
        $results = sqlStatement(
            $sql,
            $query['bind']
        );

        if ($results) {
            $processingResult = $this->getEncounter($euuid, $puuid);
            if ($processingResult->hasData()) {
                $record = $this->dispatchSaveEvent(ServiceSaveEvent::EVENT_POST_SAVE, $processingResult->getFirstDataResult());
                $processingResult->setData([$record]);
            }
        } else {
            $processingResult->addInternalError("error processing SQL Update");
        }

        return $processingResult;
    }

    public function insertSoapNote($pid, $eid, $data)
    {
        $soapSql = " INSERT INTO form_soap SET";
        $soapSql .= "     date=NOW(),";
        $soapSql .= "     activity=1,";
        $soapSql .= "     pid=?,";
        $soapSql .= "     subjective=?,";
        $soapSql .= "     objective=?,";
        $soapSql .= "     assessment=?,";
        $soapSql .= "     plan=?";

        $soapResults = sqlInsert(
            $soapSql,
            [
                $pid,
                $data["subjective"],
                $data["objective"],
                $data["assessment"],
                $data["plan"]
            ]
        );

        if (!$soapResults) {
            return false;
        }

        $formSql = "INSERT INTO forms SET";
        $formSql .= "     date=NOW(),";
        $formSql .= "     encounter=?,";
        $formSql .= "     form_name='SOAP',";
        $formSql .= "     authorized='1',";
        $formSql .= "     form_id=?,";
        $formSql .= "     pid=?,";
        $formSql .= "     formdir='soap'";

        $formResults = sqlInsert(
            $formSql,
            [
                $eid,
                $soapResults,
                $pid
            ]
        );

        return [$soapResults, $formResults];
    }

    public function updateSoapNote($pid, $eid, $sid, $data): int
    {
        // Scope by pid+eid so a leaked sid can't rewrite another record.
        // Returns affected-row count so the REST caller can distinguish 200 from 404.
        $existingSoapNote = $this->getSoapNote($pid, $eid, $sid);
        if (!is_array($existingSoapNote) || ($existingSoapNote === [])) {
            return 0;
        }

        // form_soap has no encounter column; join forms.form_id and filter
        // through forms.encounter (matches getSoapNote).
        $sql = " UPDATE form_soap AS fs";
        $sql .= " JOIN forms AS fo ON fo.form_id = fs.id AND fo.formdir = 'soap'";
        $sql .= " SET fs.date=NOW(),";
        $sql .= "     fs.activity=1,";
        $sql .= "     fs.subjective=?,";
        $sql .= "     fs.objective=?,";
        $sql .= "     fs.assessment=?,";
        $sql .= "     fs.plan=?";
        $sql .= " WHERE fs.id=? AND fo.encounter=? AND fs.pid=?";

        QueryUtils::sqlStatementThrowException(
            $sql,
            [
                $data["subjective"],
                $data["objective"],
                $data["assessment"],
                $data["plan"],
                $sid,
                $eid,
                $pid,
            ]
        );
        // Pre-check confirmed the row exists; treat as success even if MySQL
        // reports 0 changed rows (client resubmitted identical values).
        return 1;
    }

    /**
     * @param array<mixed> $data
     */
    public function updateVital($pid, $eid, $vid, array $data)
    {
        // Verify the vital belongs to this patient/encounter before updating
        // to prevent IDOR attacks where an attacker supplies another patient's vid.
        $vitalsService = new VitalsService();
        $existingVital = $vitalsService->getVitalsForForm($vid);
        if (empty($existingVital) || $existingVital['pid'] != $pid || $existingVital['eid'] != $eid) {
            return null;
        }

        $data['date'] = date("Y-m-d H:i:s");
        $data['activity'] = 1;
        $data['id'] = $vid;
        $existingUuid = $existingVital['uuid'] ?? null;
        if (is_string($existingUuid)) {
            $data['uuid'] = $existingUuid;
        }
        $data['pid'] = $pid;
        $data['eid'] = $eid;
        return $vitalsService->save($data);
    }

    public function insertVital($pid, $eid, $data): array
    {
        // Strip any user-supplied id to prevent IDOR — insert must always
        // create a new record, never update an existing one.
        unset($data['id']);
        $data['eid'] = $eid;
        $data['authorized'] = '1';
        $data['pid'] = $pid;
        $vitalsService = new VitalsService();
        $savedVitals = $vitalsService->save($data);

        // need to grab the form record here, not sure why people need this but sure, why not, since the old method returned
        // it we will keep the functionality.
        $vitalsFormId = $savedVitals['id'];
        $formId = intval(QueryUtils::fetchSingleValue('select id FROM forms WHERE form_id = ? ', 'id', [$vitalsFormId]));
        return [$vitalsFormId, $formId];
    }

    public function getVitals($pid, $eid)
    {
        $vitalsService = new VitalsService();
        return $vitalsService->getVitalsForPatientEncounter($pid, $eid) ?? [];
    }

    public function getVital($pid, $eid, $vid)
    {
        $vitalsService = new VitalsService();
        $vitals = $vitalsService->getVitalsForForm($vid);
        if (!empty($vitals) && $vitals['eid'] == $eid && $vitals['pid'] == $pid) {
            return $vitals;
        }
        return null;
    }

    public function getSoapNotes($pid, $eid): array
    {
        $sql = "  SELECT fs.*";
        $sql .= "  FROM forms fo";
        $sql .= "  JOIN form_soap fs on fs.id = fo.form_id";
        $sql .= "  WHERE fo.encounter = ?";
        $sql .= "    AND fs.pid = ?";

        $statementResults = sqlStatement($sql, [$eid, $pid]);

        $results = [];
        while ($row = sqlFetchArray($statementResults)) {
            $results[] = $row;
        }

        return $results;
    }

    public function getSoapNote($pid, $eid, $sid)
    {
        $sql = "  SELECT fs.*";
        $sql .= "  FROM forms fo";
        $sql .= "  JOIN form_soap fs on fs.id = fo.form_id";
        $sql .= "  WHERE fo.encounter = ?";
        $sql .= "    AND fs.id = ?";
        $sql .= "    AND fs.pid = ?";

        return sqlQuery($sql, [$eid, $sid, $pid]);
    }

    public function validateSoapNote($soapNote)
    {
        $validator = new Validator();

        $validator->optional('subjective')->lengthBetween(2, 65535);
        $validator->optional('objective')->lengthBetween(2, 65535);
        $validator->optional('assessment')->lengthBetween(2, 65535);
        $validator->optional('plan')->lengthBetween(2, 65535);

        return $validator->validate($soapNote);
    }

    public function validateVital($vital)
    {
        $validator = new Validator();

        $validator->optional('temp_method')->lengthBetween(1, 255);
        $validator->optional('note')->lengthBetween(1, 255);
        $validator->optional('BMI_status')->lengthBetween(1, 255);
        $validator->optional('bps')->numeric();
        $validator->optional('bpd')->numeric();
        $validator->optional('weight')->numeric();
        $validator->optional('height')->numeric();
        $validator->optional('temperature')->numeric();
        $validator->optional('pulse')->numeric();
        $validator->optional('respiration')->numeric();
        $validator->optional('BMI')->numeric();
        $validator->optional('waist_circ')->numeric();
        $validator->optional('head_circ')->numeric();
        $validator->optional('oxygen_saturation')->numeric();

        return $validator->validate($vital);
    }

    public function getEncountersForPatientByPid($pid)
    {
        $encounterResult = $this->search(['pid' => $pid]);
        if ($encounterResult->hasData()) {
            return $encounterResult->getData();
        }
        return [];
    }

    /**
     * The result of this function returns the format needed by the frontend with the window.left_nav.setPatientEncounter function
     */
    public function getPatientEncounterListWithCategories($pid): array
    {
        $encounters = $this->getEncountersForPatientByPid($pid);

        $encounterList = [
            'ids' => []
            ,'dates' => []
            ,'categories' => []
        ];
        foreach ($encounters as $index => $encounter) {
            $encounterList['ids'][$index] = $encounter['eid'];
            $encounterList['dates'][$index] = date("Y-m-d", strtotime((string) $encounter['date']));
            $encounterList['categories'][$index] = $encounter['pc_catname'];
        }
        return $encounterList;
    }

    /**
     * Returns the sensitivity level for the encounter matching the patient and encounter identifier:
     * an empty string when the encounter has none, and null only when no matching encounter row
     * exists, so a caller can tell an unknown patient and encounter pair from an unrestricted one.
     *
     * @throws \RuntimeException when the lookup fails or returns an unexpected value, so access checks
     *         fail closed
     */
    public function getSensitivity(mixed $pid, mixed $encounter_id): ?string
    {
        // pid and eid are integer columns, which compare the same with a number as text; given as
        // text, the lookup uses their index (FhirSearchWhereClauseBuilder keeps a number on BINARY alone).
        $encounterResult = $this->search(
            ['pid' => is_int($pid) ? (string) $pid : $pid, 'eid' => is_int($encounter_id) ? (string) $encounter_id : $encounter_id],
            options: ['limit' => 1],
        );
        // search() turns a failed query into an error result with no data, which would otherwise
        // read as an encounter with no sensitivity.
        if ($encounterResult->hasErrors()) {
            throw new \RuntimeException('Encounter sensitivity lookup failed');
        }
        if (!$encounterResult->hasData()) {
            return null;
        }
        return self::sensitivityOf($encounterResult->getData()[0] ?? null);
    }

    /**
     * Returns the sensitivity level for the therapy group's encounter: an empty string when the
     * encounter has none, and null only when the group has no such encounter.
     *
     * @throws \RuntimeException when the lookup fails or returns an unexpected value, so access checks
     *         fail closed
     */
    public function getGroupSensitivity(int $groupId, int $encounter): ?string
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `sensitivity` FROM `form_groups_encounter` WHERE `group_id` = ? AND `encounter` = ?',
            [$groupId, $encounter],
        );
        if ($row === false) {
            return null;
        }
        return self::sensitivityOf($row);
    }

    /**
     * The sensitivity column of an encounter row, with a NULL column read as none ('').
     *
     * @throws \RuntimeException when the row has no sensitivity column or holds a non-string
     */
    private static function sensitivityOf(mixed $row): string
    {
        if (!is_array($row) || !array_key_exists('sensitivity', $row)) {
            throw new \RuntimeException('Encounter sensitivity lookup returned no sensitivity column');
        }
        $sensitivity = $row['sensitivity'];
        if ($sensitivity === null) {
            return '';
        }
        if (is_string($sensitivity)) {
            return $sensitivity;
        }
        throw new \RuntimeException('Encounter sensitivity has an unexpected type');
    }

    /**
     * Returns the referring provider for the encounter matching the patient and encounter identifier.
     *
     * @param  $pid          The legacy identifier of particular patient
     * @param  $encounter_id The identifier of a particular encounter
     * @return string        referring provider of first row of encounter data (it's an id from the users table)
     */
    public function getReferringProviderID($pid, $encounter_id)
    {
        $encounterResult = $this->search(['pid' => $pid, 'eid' => $encounter_id], $options = ['limit' => '1']);
        if ($encounterResult->hasData()) {
            return $encounterResult->getData()[0]['referring_provider_id'] ?? '';
        }
        return [];
    }

    /**
     * Returns the ordering provider for the encounter matching the patient and encounter identifier.
     *
     * @param  $pid          The legacy identifier of particular patient
     * @param  $encounter_id The identifier of a particular encounter
     * @return string        ordering provider of first row of encounter data (it's an id from the users table)
     */
    public function getOrderingProviderID($pid, $encounter_id)
    {
        $encounterResult = $this->search(['pid' => $pid, 'eid' => $encounter_id], $options = ['limit' => '1']);
        if ($encounterResult->hasData()) {
            return $encounterResult->getData()[0]['ordering_provider_id'] ?? '';
        }
        return [];
    }

    /**
     * Return an array of encounters within a date range
     *
     * @param  $start_date  Any encounter starting on this date
     * @param  $end_date  Any encounter ending on this date
     * @return Array Encounter data payload.
     */
    public function getEncountersByDateRange($startDate, $endDate)
    {
        $dateField = new DateSearchField('date', ['ge' . $startDate, 'le' . $endDate], DateSearchField::DATE_TYPE_DATE, $isAnd = true);
        $encounterResult = $this->search(['date' => $dateField]);
        if ($encounterResult->hasData()) {
            return $encounterResult->getData();
        }
        return [];
    }

    /**
     * Returns the default POS code that is set in the facility table.
     *
     * @return mixed
     */
    public function getPosCode($facility_id)
    {
        $sql = "SELECT pos_code FROM facility WHERE id = ?";
        $result = sqlQuery($sql, [$facility_id]);
        return $result['pos_code'];
    }

    /**
     * Calendar category (pc_catid) of an encounter, read from the encounter table of the current
     * attendant type: form_encounter for a patient, form_groups_encounter for a therapy group.
     *
     * Moved from library/encounter.inc.php (fetchCategoryIdByEncounter); null when the encounter
     * is unknown.
     */
    public static function fetchCategoryIdByEncounter(int|string $encounter): ?int
    {
        $sql = OEGlobalsBag::getInstance()->getString('attendant_type') === 'pid'
            ? 'SELECT `pc_catid` FROM `form_encounter` WHERE `encounter` = ? LIMIT 1'
            : 'SELECT `pc_catid` FROM `form_groups_encounter` WHERE `encounter` = ? LIMIT 1';
        $row = QueryUtils::querySingleRow($sql, [$encounter]);
        $categoryId = is_array($row) ? ($row['pc_catid'] ?? null) : null;
        return is_numeric($categoryId) ? (int) $categoryId : null;
    }

    /**
     * Date of service of an encounter as YYYY-MM-DD, without the time part; empty string when the
     * encounter is unknown.
     *
     * Moved from library/encounter.inc.php (fetchDateService).
     */
    public static function fetchDateService(int|string $encounter): string
    {
        $row = QueryUtils::querySingleRow("SELECT `date` FROM `form_encounter` WHERE `encounter` = ?", [$encounter]);
        $date = is_array($row) && is_string($row['date'] ?? null) ? $row['date'] : '';
        return explode(' ', $date)[0];
    }
}
