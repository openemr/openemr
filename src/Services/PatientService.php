<?php

/**
 * Patient Service
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Victor Kofia <victor.kofia@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2017 Victor Kofia <victor.kofia@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryPagination;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\TableTypes;
use OpenEMR\Common\ORDataObject\ContactAddress;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\BeforePatientCreatedEvent;
use OpenEMR\Events\Patient\BeforePatientUpdatedEvent;
use OpenEMR\Events\Patient\PatientCreatedEvent;
use OpenEMR\Events\Patient\PatientUpdatedEvent;
use OpenEMR\Services\Patient\PatientActiveStatus;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchConfigClauseBuilder;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\SearchQueryConfig;
use OpenEMR\Services\Search\StringSearchField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Validators\PatientValidator;
use OpenEMR\Validators\ProcessingResult;

/**
 * @phpstan-import-type PatientDataRow from TableTypes
 */
class PatientService extends BaseService
{
    public const TABLE_NAME = 'patient_data';

    public function lockPatientForUpdate(string $patientUuid): void
    {
        QueryUtils::sqlStatementThrowException(
            'SELECT uuid FROM patient_data WHERE uuid = ? FOR UPDATE',
            [UuidRegistry::uuidToBytes($patientUuid)]
        );
    }

    /**
     * Columns allowed for sorting in patient search API.
     * This whitelist prevents SQL injection via the _sort parameter.
     */
    private const ALLOWED_SORT_COLUMNS = [
        'id',
        'pid',
        'pubpid',
        'title',
        'fname',
        'lname',
        'mname',
        'DOB',
        'sex',
        'street',
        'city',
        'state',
        'postal_code',
        'country_code',
        'phone_home',
        'phone_cell',
        'phone_biz',
        'email',
        'status',
        'date',
        'regdate',
        'last_updated',
    ];

    private readonly PatientValidator $patientValidator;

    private readonly PatientActiveStatus $activeStatus;

    /**
     * Key of translated suffix values that can be in a patient's name.
     *
     * @var array|null
     */
    private $patientSuffixKeys;

    public function __construct($base_table = null, ?PatientActiveStatus $activeStatus = null)
    {
        parent::__construct($base_table ?? self::TABLE_NAME);
        $this->patientValidator = new PatientValidator();
        $this->activeStatus = $activeStatus ?? new PatientActiveStatus(ServiceContainer::getClock());
    }

    /**
     * TODO: This should go in the ChartTrackerService and doesn't have to be static.
     *
     * @param  $pid unique patient id
     * @return \ADORecordSet
     */
    public static function getChartTrackerInformationActivity($pid)
    {
        $sql = "SELECT ct.ct_when,
                   ct.ct_userid,
                   ct.ct_location,
                   u.username,
                   u.fname,
                   u.mname,
                   u.lname
            FROM chart_tracker AS ct
            LEFT OUTER JOIN users AS u ON u.id = ct.ct_userid
            WHERE ct.ct_pid = ?
            ORDER BY ct.ct_when DESC";
        return sqlStatement($sql, [$pid]);
    }

    /**
     * TODO: This should go in the ChartTrackerService and doesn't have to be static.
     *
     * @return \ADORecordSet
     */
    public static function getChartTrackerInformation()
    {
        $sql = "SELECT ct.ct_when,
                   u.username,
                   u.fname AS ufname,
                   u.mname AS umname,
                   u.lname AS ulname,
                   p.pubpid,
                   p.fname,
                   p.mname,
                   p.lname
            FROM chart_tracker AS ct
            JOIN cttemp ON cttemp.ct_pid = ct.ct_pid AND cttemp.ct_when = ct.ct_when
            LEFT OUTER JOIN users AS u ON u.id = ct.ct_userid
            LEFT OUTER JOIN patient_data AS p ON p.pid = ct.ct_pid
            WHERE ct.ct_userid != 0
            ORDER BY p.pubpid";
        return sqlStatement($sql);
    }

    public function getFreshPid(): int
    {
        $pid = sqlQuery("SELECT MAX(pid)+1 AS pid FROM patient_data");
        /** @var int|string|null $pidValue */
        $pidValue = $pid['pid'];
        return $pidValue === null ? 1 : (int) $pidValue;
    }

    /**
     * Insert a patient record into the database
     *
     * returns the newly-created patient data array, or false in the case of
     * an error with the sql insert
     *
     * @return false|int
     */
    public function databaseInsert($data)
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $freshPid = $this->getFreshPid();
        $data['pid'] = $freshPid;
        $data['uuid'] = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();

        // The 'date' is the updated-date, and 'regdate' is the created-date
        // so set both to the current datetime.
        $data['date'] = date("Y-m-d H:i:s");
        $data['regdate'] = date("Y-m-d H:i:s");
        // we should never be null here but for legacy reasons we are going to default to this
        $createdBy = $session->get('authUserID'); // we don't let anyone else but the current user be the createdBy
        $data['created_by'] = $createdBy;
        $data['updated_by'] = $createdBy; // for an insert this is the same
        if (empty($data['pubpid'])) {
            $data['pubpid'] = $freshPid;
        }
        if (is_array($data)) {
            $data = $this->activeStatus->apply($data, []);
        }

