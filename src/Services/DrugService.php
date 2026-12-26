<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldException;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\StringSearchField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Search\TokenSearchValue;
use OpenEMR\Validators\BaseValidator;
use OpenEMR\Validators\ProcessingResult;

class DrugService extends BaseService
{
    private const DRUG_TABLE = "drugs";

    public function __construct()
    {
        parent::__construct(self::DRUG_TABLE);
        UuidRegistry::createMissingUuidsForTables([self::DRUG_TABLE]);
    }

    public function getUuidFields(): array
    {
        return ['uuid'];
    }

    /**
     * Returns a list of drugs matching optional search criteria.
     * Search criteria is conveyed by array where key = field/column name, value = field value.
     * If no search criteria is provided, all records are returned.
     *
     * @param array<string, ISearchField|string> $search search array parameters
     * @param  $isAndCondition specifies if AND condition is used for multiple criteria. Defaults to true.
     * @param $puuidBind - Patient uuid to return drug resources that are only visible to the current patient
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function getAll(array $search = [], $isAndCondition = true, $puuidBind = null): ProcessingResult
    {
        $newSearch = [];
        foreach ($search as $key => $value) {
            if (!$value instanceof ISearchField) {
                $newSearch[$key] = new StringSearchField($key, [$value], SearchModifier::EXACT);
            } else {
                $newSearch[$key] = $value;
            }
        }
        // so if we have a puuid we need to make sure we only return drugs that are connected to the current patient.
        if (isset($puuidBind)) {
            $newSearch['puuid'] = new TokenSearchField('puuid', $puuidBind, true);
        }

        return $this->search($newSearch, $isAndCondition);
    }

    /**
     * Returns a single drug record by id.
     *
     * @param $uuid - The drug uuid identifier in string format.
     * @return ProcessingResult which contains validation messages, internal error messages, and the data
     * payload.
     */
    public function getOne($uuid): ProcessingResult
    {
        // The uuid column is binary. TokenSearchValue only converts the string form to
        // those bytes when the value is flagged as a uuid -- unflagged, the raw string is
        // compared against a binary column and never matches, so this returned an empty
        // result for every id. An unparsable uuid stays an empty result rather than the
        // InvalidArgumentException the flagged constructor would throw.
        if (!is_string($uuid) || !UuidRegistry::isValidStringUUID($uuid)) {
            return new ProcessingResult();
        }

        $search = [
            'uuid' => new TokenSearchField('uuid', [new TokenSearchValue($uuid, null, true)])
        ];
        return $this->search($search);
    }

    /**
     * Inserts a new drugs row (Medication master data). Validates that a `name` is present —
     * the schema enforces NOT NULL on `name` with no useful default.
     *
     * Lot/expiration/manufacturer live on drug_inventory and are not written here.
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data): ProcessingResult
    {
        $result = new ProcessingResult();

        $name = $data['name'] ?? null;
        if (!is_string($name) || $name === '') {
            $result->setValidationMessages(['name' => 'A medication name is required']);
            return $result;
        }

        $data['uuid'] = (new UuidRegistry(['table_name' => self::DRUG_TABLE]))->createUuid();

        $query = $this->buildInsertColumns($data);

        /** @var string $setClause */
        $setClause = $query['set'];
        /** @var array<int, mixed> $binds */
        $binds = $query['bind'];

        $sql = "INSERT INTO " . self::DRUG_TABLE . " SET " . $setClause;
        $newId = QueryUtils::sqlInsert($sql, $binds);

        if ($newId) {
            $result->addData([
                'drug_id' => $newId,
                'uuid' => UuidRegistry::uuidToString($data['uuid']),
            ]);
        } else {
            $result->addInternalError("error processing SQL Insert");
        }

