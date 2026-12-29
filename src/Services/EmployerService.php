<?php

/**
 * EmployerService handles the data retrieval for the employer data for a patient
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\SearchConfigClauseBuilder;
use OpenEMR\Services\Search\SearchQueryConfig;
use OpenEMR\Validators\ProcessingResult;

class EmployerService extends BaseService
{
    const TABLE_NAME = "employer_data";
    private UuidRegistry $uuidRegistry;

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    public function getUuidFields(): array
    {
        return ['uuid', 'puuid', 'user_uuid'];
    }

    // we want to grab the puuid from the patient table so people can search on it
    public function getSelectFields(string $tableAlias = '', string $columnPrefix = ""): array
    {
        $fields = parent::getSelectFields($tableAlias, $columnPrefix);
        $fields[] = '`patient`.`puuid`';
        return $fields;
    }
    // used in the search clause for EmployerService
    public function getSelectJoinTables(): array
    {
        return [
            'patient' => [
                'type' => 'INNER JOIN',
                'table' => '(select `pid` AS `patient_pid`, `uuid` AS puuid FROM `patient_data`)',
                'alias' => 'patient',
                'join_clause' => '`patient`.`patient_pid` = `' . self::TABLE_NAME . '`.`pid`',
            ]
        ];
    }

    public function search($openEMRSearchParameters, $isAndCondition = true, ?SearchQueryConfig $config = null): ProcessingResult
    {
        try {
            $sql = "SELECT
                    emp.id, emp.uuid, emp.name, emp.street, emp.street_line_2, emp.postal_code, emp.city, emp.state, emp.country
                    ,emp.date, emp.start_date, emp.end_date
                    ,emp.pid, p.puuid
                    ,emp.created_by, u.user_uuid
                    ,emp.occupation, lo_occ.occupation_codes, lo_ind.industry_codes_display
                    , emp.industry, lo_ind.industry_codes, lo_occ.occupation_codes_display
                FROM employer_data emp
                LEFT JOIN (
                    select
                        id, uuid AS user_uuid
                    FROM users u
                ) u ON u.id = emp.created_by
                LEFT JOIN (
                    select
                        pid AS patient_pid,
                        uuid AS puuid
                    FROM patient_data
                ) p ON p.patient_pid = emp.pid
                LEFT JOIN (
                    select
                        option_id AS occupation_option_id,
                        codes AS occupation_codes,
                        title AS occupation_codes_display
                    FROM list_options
                    WHERE list_id = 'OccupationODH'
                ) lo_occ ON lo_occ.occupation_option_id = emp.occupation
                LEFT JOIN (
                    select
                        option_id AS industry_option_id,
                        codes AS industry_codes,
                        title AS industry_codes_display
                    FROM list_options
                    WHERE list_id = 'IndustryODH'
                ) lo_ind ON lo_ind.industry_option_id = emp.industry
            ";
            $whereClause = FhirSearchWhereClauseBuilder::build($openEMRSearchParameters, $isAndCondition);
            $pagination = $config?->getPagination();
            $sql .= $whereClause->getFragment() . ' ORDER BY emp.id '
                . SearchConfigClauseBuilder::buildQueryPaginationClause($pagination);
            $results = QueryUtils::fetchRecords($sql, $whereClause->getBoundValues());
            $processingResult = new ProcessingResult();
            if ($pagination !== null) {
                $processingResult->setPagination($pagination);
            }
            foreach ($results as $record) {
                $processingResult->addData($this->createResultRecordFromDatabaseResult($record));
            }
        } catch (SqlQueryException $exception) {
            $processingResult = new ProcessingResult();
            $processingResult->addInternalError($exception->getMessage());
        }
        return $processingResult;
    }

    public function updateEmployerData($pid, $new, $create = false, ?array $patientData = null)
    {
        // employer_data keeps a history of changes so by inserting occupation and industry we keep a record
        // of what the patient had at the time of the change. If patientData is passed in, use it to set occupation and industry.
        // at some point we may want to consider moving occupation and industry completely over, but this has the most minimal impact.
        $new = self::applyPatientFields(is_array($new) ? $new : [], $patientData);

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $new['pid'] = $pid;
        $createdBy = $session->get('authUserID'); // we don't let anyone else but the current user be the createdBy
        $new['created_by'] = $createdBy;

        // A patient can have no employer_data row yet: imported, or created
        // outside the Add New Patient form. Merging into nothing used to
        // discard every submitted value, so save them as the first row, as a
        // create does.
        $old = $create ? false : $this->getMostRecentEmployerData($pid);
        if ($old !== false) {
            $new = self::mergeEmployerSnapshot($old, $new);
        }
        // we ignore any date that is passed in, we always set it to now
        if (isset($new['date'])) {
            unset($new['date']);
        }
        if (!empty($new)) {
            $uuid = $this->getUuidRegistry()->createUuid();
            $new['uuid'] = $uuid;
            $insert = $this->buildInsertColumns($new);
            $sql = "INSERT INTO employer_data SET " . $insert['set'] . ", `date` = NOW()";
            return QueryUtils::sqlInsert($sql, $insert['bind']);
        }

        return '';
    }

    /**
     * Mirror posted occupation and industry fields from patient_data onto an employer update.
     *
     * Omitted keys are left absent so mergeEmployerSnapshot() preserves prior values;
     * explicit values including '0' are kept as-is, and null normalizes to ''.
     *
     * @param array<mixed> $new
     * @param array<mixed>|null $patientData
     * @return array<mixed>
     */
    public static function applyPatientFields(array $new, ?array $patientData): array
    {
        if ($patientData === null) {
            return $new;
        }
        foreach (['occupation', 'industry'] as $field) {
            if (array_key_exists($field, $patientData)) {
                $new[$field] = $patientData[$field] ?? '';
            }
        }
        return $new;
    }

    /**
     * Merge an employer update onto the prior snapshot.
     *
     * Omitted keys keep their prior value. An explicit empty value clears it.
     * An omitted end date is cleared when the start date is empty, and when
     * a later start date would leave the stored range backwards. A posted
     * end date is kept.
     *
     * @param array<mixed> $old
     * @return array<mixed>
     */
    public static function mergeEmployerSnapshot(array $old, mixed $new): array
    {
        $valuesToSave = [];
        foreach ($old as $key => $oldValue) {
            // A missing key keeps the previous value. An explicit empty value clears it.
            $newValue = is_array($new) && array_key_exists($key, $new) ? $new[$key] : $oldValue;
            $valuesToSave[$key] = strcmp((string) $newValue, (string) $oldValue) != 0 ? $newValue : $oldValue;
        }

        $startDate = $valuesToSave['start_date'] ?? null;
        $endDate = $valuesToSave['end_date'] ?? null;
        $endDatePosted = is_array($new) && array_key_exists('end_date', $new);
        $startEmpty = $startDate === null || $startDate === '';
        $endPresent = $endDate !== null && $endDate !== '';
        if (!$endDatePosted && $endPresent && ($startEmpty || self::isDateAfter($startDate, $endDate))) {
            $valuesToSave['end_date'] = null;
        }

        return $valuesToSave;
    }

    private static function isDateAfter(mixed $startDate, mixed $endDate): bool
    {
        if (!is_string($startDate) || !is_string($endDate)) {
            return false;
        }
        $start = trim($startDate);
        $end = trim($endDate);
        if ($start === '' || $end === '') {
            return false;
        }
        $startTime = date_create_immutable($start);
        $endTime = date_create_immutable($end);

        return $startTime !== false && $endTime !== false && $startTime > $endTime;
    }

    // To prevent sql injection on this function, if a variable is used for $given parameter, then
    // it needs to be escaped via whitelisting prior to using this function.
    public function getMostRecentEmployerData($pid, $given = "*"): array|false
    {
        $sql = "select $given from employer_data where pid = ? order by date DESC, id DESC limit 0,1";
        $resultSet = QueryUtils::fetchRecords($sql, [$pid]);
        if (!empty($resultSet)) {
            return $resultSet[0];
        }

        return false;
    }

    public function getUuidRegistry(): UuidRegistry
    {
        $this->uuidRegistry ??= new UuidRegistry(['table_name' => self::TABLE_NAME]);
        return $this->uuidRegistry;
    }

    public function setUuidRegistry(UuidRegistry $uuidRegistry)
    {
        $this->uuidRegistry = $uuidRegistry;
    }
}
