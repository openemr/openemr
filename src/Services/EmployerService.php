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
        $lockId = self::patientLockId($pid);
        $locked = self::acquireEmployerLock($lockId);
        try {
            // A missing employer array used to become an array on the first write.
            // A typed parameter throws or warns instead, so start from an empty array.
            if (!is_array($new)) {
                $new = [];
            }
            return $this->writeEmployerHistory($pid, $new, $create, $patientData);
        } finally {
            self::releaseEmployerLock($lockId, $locked);
        }
    }

    /**
     * @param array<mixed> $new
     * @param array<mixed>|null $patientData
     */
    private function writeEmployerHistory(mixed $pid, array $new, mixed $create, ?array $patientData): int|string
    {
        // employer_data keeps a history of changes so by inserting occupation and industry we keep a record
        // of what the patient had at the time of the change. If patientData is passed in, use it to set occupation and industry.
        // at some point we may want to consider moving occupation and industry completely over, but this has the most minimal impact.
        if ($patientData !== null) {
            // A layout that leaves occupation or industry out does not submit the key.
            // Copy only a submitted key, so an omitted field keeps the stored employer value.
            if (array_key_exists('occupation', $patientData)) {
                $new['occupation'] = empty($patientData['occupation']) ? '' : $patientData['occupation'];
            }
            if (array_key_exists('industry', $patientData)) {
                $new['industry'] = empty($patientData['industry']) ? '' : $patientData['industry'];
            }
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $new['pid'] = $pid;
        $createdBy = $session->get('authUserID'); // we don't let anyone else but the current user be the createdBy
        $new['created_by'] = $createdBy;

        // A patient can have no employer_data row yet: imported, or created
        // outside the Add New Patient form. Merging into nothing used to
        // discard every submitted value, so save them as the first row, as a
        // create does.
        $old = $create ? false : $this->latestEmployerRowForUpdate($pid);
        if ($old !== false) {
            $valuesToSave = [];
            foreach ($old as $key => $oldValue) {
                // A missing key keeps the previous value. An explicit empty value clears it.
                $newValue = array_key_exists($key, $new) ? $new[$key] : $oldValue;
                $valuesToSave[$key] = strcmp((string) $newValue, (string) $oldValue) != 0 ? $newValue : $oldValue;
            }
            $new = $valuesToSave;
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


    private static function patientLockId(mixed $pid): int
    {
        return EmployerLockId::from($pid);
    }

    /**
     * The newest employer row, locked so a second save sees a commit still open.
     *
     * A plain select keeps the snapshot from the first read in that transaction, so a
     * second save can put back a value the first save cleared. A locking read sees the
     * committed row. The named lock still covers an autocommit read and insert.
     *
     * @return array<mixed>|false
     */
    private function latestEmployerRowForUpdate(mixed $pid): array|false
    {
        $sql = "SELECT * FROM employer_data WHERE pid = ? ORDER BY date DESC, id DESC LIMIT 1 FOR UPDATE";
        $resultSet = QueryUtils::fetchRecords($sql, [$pid]);
        if ($resultSet !== []) {
            return $resultSet[0];
        }

        return false;
    }

    private static function acquireEmployerLock(int $lockId): bool
    {
        if ($lockId <= 0) {
            return false;
        }
        $got = QueryUtils::fetchSingleValue(
            "SELECT GET_LOCK(CONCAT(?, MD5(DATABASE())), 10) AS got",
            'got',
            ['employer:' . $lockId]
        );
        if ($got === 1 || $got === '1') {
            return true;
        }

        throw new \RuntimeException('The employer row could not be saved.');
    }

    private static function releaseEmployerLock(int $lockId, bool $locked): void
    {
        if (!$locked) {
            return;
        }
        try {
            QueryUtils::fetchSingleValue(
                "SELECT RELEASE_LOCK(CONCAT(?, MD5(DATABASE()))) AS rel",
                'rel',
                ['employer:' . $lockId]
            );
        } catch (SqlQueryException $failure) {
            // The history row is already stored. A failed release must not
            // turn that success into an error.
            \OpenEMR\BC\ServiceContainer::getLogger()->error('Could not release the employer lock.', [
                'exception' => $failure,
            ]);
        }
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