        return $result;
    }

    /**
     * Updates an existing drugs row by uuid.
     *
     * @param array<string, mixed> $data Column => value pairs. The `uuid` key is ignored.
     */
    public function update(string $uuid, array $data): ProcessingResult
    {
        $isValid = BaseValidator::validateId('uuid', self::DRUG_TABLE, $uuid, true);
        if ($isValid instanceof ProcessingResult) {
            return $isValid;
        }

        if ($data === []) {
            $result = new ProcessingResult();
            $result->setValidationMessages(['data' => 'No update fields supplied']);
            return $result;
        }

        unset($data['uuid']);

        $query = $this->buildUpdateColumns($data);

        /** @var string $setClause */
        $setClause = $query['set'];
        /** @var array<int, mixed> $binds */
        $binds = $query['bind'];

        if ($setClause === '') {
            $result = new ProcessingResult();
            $result->setValidationMessages(['data' => 'No recognized fields to update']);
            return $result;
        }

        $sql = "UPDATE " . self::DRUG_TABLE . " SET " . $setClause . " WHERE uuid = ?";
        $binds[] = UuidRegistry::uuidToBytes($uuid);
        QueryUtils::sqlStatementThrowException($sql, $binds);

        // Read the row back through the search path rather than re-selecting the raw
        // columns. FhirServiceBase::update() feeds this result straight into
        // parseOpenEMRRecord(), which expects the read-side shape -- in particular
        // drug_code as the coding array createResultRecordFromDatabaseResult() builds,
        // not the raw column string.
        return $this->getOne($uuid);
    }

    public function search(array $search, $isAndCondition = true): ProcessingResult
    {
        $sql = "SELECT
                drug_table.drug_id,
                drug_table.uuid,
                drug_table.name,
                drug_table.ndc_number,
                drug_table.form,
                drug_table.size,
                drug_table.unit,
                drug_table.route,
                drug_table.related_code,
                drug_table.active,
                drug_table.drug_code,
                IF(drug_prescriptions.rxnorm_drugcode!=''
                        ,drug_prescriptions.rxnorm_drugcode
                        ,IF(drug_table.drug_code IS NULL, '', drug_table.drug_code)
                ) AS 'rxnorm_drugcode',
                drug_inventory.manufacturer,
                drug_inventory.lot_number,
                drug_inventory.expiration,
                drug_table.drug_last_updated,
                drug_table.drug_date_created
                FROM (
                    select
                        drug_id,
                        uuid,
                        name,
                        ndc_number,
                        form,
                        size,
                        unit,
                        route,
                        related_code,
                        active,
                        drug_code,
                        last_updated AS drug_last_updated,
                        date_created AS drug_date_created
                    FROM
                        drugs
                ) drug_table
                LEFT JOIN drug_inventory
                    ON drug_table.drug_id = drug_inventory.drug_id
                LEFT JOIN (
                    select
                        uuid AS prescription_uuid
                        ,rxnorm_drugcode
                        ,drug_id
                        ,patient_id as prescription_patient_id
                    FROM
                    prescriptions
                ) drug_prescriptions
                    ON drug_prescriptions.drug_id = drug_table.drug_id
                LEFT JOIN (
                    select uuid AS puuid
                    ,pid
                    FROM patient_data
                ) patient
                ON patient.pid = drug_prescriptions.prescription_patient_id";

        $processingResult = new ProcessingResult();
        try {
            $whereClause = FhirSearchWhereClauseBuilder::build($search, $isAndCondition);

            $sql .= $whereClause->getFragment();
            $sqlBindArray = $whereClause->getBoundValues();
            $statementResults =  QueryUtils::sqlStatementThrowException($sql, $sqlBindArray);

            while ($row = sqlFetchArray($statementResults)) {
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

    protected function createResultRecordFromDatabaseResult($row)
    {
        $record = parent::createResultRecordFromDatabaseResult($row);

        if ($record['rxnorm_drugcode'] != "") {
            // removed the RXCUI concatenation out of the db query and into the code here
            // some parts of OpenEMR adds the RXCUI designation in the drug_code such as the inventory/dispensary module
            // and this causes the FHIR medication resource to not get the actual RXCUI code.
            if ($row['drug_code'] == $record['rxnorm_drugcode'] && !str_contains((string) $row['drug_code'], ':')) {
                $codes = $this->addCoding("RXCUI:" . $row['drug_code']);
            } else {
                $codes = $this->addCoding($row['rxnorm_drugcode']);
            }
            $updatedCodes = [];
            foreach ($codes as $code => $codeValues) {
                if (empty($codeValues['description'])) {
                    // use the drug name if for some reason we have no rxnorm description from the
                    // lookup. The search query selects drug_table.name -- there is no `drug` column.
                    $codeValues['description'] = $row['name'] ?? '';
                }
                $updatedCodes[$code] = $codeValues;
            }
            $record['drug_code'] = $updatedCodes;
        }

        // TODO: @adunsulag this looks odd... why modify the original row...? look at removing this.
        if ($row['rxnorm_drugcode'] != "") {
            $row['drug_code'] = $this->addCoding($row['drug_code']);
        }
        return $record;
    }
}