        // Before a patient is inserted, fire the "before patient created" event so listeners can do extra processing
        $beforePatientCreatedEvent = new BeforePatientCreatedEvent($data);
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($beforePatientCreatedEvent, BeforePatientCreatedEvent::EVENT_HANDLE);
        $data = $beforePatientCreatedEvent->getPatientData();

        $query = $this->buildInsertColumns($data);
        $sql = " INSERT INTO patient_data SET ";
        $sql .= $query['set'];

        $results = sqlInsert($sql, $query['bind']);
        $data['id'] = $results;

        // Tell subscribers that a new patient has been created
        $patientCreatedEvent = new PatientCreatedEvent($data);
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($patientCreatedEvent, PatientCreatedEvent::EVENT_HANDLE);

        // If we have a result-set from our insert, return the PID,
        // otherwise return false
        if ($results) {
            return $data;
        }

        return false;
    }

    /**
     * Inserts a new patient record.
     *
     * @param array $data The patient fields (array) to insert.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function insert($data)
    {
        $processingResult = $this->patientValidator->validate($data, PatientValidator::DATABASE_INSERT_CONTEXT);

        if (!$processingResult->isValid()) {
            return $processingResult;
        }

        $data = $this->databaseInsert($data);

        if (false !== $data['pid']) {
            $processingResult->addData([
                'pid' => $data['pid'],
                'uuid' => UuidRegistry::uuidToString($data['uuid'])
            ]);
        } else {
            $processingResult->addInternalError("error processing SQL Insert");
        }

        return $processingResult;
    }

    /**
     * Do a database update using the pid from the input
     * array
     *
     * Return the data that was updated into the database. A failed save
     * throws instead.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public function databaseUpdate(array $data): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        // Get the data before update to send to the event listener
        /** @var int $pid */
        $pid = $data['pid'];
        $dataBeforeUpdate = $this->findByPid($pid);

        // The `date` column is treated as an updated_date
        $data['date'] = date("Y-m-d H:i:s");
        // we should never be null here but for legacy reasons we are going to default to this
        $updatedBy = $session->get('authUserID'); // we don't let anyone else but the current user be the updatedBy
        $data['updated_by'] = $updatedBy; // for an insert this is the same
        $table = PatientService::TABLE_NAME;
        $data = $this->activeStatus->apply($data, $dataBeforeUpdate);

        // Fire the "before patient updated" event so listeners can do extra processing before data is updated
        $beforePatientUpdatedEvent = new BeforePatientUpdatedEvent($data);
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($beforePatientUpdatedEvent, BeforePatientUpdatedEvent::EVENT_HANDLE);
        $data = $beforePatientUpdatedEvent->getPatientData();

        $query = $this->buildUpdateColumns($data);
        $sql = " UPDATE $table SET ";
        $sql .= $query['set'];
        $sql .= " WHERE `pid` = ?";

        $binds = $query['bind'];
        $binds[] = $data['pid'];

        // Save the patient row and the portal fix-up together, so a failed
        // fix-up can't leave a saved patient change that listeners never hear about.
        QueryUtils::inTransaction(function () use ($sql, $binds, $data): void {
            QueryUtils::sqlStatementThrowException($sql, $binds);
            $this->backfillPortalLoginUsername($data);
        });

        // Tell subscribers that a new patient has been updated
        $patientUpdatedEvent = new PatientUpdatedEvent($dataBeforeUpdate, $data);
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($patientUpdatedEvent, PatientUpdatedEvent::EVENT_HANDLE);

        return $data;
    }

    /**
     * If portal access is enabled, make sure the portal login username is
     * filled in. Runs inside databaseUpdate()'s transaction, so a failure
     * here rolls back the patient row too.
     *
     * @param array<mixed> $data the patient data being saved
     */
    protected function backfillPortalLoginUsername(array $data): void
    {
        if (($data['allow_patient_portal'] ?? '') !== 'YES') {
            return;
        }
        $portalSql = "SELECT portal_login_username, portal_username FROM patient_access_onsite WHERE pid = ?";
        $names = QueryUtils::querySingleRow($portalSql, [$data['pid']]);
        if ($names !== false && ($names['portal_login_username'] ?? '') === '') {
            $updateSql = "UPDATE patient_access_onsite SET portal_login_username = ? WHERE pid = ?";
            QueryUtils::sqlStatementThrowException($updateSql, [$names['portal_username'], $data['pid']]);
        }
    }

    /**
     * Updates an existing patient record.
     *
     * @param string $puuidString The patient uuid identifier in string format used for update.
     * @param array<mixed> $data The updated patient data fields
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function update(string $puuidString, array $data): ProcessingResult
    {
        $data["uuid"] = $puuidString;
        $processingResult = $this->patientValidator->validate($data, PatientValidator::DATABASE_UPDATE_CONTEXT);
        if (!$processingResult->isValid()) {
            return $processingResult;
        }

        // The validator has confirmed the uuid exists. Save by pid through
        // databaseUpdate(), the same path the demographics form uses, so every
        // patient update records updated_by, backfills the portal login
        // username and sends the same PatientUpdatedEvent payload.
        $pid = $this->getPidByUuid(UuidRegistry::uuidToBytes($puuidString));
        if ($pid === false) {
            $processingResult->addInternalError("error processing SQL Update");
            return $processingResult;
        }
        unset($data['uuid']);
        // Always the pid the uuid resolved to; a pid in the request body is ignored.
        $data['pid'] = $pid;

        $this->databaseUpdate($data);

        return $this->getOne($puuidString);
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    protected function createResultRecordFromDatabaseResult($record)
    {
        if (!empty($record['uuid'])) {
            $record['uuid'] = UuidRegistry::uuidToString($record['uuid']);
        }
        if (!empty($record['patient_history_uuid'])) {
            $record['patient_history_uuid'] = UuidRegistry::uuidToString($record['patient_history_uuid']);
        }

        if (!empty($record['provider_uuid'])) {
            $record['provider_uuid'] = UuidRegistry::uuidToString($record['provider_uuid']);
        }

        return $record;
    }


    /**
     * Returns a list of patients matching optional search criteria.
     * Search criteria is conveyed by array where key = field/column name, value = field value.
     * If no search criteria is provided, all records are returned.
     *
     * @param array<string, ISearchField|string> $search search array parameters
     * @param  $isAndCondition specifies if AND condition is used for multiple criteria. Defaults to true.
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @param $config - Search Query Config has sorting, pagination and other query configuration options for the request.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function getAll(array $search = [], $isAndCondition = true, $puuidBind = null, ?SearchQueryConfig $config = null)
    {
        $querySearch = [];
        if (!empty($search)) {
            if (isset($puuidBind)) {
                $querySearch['uuid'] = new TokenSearchField('uuid', $puuidBind);
            } elseif (isset($search['uuid'])) {
                $querySearch['uuid'] = new TokenSearchField('uuid', $search['uuid']);
            }
            $wildcardFields = ['fname', 'mname', 'lname', 'street', 'city', 'state','postal_code','title'
            , 'contact_address_line1', 'contact_address_city', 'contact_address_state','contact_address_postalcode'];
            foreach ($wildcardFields as $field) {
                if (isset($search[$field])) {
                    $querySearch[$field] = new StringSearchField($field, $search[$field], SearchModifier::CONTAINS, $isAndCondition);
                }
            }
            // for backwards compatibility, we will make sure we do exact matches on the keys using string comparisons if no object is used
            foreach ($search as $field => $key) {
                if (!isset($querySearch[$field]) && !($key instanceof ISearchField)) {
                    $querySearch[$field] = new StringSearchField($field, $search[$field], SearchModifier::EXACT, $isAndCondition);
                }
            }
        }
        return $this->search($querySearch, $isAndCondition, $config);
    }

    public function search(array $search, $isAndCondition = true, ?SearchQueryConfig $config = null): ProcessingResult
    {
        // we run two queries in this search.  The first query is to grab all of the uuids of the patients that match
        // the search.  Because we are joining several tables with a 1:m relationship on several tables (previous name,
        // patient history, address) we have to grab all of our patients uuids and then run our query AGAIN without any
        // search filters so that we can make sure to grab the ENTIRE patient record (all of their names, addresses, etc).
        $sqlSelectIds = "SELECT DISTINCT patient_data.uuid ";
        $sqlSelectIdsCount = "SELECT COUNT(DISTINCT patient_data.uuid) AS cnt ";
        $sqlSelectData = "SELECT
                    patient_data.*
                    ,patient_history_uuid
                    ,patient_history_type_key
                    ,patient_history_created_by
                    ,previous_name_first
                    ,previous_name_prefix
                    ,previous_name_first
                    ,previous_name_middle
                    ,previous_name_last
                    ,previous_name_suffix
                    ,previous_name_enddate
                    ,patient_additional_addresses.*
                    ,provider_uuid
        ";
        $sql = "
                FROM patient_data
                LEFT JOIN (
                    SELECT
                    pid AS patient_history_pid
                    ,history_type_key AS patient_history_type_key
                    ,created_by AS patient_history_created_by
                    ,previous_name_prefix
                    ,previous_name_first
                    ,previous_name_middle
                    ,previous_name_last
                    ,previous_name_suffix
                    ,previous_name_enddate
                    ,`date` AS previous_creation_date
                    ,uuid AS patient_history_uuid
                    FROM patient_history
                ) patient_history ON patient_data.pid = patient_history.patient_history_pid
                LEFT JOIN (
                    select
                        id AS provider_id
                        ,uuid AS provider_uuid
                    FROM users
                    WHERE
                        npi IS NOT NULL AND npi != ''
                ) provider ON patient_data.providerID = provider.provider_id
                LEFT JOIN (
                    SELECT
                        contact.id AS contact_address_contact_id
                        ,contact.foreign_id AS contact_address_patient_id
                        ,contact_address.`id` AS contact_address_id
                        ,contact_address.`priority` AS contact_address_priority
                        ,contact_address.`type` AS contact_address_type
                        ,contact_address.`use` AS contact_address_use
                        ,contact_address.`is_primary` AS contact_address_is_primary
                        ,contact_address.`created_date` AS contact_address_created_date
                        ,contact_address.`period_start` AS contact_address_period_start
                        ,contact_address.`period_end` AS contact_address_period_end
                        ,addresses.id AS contact_address_address_id
                        ,addresses.`line1` AS contact_address_line1
                        ,addresses.`line2` AS contact_address_line2
                        ,addresses.`city` AS contact_address_city
                        ,addresses.`district` AS contact_address_district
                        ,addresses.`state` AS contact_address_state
                        ,addresses.`zip` AS contact_address_postal_code
                        ,addresses.`country` AS contact_address_country
                    FROM contact
                    INNER JOIN contact_address ON contact.id = contact_address.contact_id
                    INNER JOIN addresses ON contact_address.address_id = addresses.id
                    WHERE `contact_address`.`status`='A' AND contact.foreign_table_name='patient_data'
                ) patient_additional_addresses ON patient_data.pid = patient_additional_addresses.contact_address_patient_id";
        $whereUuidClause = FhirSearchWhereClauseBuilder::build($search, $isAndCondition);

        if (!empty($config)) {
            $pagination = $config->getPagination();
            $orderBy = SearchConfigClauseBuilder::buildSortOrderClauseFromConfig(
                $config,
                self::ALLOWED_SORT_COLUMNS
            );
            // both queries below must put patients with equal sort values in the same order, or a page loses records
            $orderBy = ($orderBy === "" ? "ORDER BY " : $orderBy . ", ") . "patient_data.uuid";
            $offset = SearchConfigClauseBuilder::buildQueryPaginationClause($pagination);
        } else {
            $orderBy = "";
            $offset = "";
            $pagination = new QueryPagination();
        }

        // the links of an empty page need the page size too
        $emptyResult = new ProcessingResult();
        $emptyResult->setPagination($pagination);

        $sqlUUidsCount = $sqlSelectIdsCount . $sql . $whereUuidClause->getFragment() . " " . $orderBy;
        $uuidCount = QueryUtils::fetchSingleValue($sqlUUidsCount, 'cnt', $whereUuidClause->getBoundValues());
        if (empty($uuidCount) || intval($uuidCount) <= 0) {
            return $emptyResult;
        }
        $sqlUuids = $sqlSelectIds . $sql . $whereUuidClause->getFragment() . " " . $orderBy . " " . $offset;
        $uuidResults = QueryUtils::fetchTableColumn($sqlUuids, 'uuid', $whereUuidClause->getBoundValues());

        if (!empty($uuidResults)) {
            // now we are going to run through this again and grab all of our data w only the uuid search as our filter
            // this makes sure we grab the entire patient record and associated data
            $whereClause = " WHERE patient_data.uuid IN (" . implode(",", array_map(fn($uuid): string => "?", $uuidResults)) . ") " . $orderBy; // make sure we keep our sort order
            $statementResults = QueryUtils::sqlStatementThrowException($sqlSelectData . $sql . $whereClause, $uuidResults);
            $processingResult = $this->hydrateSearchResultsFromQueryResource($statementResults, $pagination);
            $processingResult->getPagination()->setTotalCount($uuidCount);
            return $processingResult;
        }

        return $emptyResult;
    }

    private function hydrateSearchResultsFromQueryResource($queryResource, ?QueryPagination $pagination = null): ProcessingResult
    {
        $processingResult = new ProcessingResult();
        if (!empty($pagination)) {
            $processingResult->setPagination($pagination);
        }
        $patientsByUuid = [];
        $alreadySeenPatientHistoryUuids = [];
        $alreadySeenContactAddressIds = [];
        $patientFields = array_combine($this->getFields(), $this->getFields());
        $previousNameColumns = ['previous_name_prefix', 'previous_name_first', 'previous_name_middle'
            , 'previous_name_last', 'previous_name_suffix', 'previous_name_enddate'];
        $previousNamesFields = array_combine($previousNameColumns, $previousNameColumns);
        $patientOrderedList = [];
        while ($row = sqlFetchArray($queryResource)) {
                $record = $this->createResultRecordFromDatabaseResult($row);
            $patientUuid = $record['uuid'];
            if (!isset($patientsByUuid[$patientUuid])) {
                $patient = array_intersect_key($record, $patientFields);
                // provider_uuid comes from the users join, not from patient_data, and FHIR needs it for Patient.generalPractitioner.
                // The join only matches providers with an NPI, as in EncounterService, because a FHIR Practitioner needs one.
                $patient['provider_uuid'] = $record['provider_uuid'] ?? null;
                $patient['suffix'] = $this->parseSuffixForPatientRecord($patient);
                $patient['previous_names'] = [];
                $patientOrderedList[] = $patientUuid;
            } else {
                $patient = $patientsByUuid[$patientUuid];
            }
            // we only want to populate our patient history records if we haven't seen this uuid before and we are working
            // with a name history record...
            if (
                !empty($record['patient_history_type_key'])
                && empty($alreadySeenPatientHistoryUuids[$record['patient_history_uuid']])
                && $record['patient_history_type_key'] == 'name_history'
            ) {
                $alreadySeenPatientHistoryUuids[$record['patient_history_uuid']] = $record['patient_history_uuid'];
                    $previousName = array_intersect_key($record, $previousNamesFields);
                    $previousName['formatted_name'] = $this->formatPreviousName($previousName);
                    $patient['previous_names'][] = $previousName;
            }
            if (empty($patient['addresses'])) {
                $patient['addresses'] = [$this->hydratedPatientInitialAddressInformation($patient)];
            }

            // now we are going to keep track of our address information
            // the joins repeat each address once per patient history row
            $contactAddressId = $record['contact_address_id'] ?? null;
            if (is_numeric($contactAddressId) && !isset($alreadySeenContactAddressIds[(int) $contactAddressId])) {
                $alreadySeenContactAddressIds[(int) $contactAddressId] = true;
                $patient['addresses'][] = $this->hydratePatientAdditionalAddressInformation($record);
            }

            // now let's grab our history
            $patientsByUuid[$patientUuid] = $patient;
        }
        foreach ($patientOrderedList as $uuid) {
            $patient = $patientsByUuid[$uuid];
            $processingResult->addData($patient);
        }
        return $processingResult;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function hydratePatientAdditionalAddressInformation(array &$record): array
    {
        return [
            'id' => $record['contact_address_address_id'] ?? null
            ,'contact_id' => $record['contact_address_contact_id'] ?? null
            ,'contact_address_id' => $record['contact_address_id'] ?? null
            ,'period_start' => $record['contact_address_period_start'] ?? date("Y-m-d 00:00:00")
            ,'period_end' => $record['contact_address_period_end'] ?? null
            ,'type' => $record['contact_address_type'] ?? ContactAddress::DEFAULT_TYPE
            ,'use' => $record['contact_address_use'] ?? ContactAddress::DEFAULT_USE
            ,'priority' => $record['contact_address_priority'] ?? 0
            ,'line1' => $record['contact_address_line1'] ?? ''
            ,'line2' => $record['contact_address_line2'] ?? ''
            ,'city' => $record['contact_address_city'] ?? ''
            ,'district' => $record['contact_address_district'] ?? ''
            ,'state' => $record['contact_address_state'] ?? ''
            ,'postal_code' => $record['contact_address_postal_code'] ?? ''
            ,'country_code' => $record['contact_address_country'] ?? ''
        ];
    }

    private function hydratedPatientInitialAddressInformation(&$patient): array
    {
        // we need to setup our initial address from the patient records if we have one
        $address = [
            'id' => null
            ,'contact_id' => null
            ,'contact_address_id' => null
            ,'period_start' => $patient['date'] // we go off the patient date as for when the address was here as we don't have any other good date to go off of.
            ,'period_end' => null
            ,'type' => ContactAddress::DEFAULT_TYPE
            ,'use' => ContactAddress::DEFAULT_USE
            ,'priority' => 0
            ,'line1' => $patient['street'] ?? ''
            ,'line2' => $patient['street_line_2'] ?? ''
            ,'city' => $patient['city'] ?? ''
            ,'district' => $patient['county'] ?? ''
            ,'state' => $patient['state'] ?? ''
            ,'postal_code' => $patient['postal_code'] ?? ''
            ,'country_code' => $patient['country_code'] ?? ''
        ];
        return $address;
    }

    /**
     * Returns a single patient record by patient id.
     *
     * @param $puuidString - The patient uuid identifier in string format.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function getOne($puuidString)
    {
        $processingResult = new ProcessingResult();

        $isValid = $this->patientValidator->isExistingUuid($puuidString);

        if (!$isValid) {
            $validationMessages = [
                'uuid' => ["invalid or nonexisting value" => " value " . $puuidString]
            ];
            $processingResult->setValidationMessages($validationMessages);
            return $processingResult;
        }

        return $this->search(['uuid' => new TokenSearchField('uuid', [$puuidString], true)]);
    }

    /**
     * Given a pid, find the patient record
     *
     * @param int $pid
     * @return PatientDataRow
     */
    public function findByPid($pid)
    {
        $table = PatientService::TABLE_NAME;
        /** @var PatientDataRow $patientRow */
        $patientRow = self::selectHelper("SELECT * FROM `$table`", [
            'where' => 'WHERE pid = ?',
            'limit' => 1,
            'data' => [$pid]
        ]);

        return $patientRow;
    }

    /**
     * The patient's public ID, the chart number staff see, or null when no
     * patient has this pid.
     */
    public function getPubpid(int $pid): ?string
    {
        $pubpid = QueryUtils::fetchSingleValue('SELECT pubpid FROM patient_data WHERE pid = ? LIMIT 1', 'pubpid', [$pid]);
        return is_string($pubpid) ? $pubpid : null;
    }

    public function hasPictureForPid(mixed $pid): bool
    {
        if (!is_numeric($pid)) {
            return false;
        }
        return $this->getPatientPictureDocumentId((string) $pid) !== null;
    }

    public function getPatientPictureDocumentId(string $pid): ?int
    {
        $sql = "SELECT doc.id AS id
                 FROM documents doc
                 JOIN categories_to_documents cate_to_doc
                   ON doc.id = cate_to_doc.document_id
                 JOIN categories cate
                   ON cate.id = cate_to_doc.category_id
                WHERE cate.name LIKE ? and doc.foreign_id = ?";

        $result = sqlQuery($sql, [OEGlobalsBag::getInstance()->getString('patient_photo_category_name'), $pid]);

        if (!is_array($result) || !array_key_exists('id', $result)) {
            return null;
        }

        $id = $result['id'];
        if (!is_numeric($id)) {
            return null;
        }

        return (int) $id;
    }

    /**
     * Annotate each event with a `patient_has_picture` bool using one
     * batched query. The event's patient id is read from `$pidKey`.
     *
     * @param  array<int|string, array<string, mixed>> $events
     * @return array<int|string, array<string, mixed>>
     */
    public static function annotateEventsWithPatientHasPicture(array $events, string $pidKey = 'pid'): array
    {
        $pids = [];
        foreach ($events as $event) {
            $pid = $event[$pidKey] ?? null;
            if (is_numeric($pid) && (int) $pid > 0) {
                $pids[(int) $pid] = (int) $pid;
            }
        }
        $withPhoto = $pids === []
            ? []
            : array_flip((new self())->getPatientsWithPictures(array_values($pids)));
        foreach ($events as $index => $event) {
            $pid = $event[$pidKey] ?? null;
            $events[$index]['patient_has_picture'] = is_numeric($pid) && isset($withPhoto[(int) $pid]);
        }
        return $events;
    }

    /**
     * @param  list<int> $pids
     * @return list<int> subset of $pids that have a photo document
     */
    public function getPatientsWithPictures(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($pids), '?'));
        $sql = "SELECT DISTINCT doc.foreign_id AS pid
                 FROM documents doc
                 JOIN categories_to_documents cate_to_doc
                   ON doc.id = cate_to_doc.document_id
                 JOIN categories cate
                   ON cate.id = cate_to_doc.category_id
                WHERE cate.name LIKE ? AND doc.foreign_id IN ($placeholders)";

        $params = array_merge(
            [OEGlobalsBag::getInstance()->getString('patient_photo_category_name')],
            $pids,
        );

        $rows = QueryUtils::fetchRecords($sql, $params);
        $result = [];
        foreach ($rows as $row) {
            $pid = $row['pid'] ?? null;
            if (is_numeric($pid)) {
                $result[] = (int) $pid;
            }
        }
        return $result;
    }

    /**
     * Fetch UUID for the patient id
     *
     * @param string $pid ID of Patient
     * @return false|string false if nothing found otherwise return UUID (in binary form)
     */
    public function getUuid(string $pid): false|string
    {
        return self::getUuidById($pid, self::TABLE_NAME, 'pid');
    }

    public function getPidByUuid($uuid)
    {
        return self::getIdByUuid($uuid, self::TABLE_NAME, 'pid');
    }

    public function formatPreviousName($item): string
    {
        return PatientNameHistoryService::formatPreviousName($item);
    }

    /**
     * Returns a string to be used to display a patient's age
     *
     * @param string $dobYMD
     * @param ?string $asOfYMD
     * @return string suitable for displaying patient's age based on preferences
     */
    public function getPatientAgeDisplay($dobYMD, $asOfYMD = null): string
    {
        if (OEGlobalsBag::getInstance()->get('age_display_format') == '1') {
            $ageYMD = $this->getPatientAgeYMD($dobYMD, $asOfYMD);
            if (OEGlobalsBag::getInstance()->has('age_display_limit') && $ageYMD['age'] <= OEGlobalsBag::getInstance()->getInt('age_display_limit')) {
                return self::ageText($ageYMD['ageinYMD']);
            }

            return self::ageText($this->getPatientAge($dobYMD, $asOfYMD));
        }

        return self::ageText($this->getPatientAge($dobYMD, $asOfYMD));
    }

    /**
     * getPatientAge() returns whole years as an int; display callers need text.
     */
    private static function ageText(mixed $age): string
    {
        if (is_int($age)) {
            return (string) $age;
        }
        return is_string($age) ? $age : '';
    }

    // Returns Age
    //   in months if < 2 years old
    //   in years  if > 2 years old
    // given YYYYMMDD from MySQL DATE_FORMAT(DOB,'%Y%m%d')
    // (optional) nowYMD is a date in YYYYMMDD format
    public function getPatientAge($dobYMD, $nowYMD = null)
    {
        if (empty($dobYMD)) {
            return '';
        }
        // strip any dashes from the DOB
        $dobYMD = preg_replace("/-/", "", (string) $dobYMD);
        $dobDay = substr((string) $dobYMD, 6, 2);
        $dobMonth = substr((string) $dobYMD, 4, 2);
        $dobYear = (int) substr((string) $dobYMD, 0, 4);

        // set the 'now' date values
        if ($nowYMD == null) {
            $nowDay = date("d");
            $nowMonth = date("m");
            $nowYear = date("Y");
        } else {
            $nowDay = substr((string) $nowYMD, 6, 2);
            $nowMonth = substr((string) $nowYMD, 4, 2);
            $nowYear = substr((string) $nowYMD, 0, 4);
        }

        $dayDiff = $nowDay - $dobDay;
        $monthDiff = $nowMonth - $dobMonth;
        $yearDiff = $nowYear - $dobYear;

        $ageInMonths = (($nowYear * 12) + $nowMonth) - (($dobYear * 12) + $dobMonth);

        // We want the age in FULL months, so if the current date is less than the numerical day of birth, subtract a month
        if ($dayDiff < 0) {
            $ageInMonths -= 1;
        }

        if ($ageInMonths > 24) {
            $age = $yearDiff;
            if (($monthDiff == 0) && ($dayDiff < 0)) {
                $age -= 1;
            } elseif ($monthDiff < 0) {
                $age -= 1;
            }
        } else {
            $age = "$ageInMonths " . xl('month');
        }

        return $age;
    }


    /**
     * @return array containing
     *      age - decimal age in years
     *      age_in_months - decimal age in months
     *      ageinYMD - formatted string #y #m #d
     */
    public function getPatientAgeYMD(string $dob, ?string $date = null): array
    {
        if ($date === null) {
            $daynow = date("d");
            $monthnow = date("m");
            $yearnow = date("Y");
            $datenow = $yearnow . $monthnow . $daynow;
        } else {
            $datenow = str_replace('-', '', $date);
            $yearnow = substr($datenow, 0, 4);
            $monthnow = substr($datenow, 4, 2);
            $daynow = substr($datenow, 6, 2);
            $datenow = $yearnow . $monthnow . $daynow;
        }

        $dob = str_replace('-', '', $dob);
        $dobyear = substr($dob, 0, 4);
        $dobmonth = substr($dob, 4, 2);
        $dobday = substr($dob, 6, 2);
        $dob = $dobyear . $dobmonth . $dobday;

        // nd = number of days in the month before the as-of month
        $nd = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $yearnow, $monthnow)))->modify('-1 day')->format('j');

        $dobDayOfMonth = (int) $dobday;
        $dayOfMonthNow = (int) $daynow;
        $bdthisyear = $yearnow . $dobmonth . $dobday; // Date current year's birthday falls on
        if ($datenow < $bdthisyear) { // if patient hasn't had birthday yet this year
            $age_year = $yearnow - $dobyear - 1;
            if ($daynow < $dobday) {
                $months_since_birthday = 12 - $dobmonth + $monthnow - 1;
                // A birthday past the end of the previous month counts from that month's last day.
                $days_since_dobday = $nd - min($dobDayOfMonth, $nd) + $dayOfMonthNow;
            } else {
                $months_since_birthday = 12 - $dobmonth + $monthnow;
                $days_since_dobday = $daynow - $dobday;
            }
        } else // if patient has had birthday this calendar year
        {
            $age_year = (int) $yearnow - (int) $dobyear;
            if ($daynow < $dobday) {
                $months_since_birthday = $monthnow - $dobmonth - 1;
                $days_since_dobday = $nd - min($dobDayOfMonth, $nd) + $dayOfMonthNow;
            } else {
                $months_since_birthday = $monthnow - $dobmonth;
                $days_since_dobday = $daynow - $dobday;
            }
        }

        $day_as_month_decimal = $days_since_dobday / 30;
        $months_since_birthday_float = $months_since_birthday + $day_as_month_decimal;
        $month_as_year_decimal = $months_since_birthday_float / 12;
        $age_float = $age_year + $month_as_year_decimal;

        $age_in_months = $age_year * 12 + $months_since_birthday_float;
        $age_in_months = round($age_in_months, 2);  // round the months to xx.xx 2 floating points
        $age = round($age_float, 2);

        // round the years to 2 floating points
        $ageinYMD = $age_year . "y " . $months_since_birthday . "m " . $days_since_dobday . "d";
        return ['age' => $age, 'age_in_months' => $age_in_months, 'ageinYMD' => $ageinYMD];
    }

    public function getProviderIDsForPatientPids(array $patientPids): array
    {
        // get integer only filtered pids for sql safety
        $pids = array_map(intval(...), $patientPids);
        $pids = array_filter($pids, fn($pid): bool => $pid > 0);

        $sql = "SELECT pid,providerID FROM patient_data WHERE pid IN (" . implode(",", $pids) . ") "
        . " AND providerID IS NOT NULL AND providerID != 0 ORDER BY pid";
        $providerIds = QueryUtils::fetchRecords($sql, []);
        $mappedPids = [];
        foreach ($providerIds as $record) {
            $mappedPids[$record['pid']] = $record['providerID'];
        }
        return $mappedPids;
    }

    public function getProviderIDsForPatientUuids(array $patientUuids): array
    {
        // get integer only filtered pids for sql safety
        $bindString = rtrim(str_repeat("?,", count($patientUuids) - 1)) . "?";
        $patientUuids = array_map(UuidRegistry::uuidToBytes(...), $patientUuids);

        $sql = "SELECT uuid,providerID FROM patient_data WHERE uuid IN (" . $bindString . ") "
            . " AND providerID IS NOT NULL AND providerID != 0 ORDER BY uuid";
        $providerIds = QueryUtils::fetchRecords($sql, $patientUuids);
        $mappedUuids = [];
        foreach ($providerIds as $record) {
            $uuid = UuidRegistry::uuidToString($record['uuid']);
            $mappedUuids[$uuid] = $record['providerID'];
        }
        return $mappedUuids;
    }

    /**
     * @param array<string, mixed> $patientRecord
     */
    private function parseSuffixForPatientRecord(array $patientRecord)
    {
        // if we have a suffix populated (that wasn't entered into last name) let's use that.
        if (!empty($patientRecord['suffix'])) {
            return $patientRecord['suffix'];
        }
        // parse suffix from last name. saves messing with LBF
        $suffixes = $this->getPatientSuffixKeys();
        $suffix = null;
        foreach ($suffixes as $s) {
            if (stripos((string) $patientRecord['lname'], (string) $s) !== false) {
                $suffix = $s;
                $result['lname'] = trim(str_replace($s, '', $patientRecord['lname']));
                break;
            }
        }
        return $suffix;
    }

    private function getPatientSuffixKeys()
    {
        $this->patientSuffixKeys ??= [xl('Jr.'), ' ' . xl('Jr'), xl('Sr.'), ' ' . xl('Sr'), xl('II{{patient suffix}}'), xl('III{{patient suffix}}'), xl('IV{{patient suffix}}')];
        return $this->patientSuffixKeys;
    }

    /**
     * Add the provided patient to the list of recent patients.
     *
     * If the patient already exists in the list, the old row gets dropped and
     * the patient is added to the front of the array to provide a first in,
     * first out list.
     */
    public function touchRecentPatientList(array $patient): void
    {
        $user = new UserService();
        $curUser = $user->getCurrentlyLoggedInUser();

        $query = "SELECT patients FROM recent_patients WHERE user_id = ?";
        $row = sqlQuery($query, [$curUser['id']]);
        $rp = ($row) ? unserialize($row['patients'], ['allowed_classes' => false]) : [];

        // In case we are returning to an already recently viewed patient, drop them from the current position
        foreach ($rp as $k => $p) {
            if ($p['pid'] == $patient['pid']) {
                unset($rp[$k]);
            }
        }

        // Get the columns we are storing
        $query = "SELECT option_id FROM list_options WHERE list_id = 'recent_patient_columns' and activity = '1'";
        $res = sqlStatement($query);
        $cols = ['pid'];

        // Trim down the incoming patient array to just the whitelisted columns
        foreach ($patient as $k => $v) {
            if (!in_array($k, $cols, true)) {
                unset($patient[$k]);
            }
        }

        // Push the new patient to the front of the FIFO list
        array_unshift($rp, $patient);
        // Cap out at max count as set in globals
        $rp = array_slice($rp, 0, OEGlobalsBag::getInstance()->getInt('recent_patient_count'));
        $_rp = serialize($rp);

        $sql = "INSERT INTO recent_patients (user_id, patients) VALUES (?, ?) ON DUPLICATE KEY UPDATE patients=?";
        $res = sqlStatement($sql, [$curUser['id'], $_rp, $_rp]);
    }

    /**
     * Names of the patient_data columns typed date or datetime.
     *
     * @return array{date: list<string>, datetime: list<string>}
     */
    public function getDateColumns(): array
    {
        // Alias the columns: MySQL 8 returns information_schema names in
        // uppercase (COLUMN_NAME, DATA_TYPE) unless the query names them.
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    column_name AS column_name,
                    data_type AS data_type
                FROM information_schema.columns
                WHERE
                    table_schema = DATABASE()
                    AND table_name = 'patient_data'
                    AND data_type IN ('date', 'datetime')
                SQL
        );
        $columns = ['date' => [], 'datetime' => []];
        foreach ($rows as $row) {
            $name = $row['column_name'];
            if (!is_string($name)) {
                continue;
            }
            match ($row['data_type']) {
                'date' => $columns['date'][] = $name,
                'datetime' => $columns['datetime'][] = $name,
                default => null,
            };
        }
        return $columns;
    }

    /**
     * Get an array of recent patients based for a given user
     *
     * Control the columns returned by modifying the
     * Recent Patient Column List. Set the maximum number of patients to be
     * store by setting the global variable recent_patient_count in
     * Admin > Config > Appearance.
     *
     * @param int $user_id The id of a given user, defaults to the currently logged in user
     */
    public function getRecentPatientList(int $user_id = 0): array
    {
        $user = new UserService();
        $currUser = ($user_id > 0) ? ['id' => $user_id] : $user->getCurrentlyLoggedInUser();
        $sql = "SELECT patients FROM recent_patients WHERE user_id = ?";
        $res = sqlQuery($sql, [$currUser['id']]);
        // We only want the pid value so we can fetch the data from patient_data...
        $pids = [];
        foreach (($res) ? unserialize($res['patients'], ['allowed_classes' => false]) : [] as $v) {
            $pids[]['pid'] = $v['pid'];
        }
        return($pids);
    }
}
