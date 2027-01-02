<?php

/**
 * UuidRegistry class
 *
 *    Generic support for UUID creation and use. Goal is to support:
 *     1. uuid for fhir resources
 *     2. uuid for future offsite support (using Timestamp-first COMB Codec for uuid,
 *        so can use for primary keys)
 *     3. uuid for couchdb docid
 *     4. other future use cases.
 *    The construct accepts an associative array in order to allow easy addition of
 *    fields and new sql columns in the uuid_registry table.
 *
 *    When add support for a new table uuid, need to add it to the populateAllMissingUuids function.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Gerhard Brink <gjdbrink@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Gerhard Brink <gjdbrink@gmail.com>
 * @copyright Copyright (c) 2020 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Uuid;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Uuid\UuidMapping;
use Ramsey\Uuid\Codec\TimestampFirstCombCodec;
use Ramsey\Uuid\Generator\CombGenerator;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidFactory;

class UuidRegistry
{
    const UUID_MAX_BATCH_COUNT = 1000;
    const UUID_TABLE_DEFINITIONS = [

        'care_teams' => ['table_name' => 'care_teams'],
        'ccda' => ['table_name' => 'ccda'],
        'documents' => ['table_name' => 'documents'],
        'drugs' => ['table_name' => 'drugs', 'table_id' => 'drug_id'],
        'drug_sales' => ['table_name' => 'drug_sales', 'table_id' => 'sale_id'],
        'employer_data' => ['table_name' => 'employer_data'],
        'facility' => ['table_name' => 'facility'],
        'facility_user_ids' => ['table_name' => 'facility_user_ids', 'table_vertical' => ['uid', 'facility_id']],
        'form_clinical_notes' => ['table_name' => 'form_clinical_notes'],
        'form_encounter' => ['table_name' => 'form_encounter'],
        'form_vitals' => ['table_name' => 'form_vitals'],
        'form_vitals_calculation' => ['table_name' => 'form_vitals_calculation'],
        'form_observation' => ['table_name' => 'form_observation'],
        'history_data' => ['table_name' => 'history_data'],
        'issue_encounter' => ['table_name' => 'issue_encounter'],
        'immunizations' => ['table_name' => 'immunizations'],
        'insurance_companies' => ['table_name' => 'insurance_companies'],
        'insurance_data' => ['table_name' => 'insurance_data'],
        'lists' => ['table_name' => 'lists'],
        'openemr_postcalendar_events' => ['table_name' => 'openemr_postcalendar_events', 'table_id' => 'pc_eid'],
        'patient_care_experience_preferences' => ['table_name' => 'patient_care_experience_preferences'],
        'patient_data' => ['table_name' => 'patient_data'],
        'patient_flag' => ['table_name' => 'patient_flag'],
        'patient_flag_definition' => ['table_name' => 'patient_flag_definition'],
        'patient_history' => ['table_name' => 'patient_history'],
        'patient_treatment_intervention_preferences' => ['table_name' => 'patient_treatment_intervention_preferences'],
        'person' => ['table_name' => 'person'],
        'prescriptions' => ['table_name' => 'prescriptions'],
        'procedure_order' => ['table_name' => 'procedure_order', 'table_id' => 'procedure_order_id'],
        'procedure_providers' => ['table_name' => 'procedure_providers', 'table_id' => 'ppid'],
        'procedure_report' => ['table_name' => 'procedure_report', 'table_id' => 'procedure_report_id'],
        'procedure_result' => ['table_name' => 'procedure_result', 'table_id' => 'procedure_result_id'],
        'procedure_specimen' => ['table_name' => 'procedure_specimen', 'table_id' => 'procedure_specimen_id'],
        'questionnaire_repository' => ['table_name' => 'questionnaire_repository'],
        'questionnaire_response' => ['table_name' => 'questionnaire_response'],
        'form_history_sdoh' => ['table_name' => 'form_history_sdoh'],
        'task' => ['table_name' => 'task'],
        'transactions' => ['table_name' => 'transactions'],
        'users' => ['table_name' => 'users']
    ];
    // Maximum tries to create a unique uuid before failing (this should never happen)
    const MAX_TRIES = 100;

    /**
     * Maximum number of records to process in a single transaction when populating missing UUIDs
     */
    const UUID_TRANSACTION_MAX_RECORDS = 10000;

    private readonly string $table_name; // table to check if uuid has already been used in
    private readonly string $table_id;   // the label of the column in above table that is used for id (defaults to 'id')
    private $table_vertical;  // false or array. if table is vertical, will store the critical columns (uuid set for matching columns)
    private $disable_tracker; // disable check and storage of uuid in the main uuid_registry table
    private $couchdb;         // blank or string (documents or ccda label for now, which represents the tables that hold the doc ids).
    private $document_drive;  // set to true if this is for labeling a document saved to drive
    private $mapped;          // set to true if this was mapped in uuid_mapping table

    public function __construct($associations = [])
    {
        $tableName = $associations['table_name'] ?? '';
        $this->table_name = is_string($tableName) ? $tableName : '';
        $tableId = $associations['table_id'] ?? 'id';
        $this->table_id = $this->table_name !== '' && is_string($tableId) ? $tableId : '';
        $this->table_vertical = $associations['table_vertical'] ?? false;
        $this->disable_tracker = $associations['disable_tracker'] ?? false;
        $this->couchdb = $associations['couchdb'] ?? '';
        $this->document_drive = !empty($associations['document_drive']) && $associations['document_drive'] === true ? 1 : 0;
        $this->mapped = !empty($associations['mapped']) && $associations['mapped'] === true ? 1 : 0;
    }

    /**
     * @return string
     */
    public function createUuid()
    {
        // Create uuid using the Timestamp-first COMB Codec, so can use for primary keys
        //  (since first part is timestamp, it is naturally ordered; the rest is from uuid4, so is random)
        //  reference:
        //    https://uuid.ramsey.dev/en/latest/customize/timestamp-first-comb-codec.html#customize-timestamp-first-comb-codec
        $uuid = $this->getUnusedUuidBatch(1)[0];

        // Insert the uuid into uuid_registry (unless $this->disable_tracker is set to true)
        if (!$this->disable_tracker) {
            $this->insertUuidsIntoRegistry([$uuid]);
        }

        // Return the uuid
        return $uuid;
    }

    // Generic function to update all missing uuids (to be primarily used in service that is run intermittently in addition to upgrade/patch mechanism)
    // When add support for a new table uuid, need to add it here
    //  Will log by default
    //  Will return log or false
    public static function populateAllMissingUuids($log = true)
    {
        $logEntryComment = '';

        // Update for tables (alphabetically ordered):
        $tables = self::UUID_TABLE_DEFINITIONS;
        foreach ($tables as $table_name => $uuidProperties) {
            self::appendPopulateLog($table_name, (new UuidRegistry($uuidProperties))->createMissingUuids(), $logEntryComment);
        }

        // Update for mapped uuids
        $mappedCounter = UuidMapping::createAllMissingResourceUuids();
        if (!empty($mappedCounter)) {
            self::appendPopulateLog('uuid_mapping', $mappedCounter, $logEntryComment);
        }

        // To rectify a bug where mapped uuids were created but nothing in the UUID register for vital observations we
        // will populate the UUIDRegistry
        $mappedRegistryUuidCounter = self::createMissingMappedUuids();
        self::appendPopulateLog('uuid_registry', $mappedRegistryUuidCounter, $logEntryComment);

        if (!empty($logEntryComment)) {
            $logEntryComment = rtrim((string) $logEntryComment, ', ');
        }

        // log it
        if ($log && !empty($logEntryComment)) {
            EventAuditLogger::getInstance()->newEvent('uuid', '', '', 1, 'Automatic uuid service creation: ' . $logEntryComment);
        }

        // return it
        if (!empty($logEntryComment)) {
            return $logEntryComment;
        }

        return false;
    }

    /**
     * Creates registry entries for missing uuids in uuid_mapping that are not in uuid_registry.  Returns the count of
     * the records that were created.
     *
     * @return int
     */
    private static function createMissingMappedUuids()
    {
        $createdRows = 0;
        $sql = "INSERT INTO `uuid_registry`(`uuid`,`table_name`,`table_id`,`mapped`) "
            . " SELECT `uuid_mapping`.`uuid`,'uuid_mapping','id',1 FROM `uuid_mapping` LEFT JOIN `uuid_registry` registry2 ON `uuid_mapping`.`uuid` = registry2.uuid WHERE registry2.uuid IS NULL";
        $result = sqlStatementNoLog($sql, []);
        if ($result !== false) {
            $createdRows = QueryUtils::affectedRows();
        }
        return $createdRows;
    }

    /**
     * Returns the uuid registry record for a given uuid.
     *
     * @param string|binary $uuid The uuid to search
     * @param bool $is_binary Whether the passed in uuid is a string or binary
     */
    public static function getRegistryRecordForUuid($uuid, $is_binary = false): array
    {
        $sql = "select * from `uuid_registry` WHERE uuid = ?";
        $uuid_as_binary = $is_binary ? $uuid : UuidRegistry::uuidToBytes($uuid);
        $result = QueryUtils::fetchRecords($sql, [$uuid_as_binary]);
        if (!empty($result)) {
            return $result[0];
        }
        return $result;
    }

    /**
     * Given a table name it returns the UuidRegistry object for that table name
     *
     * @param string $table_name The name of the table that has a uuid column
     */
    public static function getRegistryForTable($table_name): UuidRegistry
    {
        $tableDefinition = self::getUuidTableDefinitionForTable($table_name);
        if (empty($tableDefinition)) {
            throw new \InvalidArgumentException("Table name does not exist in uuid registry");
        }
        return new UuidRegistry($tableDefinition);
    }

    /**
     * Given the name of a table that is supported in the uuid registry, return its uuid registry definition.  If there
     * is no definition an empty array is returned
     *
     * @param $table_name string The name of the table
     * @return array The definition definition or empty array
     */
    public static function getUuidTableDefinitionForTable($table_name)
    {
        return self::UUID_TABLE_DEFINITIONS[$table_name] ?? [];
    }

    /**
     * Given an array of table names populate all of the missing uuids for that array of uuid tables.
     *
     * @param $table_names string array of table names found in the UuidRegistry::UUID_TABLE_DEFINITIONS table constant.
     */
    public static function createMissingUuidsForTables(array $table_names)
    {
        foreach ($table_names as $table) {
            self::getRegistryForTable($table)->createMissingUuids();
        }
    }

    /**
     * Populate the UUID for a single row when missing, keyed by the caller's
     * id column. Intended for code paths (authentication, authorization) that
     * need to ensure the current principal has a UUID without letting an
     * authenticated request trigger a whole-table backfill across every row
     * missing a UUID. Prefer this over createMissingUuidsForTables() whenever
     * the caller already knows which row it cares about.
     *
     * Generates a candidate UUID without inserting into uuid_registry, runs
     * a guarded UPDATE against NULL / empty / all-zero byte UUID values on
     * the target row, and only then records the UUID in uuid_registry when
     * the UPDATE actually wrote a row. This keeps the call idempotent and
     * avoids leaking orphaned uuid_registry entries when the row already
     * has a UUID or does not exist.
     *
     * The all-zero byte comparison is bound as a parameter rather than
     * embedded as a backslash-escaped SQL literal so the predicate works
     * regardless of the connection's NO_BACKSLASH_ESCAPES mode.
     *
     * @param string     $tableName table registered in UUID_TABLE_DEFINITIONS
     * @param string     $idColumn  column to match in the WHERE clause
     * @param int|string $idValue   id value to match
     * @throws \InvalidArgumentException if the table is unknown or the id column is not a valid identifier
     */
    public static function createMissingUuidForRow(string $tableName, string $idColumn, int|string $idValue): void
    {
        if (!isset(self::UUID_TABLE_DEFINITIONS[$tableName])) {
            throw new \InvalidArgumentException(
                "UuidRegistry::createMissingUuidForRow: unknown table '" . $tableName . "'"
            );
        }
        if (! \Composer\Pcre\Preg::isMatch('/^[A-Za-z_][A-Za-z0-9_]*$/', $idColumn)) {
            throw new \InvalidArgumentException(
                "UuidRegistry::createMissingUuidForRow: invalid id column '" . $idColumn . "'"
            );
        }
        $registry = new self(['table_name' => $tableName]);
        $uuidBytes = $registry->getUnusedUuidBatch(1)[0];
        $nilUuid = str_repeat("\0", 16);
        QueryUtils::sqlStatementThrowException(
            "UPDATE `" . $tableName . "` SET `uuid` = ? "
            . "WHERE `" . $idColumn . "` = ? "
            . "AND (`uuid` IS NULL OR `uuid` = '' OR `uuid` = ?)",
            [$uuidBytes, $idValue, $nilUuid]
        );
        if (QueryUtils::affectedRows() === 1) {
            $registry->insertUuidsIntoRegistry([$uuidBytes]);
        }
    }

    /**
     * Ensure a row has a UUID (creating one if missing) and return the row.
     * Used by authentication flows for both staff (users) and patient (patient_data)
     * where the row may not yet have a UUID. Reads back using $idColumn/$idValue,
     * never by username (patient_data has no username column).
     *
     * @param string     $tableName  table registered in UUID_TABLE_DEFINITIONS
     * @param string     $idColumn   column to match in the WHERE clause
     * @param int|string $idValue    id value to match
     * @return array<string, mixed>|null the row with uuid populated, or null if no row exists
     */
    public static function ensureUuidAndGetRow(string $tableName, string $idColumn, int|string $idValue): ?array
    {
        if (!isset(self::UUID_TABLE_DEFINITIONS[$tableName])) {
            throw new \InvalidArgumentException(
                "UuidRegistry::ensureUuidAndGetRow: unknown table '" . $tableName . "'"
            );
        }
        if (! \Composer\Pcre\Preg::isMatch('/^[A-Za-z_][A-Za-z0-9_]*$/', $idColumn)) {
            throw new \InvalidArgumentException(
                "UuidRegistry::ensureUuidAndGetRow: invalid id column '" . $idColumn . "'"
            );
        }
        $row = QueryUtils::querySingleRow(
            'SELECT * FROM ' . QueryUtils::escapeTableName($tableName) . ' WHERE BINARY `' . $idColumn . '` = ?',
            [$idValue],
            false
        );
        if (is_array($row) && ($row['uuid'] === null || $row['uuid'] === '' || $row['uuid'] === str_repeat("\0", 16))) {
            self::createMissingUuidForRow($tableName, $idColumn, $idValue);
            $row = QueryUtils::querySingleRow(
                'SELECT * FROM ' . QueryUtils::escapeTableName($tableName) . ' WHERE BINARY `' . $idColumn . '` = ?',
                [$idValue],
                false
            );
        }
        if (!is_array($row)) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $row;
    }


    // Helper function for above populateAllMissingUuids function
    private static function appendPopulateLog(string $table, $count, &$logEntry): void
    {
        if ($count > 0) {
            $logEntry .= 'added ' . $count . ' uuids to ' . $table . ', ';
        }
    }

    protected function createMissingUuids(): int
    {
        try {
            QueryUtils::startTransaction();
            $counter = 0;

            // we split the loop so we aren't doing a condition inside each one.
            if ($this->table_vertical) {
                do {
                    $count = $this->createMissingUuidsForVerticalTable();
                    $counter += $count;
                } while ($count > 0);
                do {
                    $count = $this->completePartialMissingUuidsForVerticalTable();
                    $counter += $count;
                } while ($count > 0);
            } else {
                $sinceCommit = 0;
                do {
                    $count = $this->createMissingUuidsForTableWithId();
                    $counter += $count;
                    $sinceCommit += $count;
                    // Commit every 10k rows written to not have a massive transaction. A pass can write
                    // fewer than a full batch, so the total needn't land on a multiple of 10k.
                    if ($sinceCommit >= self::UUID_TRANSACTION_MAX_RECORDS) {
                        QueryUtils::commitTransaction();
                        QueryUtils::startTransaction();
                        $sinceCommit = 0;
                    }
                } while ($count > 0);
            }
            QueryUtils::commitTransaction();
            return $counter;
        } catch (\Throwable $exception) {
            QueryUtils::rollbackTransaction();
            throw $exception;
        }
    }

    /**
     * Converts a UUID byte value to a string representation
     *
     * @return string the UUID string value
     */
    public static function uuidToString($uuidBytes): string
    {
        return Uuid::fromBytes($uuidBytes)->toString();
    }

    /**
     * Converts a UUID string to a bytes representation
     *
     * @return string the UUID bytes value
     */
    public static function uuidToBytes($uuidString): string
    {
        return Uuid::fromString($uuidString)->getBytes();
    }

    /**
     * Registers a uuid that was issued before its record existed, for this registry's table.
     *
     * The patient review queue gives a patient app the id of a write it holds; approving the
     * write creates the record under that id. createUuid() picks its own, so this takes the
     * issued one instead, after the same uniqueness checks.
     *
     * @param string $uuidBytes the 16-byte uuid
     * @throws \RuntimeException when the uuid is already registered or used in the table
     */
    public function registerIssuedUuid(string $uuidBytes): void
    {
        if (strlen($uuidBytes) !== 16) {
            throw new \InvalidArgumentException('A uuid is 16 bytes');
        }
        $table = $this->table_name;
        if ($table === '') {
            throw new \LogicException('An issued uuid is registered for a table');
        }
        $used = QueryUtils::fetchRecordsNoLog('SELECT `uuid` FROM `uuid_registry` WHERE `uuid` = ?', [$uuidBytes]) !== []
            || QueryUtils::fetchRecordsNoLog(
                'SELECT `uuid` FROM ' . QueryUtils::escapeTableName($table) . ' WHERE `uuid` = ?',
                [$uuidBytes]
            ) !== [];
        if ($used) {
            throw new \RuntimeException('The issued uuid is already in use');
        }
        if (!$this->disable_tracker) {
            $this->insertUuidsIntoRegistry([$uuidBytes]);
        }
    }

    /**
     * Check if UUID String is Valid
     *
     * @return bool
     */
    public static function isValidStringUUID($uuidString)
    {
        return Uuid::isValid($uuidString);
    }

    /**
     * Check if UUID Brinary is Empty
     */
    public static function isEmptyBinaryUUID($uuidString): bool
    {
        return (empty($uuidString) || ($uuidString == '\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0'));
    }

    /**
     * Returns a batch of generated uuids that do NOT exist in the system.  The number of records generated is determined
     * by the limit.
     *
     * @param int $limit
     * @return array
     */
    public function getUnusedUuidBatch($limit = 10)
    {
        if ($limit <= 0) {
            return [];
        }
        $uuids = $this->getUUIDBatch($limit);
        $dbUUIDs = [];

        if (!$this->disable_tracker) {
            $sqlColumns = array_map(fn($u): string => '`uuid` = ?', $uuids);
            $sqlWhere = implode(" OR ", $sqlColumns);
            $dbUUIDs = QueryUtils::fetchRecordsNoLog("SELECT `uuid` FROM `uuid_registry` WHERE " . $sqlWhere, $uuids);
        }
        if (empty($dbUUIDs)) {
            if (!empty($this->table_name)) {
                $sqlColumns = array_map(fn($u): string => '`uuid` = ?', $uuids);
                $sqlWhere = implode(" OR ", $sqlColumns);
                // If using $this->table_name, then ensure uuid is unique in that table
                $dbUUIDs = QueryUtils::fetchRecordsNoLog("SELECT `uuid` FROM " . QueryUtils::escapeTableName($this->table_name) . " WHERE " . $sqlWhere, $uuids);
            } elseif ($this->document_drive === 1) {
                $sqlColumns = array_map(fn($u): string => '`drive_uuid` = ?', $uuids);
                $sqlWhere = implode(" OR ", $sqlColumns);
                // If using for document labeling on drive, then ensure drive_uuid is unique in documents table
                $dbUUIDs = QueryUtils::fetchRecordsNoLog("SELECT `drive_uuid` as `uuid` FROM `documents` WHERE " . $sqlWhere, $uuids);
            }
        }

        $count = count($dbUUIDs);

        if ($count <= 0) {
            return $uuids;
        }

        // generate some new uuids since we had duplicates... which should never happen... but we have this here in
        // case we do
        error_log("OpenEMR Warning: There was a collision when creating a unique UUID. Will try again.");
        return $this->getUnusedUuidBatch($limit);
    }

    /**
     * Gives up to UUID_MAX_BATCH_COUNT rows that have no uuid one each.
     *
     * Counts the rows written, not the rows selected: the caller loops until a
     * pass writes none. Inside its transaction this select reads a snapshot, so
     * a row another request filled meanwhile keeps coming back here while the
     * guarded update skips it; counting it would keep the loop going for good.
     *
     * @return int the rows given a uuid
     */
    private function createMissingUuidsForTableWithId(): int
    {
        // Not audited: services run this each time they are built, mostly with nothing to do.
        $rows = QueryUtils::fetchRecordsNoLog(
            "SELECT " . QueryUtils::escapeColumnName($this->table_id, [$this->table_name])
            . " FROM " . QueryUtils::escapeTableName($this->table_name)
            . " WHERE `uuid` IS NULL OR `uuid` = '' OR `uuid` = ? LIMIT " . self::UUID_MAX_BATCH_COUNT,
            [str_repeat("\0", 16)]
        );
        return $this->assignUuidsWhereMissing(array_column($rows, $this->table_id));
    }

    /**
     * Gives each of these rows a new uuid if it still has none, and records in
     * the registry only the uuids that were written. Another request may have
     * filled a row since it was selected; its uuid is kept, since callers may
     * already hold it.
     *
     * @param list<mixed> $ids values of the table's id column
     * @return int the rows given a uuid
     */
    protected function assignUuidsWhereMissing(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $nilUuid = str_repeat("\0", 16);
        $written = [];
        foreach ($this->getUnusedUuidBatch(count($ids)) as $i => $uuid) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE " . QueryUtils::escapeTableName($this->table_name)
                . " SET `uuid` = ? WHERE " . QueryUtils::escapeColumnName($this->table_id, [$this->table_name]) . " = ?"
                . " AND (`uuid` IS NULL OR `uuid` = '' OR `uuid` = ?)",
                [$uuid, $ids[$i], $nilUuid],
                true
            );
            if (QueryUtils::affectedRows() === 1) {
                $written[] = $uuid;
            }
        }
        if ($written !== []) {
            $this->insertUuidsIntoRegistry($written);
        }
        return count($written);
    }

    /**
     * Participates in populating missing uuids for a group in vertical table. It will use a
     *  key or composite key to represent the group of entries. Note there are 2 scenarios
     *  (this function deals with scenario 1):
     *   1. The entire group is missing a uuid (this function)
     *   2. The group has a uuid, however, one or more items in the group have not been
     *      assigned this group uuid. (see completePartialMissingUuidsForVerticalTable() function)
     */
    private function createMissingUuidsForVerticalTable(): int
    {
        $counter = 0;

        // Collect groups that are missing a uuid
        $columns = array_map(fn($col): string => "`$col`", $this->table_vertical);
        $columnsQtwo = array_map(fn($col): string => "`q2`.`$col`", $this->table_vertical);
        $columnsOn = array_map(fn($col): string => "`q1`.`$col` = `q2`.`$col`", $this->table_vertical);
        $columnsWhere = array_map(fn($col): string => "(`q1`.`$col` IS NULL OR `q1`.`$col` = '')", $this->table_vertical);
        $query = "SELECT " . implode(",", $columnsQtwo) . "
        FROM
          (SELECT " . implode(",", $columns) . "
          FROM " . QueryUtils::escapeTableName($this->table_name) . "
          WHERE `uuid` IS NOT NULL AND `uuid` != '' AND `uuid` != '\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0'
          GROUP BY " . implode(",", $columns) . ") AS `q1`
        RIGHT OUTER JOIN " . QueryUtils::escapeTableName($this->table_name) . " as `q2`
        ON " . implode(" AND ", $columnsOn) . "
        WHERE " . implode(" AND ", $columnsWhere) . "
        GROUP BY " . implode(",", $columnsQtwo) . "
        LIMIT " . self::UUID_MAX_BATCH_COUNT;
        $groupsWithoutUuid = QueryUtils::sqlStatementThrowException($query, [], noLog: true);
        $number = $groupsWithoutUuid->RecordCount();

        // create uuids and populate the groups with them
        if ($number > 0) {
            $batchUUids = $this->getUnusedUuidBatch($number);
            $this->insertUuidsIntoRegistry($batchUUids);
            $sqlUpdate = "UPDATE " . QueryUtils::escapeTableName($this->table_name) . " SET `uuid` = ? WHERE " .
                implode(" AND ", array_map(fn($col): string => "`$col` = ? ", $this->table_vertical));
            while ($row = QueryUtils::fetchArrayFromResultSet($groupsWithoutUuid)) {
                $mappedValues = array_map(fn($col): mixed => $row[$col], $this->table_vertical);
                $bindValues = array_merge([$batchUUids[$counter]], $mappedValues);
                QueryUtils::sqlStatementThrowException($sqlUpdate, $bindValues, noLog: true);
                $counter++;
            }
        }
        return $counter;
    }

    /**
     * Participates in populating missing uuids for a group in vertical table. It will use a
     *  key or composite key to represent the group of entries. Note there are 2 scenarios
     *  (this function deals with scenario 2):
     *   1. The entire group is missing a uuid (see createMissingUuidsForVerticalTable() function)
     *   2. The group has a uuid, however, one or more items in the group have not been
     *      assigned this group uuid. (this function)
     */
    private function completePartialMissingUuidsForVerticalTable(): int
    {
        $counter = 0;

        // Collect groups that are missing a uuid
        $columns = array_map(fn($col): string => "`$col`", $this->table_vertical);
        $columnsQtwo = array_map(fn($col): string => "`q2`.`$col`", array_merge(['uuid'], $this->table_vertical));
        $columnsOn = array_map(fn($col): string => "`q1`.`$col` = `q2`.`$col`", $this->table_vertical);
        $query = "SELECT " . implode(",", $columnsQtwo) . "
        FROM
          (SELECT " . implode(",", $columns) . "
          FROM " . QueryUtils::escapeTableName($this->table_name) . "
          WHERE `uuid` IS NULL OR `uuid` = '' OR `uuid` = '\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0'
          GROUP BY " . implode(",", $columns) . ") AS `q1`
        INNER JOIN " . QueryUtils::escapeTableName($this->table_name) . " as `q2`
        ON " . implode(" AND ", $columnsOn) . "
        WHERE `q2`.`uuid` IS NOT NULL AND `q2`.`uuid` != '' AND `q2`.`uuid` != '\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0'
        GROUP BY " . implode(",", $columnsQtwo) . "
        LIMIT " . self::UUID_MAX_BATCH_COUNT;
        $groupsWithoutUuid = QueryUtils::sqlStatementThrowException($query, [], noLog: true);
        $number = $groupsWithoutUuid->RecordCount();

        // populate the groups with the already existent uuids
        if ($number > 0) {
            $sqlUpdate = "UPDATE " . QueryUtils::escapeTableName($this->table_name) . " SET `uuid` = ? WHERE " .
                implode(" AND ", array_map(fn($col): string => "`$col` = ? ", $this->table_vertical));
            while ($row = QueryUtils::fetchArrayFromResultSet($groupsWithoutUuid)) {
                $mappedValues = array_map(fn($col): mixed => $row[$col], array_merge(['uuid'], $this->table_vertical));
                QueryUtils::sqlStatementThrowException($sqlUpdate, $mappedValues, noLog: true);
                $counter++;
            }
        }
        return $counter;
    }

    /**
     * Given a batch of UUIDs it inserts them into the uuid registry.
     */
    public function insertUuidsIntoRegistry($batchUuids)
    {
        $count = count($batchUuids);
        $sql = "INSERT INTO `uuid_registry` (`uuid`, `table_name`, `table_id`, `table_vertical`, `couchdb`, `document_drive`, `mapped`, `created`) VALUES ";
        $columns = [];
        $bind = [];
        $json_vertical = !empty($this->table_vertical) ? json_encode($this->table_vertical) : "";
        for ($i = 0; $i < $count; $i++) {
            $columns[] = "(?, ?, ?, ?, ?, ?, ?, NOW())";
            $bind[] = $batchUuids[$i];
            $bind[] = $this->table_name;
            $bind[] = $this->table_id;
            $bind[] = $json_vertical;
            $bind[] = $this->couchdb;
            $bind[] = $this->document_drive;
            $bind[] = $this->mapped;
        }
        $sql .= implode(",", $columns);
        QueryUtils::sqlStatementThrowException($sql, $bind);
    }


    /**
     * A uuid factory whose uuid4() makes the timestamp-first COMB uuids OpenEMR uses for its
     * records: the first part is a timestamp, so they are naturally ordered and can be used for
     * primary keys; the rest is random, as in a uuid4. createUuid() uses the same factory.
     *
     * For an id chosen before its record exists, such as the one the patient review queue
     * gives a held write (see registerIssuedUuid()).
     *
     * @link https://uuid.ramsey.dev/en/latest/customize/timestamp-first-comb-codec.html#customize-timestamp-first-comb-codec
     */
    public static function timestampFirstCombFactory(): UuidFactory
    {
        $factory = new UuidFactory();
        $factory->setCodec(new TimestampFirstCombCodec($factory->getUuidBuilder()));
        $factory->setRandomGenerator(new CombGenerator(
            $factory->getRandomGenerator(),
            $factory->getNumberConverter()
        ));

        return $factory;
    }

    /**
     * Returns an array of generated unique universal identifiers up to the passed in limit.
     *
     * @param int $limit
     */
    private function getUUIDBatch($limit = 10): array
    {
        $uuids = [];
        $factory = self::timestampFirstCombFactory();
        for ($i = 0; $i < $limit; $i++) {
            $timestampFirstComb = $factory->uuid4();
            $uuids[] = $timestampFirstComb->getBytes();
        }
        return $uuids;
    }
}
