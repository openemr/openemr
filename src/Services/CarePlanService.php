<?php

/**
 * CarePlanService.php
 *
 * @package    openemr
 * @link       https://www.open-emr.org
 * @author     Stephen Nielson <stephen@nielson.org>
 * @author     Jerry Padgett <sjpadgett@gmail.com>
 * @copyright  Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright  Copyright (c) 2025 Jerry Padgett <sjpadgett@gmail.com>
 * @license    https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Search\BasicSearchField;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\ReferenceSearchField;
use OpenEMR\Services\Search\ReferenceSearchValue;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\StringSearchField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Search\TokenSearchValue;
use OpenEMR\Validators\BaseValidator;
use OpenEMR\Validators\ProcessingResult;

class CarePlanService extends BaseService
{
    // Note: FHIR 4.0.1 id columns put a constraint on ids such that:
    // Ids can be up to 64 characters long, and contain any combination of upper and lowercase ASCII letters,
    // numerals, "-" and ".".  Logical ids are opaque to the resource server and should NOT be changed once they've
    // been issued by the resource server
    // Up to OpenEMR 6.1.0 patch 0 we used underscores as our separator
    const SURROGATE_KEY_SEPARATOR_V1 = "_";
    // use the abbreviation SK for Surrogate key and hyphens.  Since Logical ids are opaque we can do this as long as
    // our UUID NEVER generates a two digit hyphenated id which none of the standards currently do.
    // the best approach would be to completely overhaul Careplan but for historical reasons we aren't doing that right now.
    const SURROGATE_KEY_SEPARATOR_V2 = "-SK-";
    const V2_TIMESTAMP = 1649476800; // strtotime("2022-04-09");
    private const PATIENT_TABLE = "patient_data";
    private const ENCOUNTER_TABLE = "form_encounter";
    private const CARE_PLAN_TABLE = "form_care_plan";

    const TYPE_PLAN_OF_CARE = 'plan_of_care';
    const TYPE_GOAL = 'goal';

    const CARE_PLAN_TYPES = [self::TYPE_PLAN_OF_CARE, self::TYPE_GOAL];

    /**
     * @var string
     */
    private $carePlanType;

    public function getUuidFields(): array
    {
        return ['puuid', 'euuid', 'provider_uuid'];
    }

    public function __construct($carePlanType = self::TYPE_PLAN_OF_CARE)
    {
        if (in_array($carePlanType, self::CARE_PLAN_TYPES)) {
            $this->carePlanType = $carePlanType;
        } else {
            throw new \InvalidArgumentException("Invalid care plan type of " . $carePlanType);
        }

        UuidRegistry::createMissingUuidsForTables([self::PATIENT_TABLE, self::ENCOUNTER_TABLE]);

        parent::__construct(self::CARE_PLAN_TABLE);
    }

    public function getOne($uuid, $puuid = null)
    {
        $search = [
            'uuid' => new TokenSearchField('uuid', [new TokenSearchValue($uuid, null, false)])
        ];
        if (isset($puuid)) {
            $search['puuid'] = new ReferenceSearchField('puuid', [new ReferenceSearchValue($puuid, 'Patient', true)]);
        }
        return $this->search($search);
    }

    /**
     * Returns a list of all care plan resources.  Search array can be a simple key => value array which does an exact
     * match on passed in value.  For more complicated searching, use a key => value array.
     *
     * @param array<string, ISearchField|string> $search
     * @param bool   $isAndCondition Whether the search should be a UNION of search values or INTERSECTION of search values
     * @param string $puuidBind      - Optional variable to only allow visibility of the patient with this puuid.
     * @return ProcessingResult
     * @see CarePlanService::search().
     */
    public function getAll(array $search, $isAndCondition = true, $puuidBind = null)
    {
        if (!empty($puuidBind)) {
            // code to support patient binding
            $isValidPatient = BaseValidator::validateId(
                'uuid',
                self::PATIENT_TABLE,
                $puuidBind,
                true
            );
            if ($isValidPatient !== true) {
                return $isValidPatient;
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

    public function search(array $search, $isAndCondition = true): ProcessingResult
    {
        if (isset($search['uuid']) && $search['uuid'] instanceof ISearchField) {
            $this->populateSurrogateSearchFieldsForUUID($search['uuid'], $search);
        }

        // this value is defined in code so we don't need to db escape it.
        $carePlanType = $this->carePlanType;
        $planCategory = "assess-plan";
        if ($carePlanType === self::TYPE_GOAL) {
            $planCategory = "goal";
        }
        $sql = "SELECT
                patients.puuid
                ,patients.pid
                ,encounters.euuid
                ,encounters.eid
                ,f.id AS forms_record_id
                ,f.form_id
                ,f.date AS creation_date
                ,UNIX_TIMESTAMP(f.date) AS creation_timestamp
                ,fcp.id AS care_plan_id
                ,fcp.code
                ,fcp.codetext
                ,fcp.description
                ,fcp.date
                ,fcp.plan_status
                ,fcp.proposed_date
                ,fcp.date_end
                ,fcp.note_related_to AS note_issues
                ,fcp.reason_code
                ,fcp.reason_description
                ,fcp.reason_date_low
                ,fcp.reason_date_high
                ,fcp.reason_status
                ,l.notes AS moodCode
                ,'$planCategory' AS careplan_category
                ,provider.provider_uuid
                ,provider.provider_npi
                ,provider.provider_username
                ,provider.provider_id AS provenance_updated_by
                ,ct.ct_key AS code_type
                ,c.code_text AS code_description
                ,goals.goal_care_plan_ids
             FROM forms AS f
             INNER JOIN (
                SELECT
                    id
                    ,code
                    ,codetext
                    ,description
                    ,`date` as creation_date
                    ,`date`
                    ,plan_status
                    ,proposed_date
                    ,date_end
                    ,note_related_to
                    ,reason_code
                    ,reason_description
                    ,reason_date_low
                    ,reason_date_high
                    ,reason_status
                    ,`encounter`
                    ,`pid`
                    ,`care_plan_type`
                    ,`user` AS `care_plan_user`
                FROM form_care_plan
                WHERE `care_plan_type` = '$carePlanType'
             ) fcp ON fcp.id = f.form_id
             LEFT JOIN codes AS c ON c.code = fcp.code
             LEFT JOIN code_types AS ct ON c.code_type = ct.ct_id
             JOIN (
                SELECT
                    encounter AS eid
                    ,uuid AS euuid
                FROM form_encounter
             ) encounters ON fcp.encounter = encounters.eid
             LEFT JOIN (
                SELECT
                    pid
                    ,uuid AS puuid
                FROM patient_data
             ) patients ON f.pid = patients.pid
             LEFT JOIN (
                SELECT
                    id AS provider_id
                    ,uuid AS provider_uuid
                    ,npi AS provider_npi
                    ,username AS provider_username
                FROM users
             ) provider ON fcp.care_plan_user = provider.provider_username
             LEFT JOIN `list_options` l ON l.option_id = fcp.care_plan_type
                AND l.list_id = 'Plan_of_Care_Type'
             LEFT JOIN (
                SELECT
                    fcp_goal.pid,
                    fcp_goal.encounter,
                    GROUP_CONCAT(DISTINCT fcp_goal.id SEPARATOR ',') AS goal_care_plan_ids
                FROM form_care_plan fcp_goal
                WHERE fcp_goal.care_plan_type = 'goal'
                GROUP BY fcp_goal.pid, fcp_goal.encounter
             ) goals ON goals.pid = fcp.pid
                AND (goals.encounter = fcp.encounter OR goals.encounter IS NULL)
             WHERE f.formdir = 'care_plan' AND f.deleted = 0";

        $whereClause = FhirSearchWhereClauseBuilder::build($search, $isAndCondition);
        $whereFragment = $whereClause->getFragment();
        $sqlBindArray = $whereClause->getBoundValues();

        // The builder returns a fragment that may or may not have WHERE
        // If it has conditions, it will start with " AND " or " WHERE "
        if (!empty($whereFragment)) {
            // Replace WHERE with AND since we already have WHERE clause
            $whereFragment = preg_replace('/^\s*WHERE\s+/i', ' AND ', $whereFragment);
            $sql .= $whereFragment;
        }

        $sql .= " ORDER BY fcp.encounter DESC, f.date DESC, fcp.id ASC";

        $statementResults = QueryUtils::sqlStatementThrowException($sql, $sqlBindArray);

        $processingResult = new ProcessingResult();
        // since our query can eventually be sorted we want to keep things in the order that the query processed them.
        // we will have a hash map that uses our surrogate key (uuid) to track the individual detailed care_plan items.
        // since form_care_plan items are NOT unique and are replaced every time the care_plan form is saved we use the
        // encounter and the form id as a surrogate key and treat the form_care_plan items as care_plan sub-items or details.
        // we will loop through each record and aggregate the form_care_plan items into a details array using the
        // recordsByKey as our hash map to track our individual records. this lets us reach a runtime of O(2n) as we will
        // do one loop to generate our aggregated data and then another loop through our ordered records to populate the
        // processing result.
        // Aggregate by form_id - this creates ONE CarePlan per form
        $orderedRecords = [];
        $recordsByKey = [];
        $currentIndex = 0;

        while ($row = sqlFetchArray($statementResults)) {
            $resultRecord = $this->createResultRecordFromDatabaseResult($row);

            // Key is encounter + form_id (NOT individual activity)
            $key = $resultRecord['uuid'];

            if (!isset($recordsByKey[$key])) {
                $orderedRecords[$currentIndex] = $resultRecord;
                $recordsByKey[$key] = $currentIndex++;
            } else {
                // Add this activity to existing CarePlan's details array
                $recordIndex = $recordsByKey[$key];

                // DON'T concatenate - just add as new array element
                $orderedRecords[$recordIndex]['details'][] = $resultRecord['details'][0];
            }
        }
        foreach ($orderedRecords as $record) {
            $processingResult->addData($record);
        }

        return $processingResult;
    }

    /**
     * Take our uuid surrogate key and populate the underlying data elements representing the form_care_plan id column
     * and the connected encounter uuid.
     *
     * @param TokenSearchField $fieldUUID The uuid search field with the 1..* values to search on
     * @param array<string, ISearchField> $search Hashmap of search operators
     */
    private function populateSurrogateSearchFieldsForUUID(TokenSearchField $fieldUUID, array &$search): void
    {
        // Keep any caller-supplied predicate and append the surrogate-key values to it.
        $formId = $search['form_id'] ?? new TokenSearchField('form_id', []);
        $encounter = $search['encounter'] ?? new ReferenceSearchField('euuid', [], true);
        if (!$formId instanceof BasicSearchField || !$encounter instanceof BasicSearchField) {
            throw new \InvalidArgumentException('form_id and encounter search fields must be basic search fields');
        }

        // need to deparse our uuid into something else we can use
        foreach ($fieldUUID->getValues() as $value) {
            if ($value instanceof TokenSearchValue) {
                $code = $value->getCode();
                $key = $this->splitSurrogateKeyIntoParts($code);
                if (!empty($key['euuid'])) {
                    $values = $encounter->getValues();
                    $values[] = new ReferenceSearchValue($key['euuid'], "Encounter", true);
                    $encounter->setValues($values);
                }
                if (!empty($key['form_id'])) {
                    $values = $formId->getValues();
                    $values[] = new TokenSearchValue($key['form_id'], null, false);
                    $formId->setValues($values);
                }
            }
        }
        $search['form_id'] = $formId;
        $search['encounter'] = $encounter;
        unset($search['uuid']);
    }

    /**
     * Given a database record representing a form_care_plan row containing a 'form_id' and 'euuid' column generate the
     * surrogate key.  If either column is empty it uses an empty string as the value.
     *
     * @param array $record An array containing a 'form_id' and 'euuid' element.
     * @return string The surrogate key.
     */
    public function getSurrogateKeyForRecord(array $record): string
    {
        // Only form_id + encounter = ONE CarePlan
        $form_id = $record['form_id'] ?? '';
        $encounter = $record['euuid'] ?? '';

        $separator = self::SURROGATE_KEY_SEPARATOR_V2;
        if (intval($record['creation_timestamp'] ?? 0) <= self::V2_TIMESTAMP) {
            $separator = self::SURROGATE_KEY_SEPARATOR_V1;
        }

        return $encounter . $separator . $form_id;
    }

    /**
     * Given the surrogate key representing a Care Plan, split the key into its component parts.
     *
     * @param $key string the key to parse
     * @return array The broken up key parts.
     */
    public function splitSurrogateKeyIntoParts($key): array
    {
        $delimiter = self::SURROGATE_KEY_SEPARATOR_V2;
        if (str_contains((string)$key, self::SURROGATE_KEY_SEPARATOR_V1)) {
            $delimiter = self::SURROGATE_KEY_SEPARATOR_V1;
        }
        $parts = explode($delimiter, (string)$key);
        $key = [
            "euuid" => $parts[0] ?? "",
            "form_id" => $parts[1] ?? ""
        ];
        return $key;
    }

    /**
     * Inserts a new care_plan form for the given patient and encounter and populates it with the
     * provided activity rows. The form is registered in the `forms` table via FormService::addForm,
     * and each item becomes a row in `form_care_plan` tagged with the service's care_plan_type
     * (plan_of_care or goal).
     *
     * Wrapped in a transaction so a row-insert failure rolls back the form registry entry.
     *
     * @param int $pid OpenEMR internal patient id.
     * @param int $encounterId form_encounter.encounter (NOT uuid; resolved upstream).
     * @param array<int, array<string, mixed>> $items Each item supplies code/codetext/description/
     *        date/date_end/proposed_date/plan_status/note_related_to/reason_* columns.
     * @param array<string, mixed> $context Optional: user, groupname, authorized. Falls back to
     *        the active session.
     * @return ProcessingResult On success, data[0] contains pid, encounter, form_id, surrogate uuid.
     */
    public function create(int $pid, int $encounterId, array $items, array $context = []): ProcessingResult
    {
        $result = new ProcessingResult();

        if ($pid <= 0 || $encounterId <= 0) {
            $result->setValidationMessages(['identifier' => 'pid and encounter id are required']);
            return $result;
        }
        if ($items === []) {
            $result->setValidationMessages(['activity' => 'At least one care plan item is required']);
            return $result;
        }

        // The FHIR adapters resolve the subject and the encounter independently, so an
        // encounter belonging to a different patient has to be rejected before a form is
        // anchored to it.
        $encounterPid = QueryUtils::fetchSingleValue(
            "SELECT pid FROM form_encounter WHERE encounter = ?",
            'pid',
            [$encounterId]
        );
        if (!is_numeric($encounterPid) || (int) $encounterPid !== $pid) {
            $result->setValidationMessages([
                'encounter' => 'Encounter reference does not belong to this patient',
            ]);
            return $result;
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $user = $context['user'] ?? $session->get('authUser') ?? '';
        $group = $context['groupname'] ?? $session->get('authProvider') ?? '';
        $authorized = (string) ($context['authorized'] ?? 0);

        // form_care_plan has no AUTO_INCREMENT and no unique key on `id` (legacy schema:
        // one id spans every item row of a form), so duplicate-key can never fire and the
        // retry loop below cannot be what makes allocation safe. The id therefore comes from
        // the `sequences` table via QueryUtils::generateId() -- the allocator this schema
        // already provides for exactly this, as its docblock says ("the counter for form_id in
        // the forms table"). Its GenID() is atomic and independent of this transaction's
        // snapshot, so concurrent CarePlan and Goal writes cannot be handed the same number.
        //
        // What it replaces was SELECT MAX(id) ... FOR UPDATE: an aggregate over an empty or
        // non-matching set locks no row, so the first two writers to a fresh table could both
        // read NULL and both allocate 1 -- and with no unique key neither insert would fail.
        // The retry stays for the case where an AUTO_INCREMENT migration later lands and
        // starts raising duplicate-key.
        $maxAttempts = 5;
        $lastError = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $result_data = QueryUtils::inTransaction(function () use (
                    $encounterId,
                    $pid,
                    $authorized,
                    $user,
                    $group,
                    $items
                ): array {
                    $newFormId = QueryUtils::generateId();

                    $formService = new FormService();
                    $formService->addForm(
                        $encounterId,
                        'Care Plan Form',
                        $newFormId,
                        'care_plan',
                        $pid,
                        $authorized,
                        'NOW()',
                        is_string($user) ? $user : '',
                        is_string($group) ? $group : ''
                    );

                    foreach ($items as $item) {
                        $this->insertFormCarePlanRow($newFormId, $pid, $encounterId, $authorized, $user, $group, $item);
                    }

                    return [
                        'form_id' => $newFormId,
                        'uuid' => $this->buildV2SurrogateKey(
                            $this->fetchEncounterUuid($encounterId),
                            $newFormId
                        ),
                    ];
                });

                $result->addData([
                    'pid' => $pid,
                    'encounter' => $encounterId,
                    'form_id' => $result_data['form_id'],
                    'uuid' => $result_data['uuid'],
                ]);
                return $result;
            } catch (SqlQueryException $e) {
                $lastError = $e;
                // Duplicate-key under concurrent allocation — retry with a fresh MAX.
                if (str_contains($e->getMessage(), 'Duplicate entry')) {
                    continue;
                }
                $this->getLogger()->error('Care plan insert failed', ['pid' => $pid, 'exception' => $e]);
                $result->addInternalError('Care plan could not be created');
                return $result;
            } catch (\RuntimeException $e) {
                $this->getLogger()->error('Care plan insert failed', ['pid' => $pid, 'exception' => $e]);
                $result->addInternalError('Care plan could not be created');
                return $result;
            }
        }

        $this->getLogger()->error(
            'form_care_plan id allocation exhausted its retries',
            ['pid' => $pid, 'attempts' => $maxAttempts, 'exception' => $lastError]
        );
        $result->addInternalError('Care plan could not be created');
        return $result;
    }

    /**
     * Replaces the items in an existing care_plan form. Locates the form by
     * (encounter, form_id, care_plan_type), deletes its existing form_care_plan rows of this
     * service's type, and inserts the new set. Transactional.
     *
     * FHIR PUT semantics replace the resource as a whole; this matches that.
     *
     * CarePlan and Goal share the `form_care_plan` table and the same {euuid}-SK-{formId}
     * surrogate key, separated only by `care_plan_type`. Both the lookup and the delete are
     * therefore scoped by type: without it a CarePlan PUT would delete the form's Goal rows
     * (and vice versa), and a Goal surrogate key -- which the CarePlan read hands out in
     * `related_goal_uuids` -- would be a valid CarePlan PUT target.
     *
     * @param int $encounterId form_encounter.encounter.
     * @param int $formId form_care_plan form id (already validated to exist by caller).
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $context Optional user/groupname overrides.
     */
    public function replace(
        int $encounterId,
        int $formId,
        array $items,
        array $context = [],
        ?int $expectedPid = null
    ): ProcessingResult
    {
        $result = new ProcessingResult();

        $existing = QueryUtils::querySingleRow(
            "SELECT f.pid, f.encounter FROM forms f
             JOIN form_care_plan fcp
                ON fcp.id = f.form_id AND fcp.encounter = f.encounter AND fcp.pid = f.pid
             WHERE f.encounter = ? AND f.form_id = ? AND f.formdir = 'care_plan' AND f.deleted = 0
               AND fcp.care_plan_type = ?
             LIMIT 1",
            [$encounterId, $formId, $this->carePlanType]
        );
        if (!is_array($existing) || $existing === []) {
            $result->setValidationMessages(['uuid' => 'Care plan form not found for given encounter and form id']);
            return $result;
        }
        if ($items === []) {
            $result->setValidationMessages(['activity' => 'At least one care plan item is required']);
            return $result;
        }

        $existingPid = $existing['pid'] ?? null;
        if (!is_numeric($existingPid)) {
            $result->setValidationMessages(['uuid' => 'Care plan form not found for given encounter and form id']);
            return $result;
        }
        $pid = (int) $existingPid;

        // The surrogate id in the URL decides which form is rewritten, so a caller who names a
        // different patient in the body must not be able to replace this one's care plan. The
        // row located above is the authority on ownership; compare against it before writing.
        if ($expectedPid !== null && $pid !== $expectedPid) {
            $result->setValidationMessages(
                ['subject' => 'Care plan does not belong to the referenced patient']
            );
            return $result;
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $user = $context['user'] ?? $session->get('authUser') ?? '';
        $group = $context['groupname'] ?? $session->get('authProvider') ?? '';
        $authorizedRaw = $context['authorized'] ?? 0;
        $authorized = is_scalar($authorizedRaw) ? (string) $authorizedRaw : '0';

        try {
            $surrogateUuid = QueryUtils::inTransaction(function () use (
                $encounterId,
                $formId,
                $pid,
                $authorized,
                $user,
                $group,
                $items
            ): string {
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM form_care_plan
                     WHERE id = ? AND pid = ? AND encounter = ? AND care_plan_type = ?",
                    [$formId, $pid, $encounterId, $this->carePlanType]
                );

                foreach ($items as $item) {
                    $this->insertFormCarePlanRow($formId, $pid, $encounterId, $authorized, $user, $group, $item);
                }

                return $this->buildV2SurrogateKey(
                    $this->fetchEncounterUuid($encounterId),
                    $formId
                );
            });

            $result->addData([
                'pid' => $pid,
                'encounter' => $encounterId,
                'form_id' => $formId,
                'uuid' => $surrogateUuid,
            ]);
        } catch (\RuntimeException | SqlQueryException $e) {
            $this->getLogger()->error(
                'Care plan replace failed',
                ['encounter' => $encounterId, 'form_id' => $formId, 'exception' => $e]
            );
            $result->addInternalError('Care plan could not be updated');
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function insertFormCarePlanRow(
        int $formId,
        int $pid,
        int $encounterId,
        string $authorized,
        mixed $user,
        mixed $group,
        array $item
    ): void {
        QueryUtils::sqlInsert(
            "INSERT INTO form_care_plan SET "
            . "id = ?, pid = ?, groupname = ?, user = ?, encounter = ?, authorized = ?, activity = 1, "
            . "code = ?, codetext = ?, description = ?, date = ?, date_end = ?, proposed_date = ?, "
            . "plan_status = ?, care_plan_type = ?, note_related_to = ?, "
            . "reason_code = ?, reason_status = ?, reason_description = ?, reason_date_low = ?, reason_date_high = ?",
            [
                $formId,
                $pid,
                is_string($group) ? $group : '',
                is_string($user) ? $user : '',
                $encounterId,
                $authorized,
                $item['code'] ?? '',
                $item['codetext'] ?? '',
                $item['description'] ?? '',
                $item['date'] ?? null,
                $item['date_end'] ?? null,
                $item['proposed_date'] ?? null,
                $item['plan_status'] ?? null,
                $this->carePlanType,
                $item['note_related_to'] ?? '',
                $item['reason_code'] ?? '',
                $item['reason_status'] ?? '',
                $item['reason_description'] ?? '',
                $item['reason_date_low'] ?? null,
                $item['reason_date_high'] ?? null,
            ]
        );
    }

    private function fetchEncounterUuid(int $encounterId): string
    {
        $row = QueryUtils::querySingleRow(
            "SELECT uuid FROM form_encounter WHERE encounter = ?",
            [$encounterId]
        );
        $uuid = is_array($row) ? ($row['uuid'] ?? null) : null;
        if (!is_string($uuid) || $uuid === '') {
            throw new \RuntimeException("Encounter $encounterId has no uuid");
        }
        return UuidRegistry::uuidToString($uuid);
    }

    private function buildV2SurrogateKey(string $encounterUuid, int $formId): string
    {
        return $encounterUuid . self::SURROGATE_KEY_SEPARATOR_V2 . $formId;
    }

    protected function createResultRecordFromDatabaseResult($row): array
    {
        $formId = $row['form_id'] ?? null;
        $creationTimestamp = $row['creation_timestamp'] ?? 0;

        $record = parent::createResultRecordFromDatabaseResult($row);

        $record['form_id'] = $formId;
        $record['creation_timestamp'] = $creationTimestamp;

        // Build goal surrogate keys for related Goal resources
        // Goals are stored in form_care_plan with care_plan_type='goal'
        // Each goal (each form_care_plan row) needs a unique surrogate key
        // Format: euuid-SK-form_id-SK-care_plan_id (3 parts)
        // Build goal surrogate keys for related Goal resources
        // Goals are stored in form_care_plan with care_plan_type='goal'
        // Each goal (each form_care_plan row) needs a unique surrogate key
        // Format: euuid-SK-care_plan_id (2 parts)
        // - euuid: encounter UUID (from UuidRegistry, already converted to string by parent)
        // - care_plan_id: form_care_plan table id (unique per goal row)
        // Note: forms.form_id = form_care_plan.id, so we only need care_plan_id
        if (!empty($row['goal_care_plan_ids']) && !empty($record['euuid'])) {
            $goalCarePlanIds = $row['goal_care_plan_ids'];
            $goalIds = explode(',', is_scalar($goalCarePlanIds) ? (string) $goalCarePlanIds : '');
            $goalUuids = [];
            $separator = self::SURROGATE_KEY_SEPARATOR_V2;
            if (intval($creationTimestamp) <= self::V2_TIMESTAMP) {
                $separator = self::SURROGATE_KEY_SEPARATOR_V1;
            }

            // euuid is already a string (converted by OpenEMR's UuidRegistry in parent method)
            $euuidString = $record['euuid'];

            foreach ($goalIds as $carePlanId) {
                $carePlanId = trim($carePlanId);
                if (!empty($carePlanId)) {
                    // Build unique 2-part surrogate key: euuid-SK-care_plan_id
                    // This ensures each goal (each form_care_plan row) gets a unique UUID
                    $goalUuids[] = $euuidString . $separator . $carePlanId;
                }
            }
            $record['related_goal_uuids'] = implode(',', $goalUuids);
        }

        // Extract detail for THIS specific activity only
        $detailKeys = [
            'code',
            'codetext',
            'description',  // ONLY this row's description
            'date',
            'moodCode',
            'note_issues',
            'proposed_date',
            'reason_code',
            'reason_description',
            'reason_date_low',
            'reason_date_high',
            'reason_status'
        ];

        $details = [];
        foreach ($detailKeys as $key) {
            if (isset($record[$key])) {
                $details[$key] = $record[$key];
                unset($record[$key]);
            }
        }

        // Single detail in array (will be aggregated by search method)
        $record['details'] = [$details];

        // Generate surrogate key UUID - euuid is already a string from parent processing
        $record['uuid'] = $this->getSurrogateKeyForRecord($record);

        return $record;
    }
}
