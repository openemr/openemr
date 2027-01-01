<?php

/**
 * Contact Relation Service - Generic Relationship Management
 * Manages relationships between contacts and other entities
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\ORDataObject\ContactRelation;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\BaseService;
use OpenEMR\Services\ListService;
use OpenEMR\Services\Search\FhirSearchWhereClauseBuilder;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Utils\DateFormatterUtils;
use OpenEMR\Validators\ProcessingResult;

class ContactRelationService extends BaseService
{
    public const TABLE_NAME = 'contact_relation';

    private readonly ListService $listService;

    private readonly ContactService $contactService;

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
        $this->listService = new ListService();
        $this->contactService = new ContactService();
    }

    public function getUuidFields(): array
    {
        return ['uuid', 'puuid', 'person_uuid'];
    }

    /**
     * High-level orchestrator for FHIR RelatedPerson POST. Atomically creates: a `person`
     * row (via PersonService), the related person's `contact` row, telecom + address
     * rows for the new contact, and the contact_relation link to the patient's own contact.
     *
     * Expected $data shape:
     *   - pid (int, required)            patient_data.pid
     *   - relationship (string, required) HL7 v3 RoleCode (MTH/FTH/SPS/etc.) — must match
     *                                     a list_options.option_id under related_person_relationship
     *   - first_name, last_name (one of, required)
     *   - middle_name, gender, birth_date, active (optional)
     *   - telecoms[]  (each: system, use, value)
     *   - addresses[] (each: line1, line2, city, state, postal_code, country, use)
     *
     * @param array<string, mixed> $data
     */
    public function insertRelatedPerson(array $data): ProcessingResult
    {
        $result = new ProcessingResult();

        if (!isset($data['pid']) || !is_numeric($data['pid']) || (int) $data['pid'] <= 0) {
            $result->setValidationMessages(['patient' => 'A resolvable patient reference is required']);
            return $result;
        }
        $relationship = $data['relationship'] ?? null;
        if (!is_string($relationship) || $relationship === '') {
            $result->setValidationMessages(['relationship' => 'relationship code is required']);
            return $result;
        }
        $relationshipError = $this->unknownRelationshipMessage($relationship);
        if ($relationshipError !== null) {
            $result->setValidationMessages(['relationship' => $relationshipError]);
            return $result;
        }
        $firstName = $data['first_name'] ?? '';
        $lastName = $data['last_name'] ?? '';
        if (!is_string($firstName) || !is_string($lastName) || ($firstName === '' && $lastName === '')) {
            $result->setValidationMessages(['name' => 'at least one of first_name/last_name is required']);
            return $result;
        }

        $pid = (int) $data['pid'];
        $rawTelecoms = $data['telecoms'] ?? null;
        $telecoms = is_array($rawTelecoms) ? $rawTelecoms : [];
        $rawAddresses = $data['addresses'] ?? null;
        $addresses = is_array($rawAddresses) ? $rawAddresses : [];

        // PersonService rejects some records on business rules rather than on anything being
        // broken -- its duplicate check (first_name + last_name + birth_date) is the common one.
        // Those come back as validation messages, and the caller has to be able to tell them
        // apart from a genuine failure, or the client gets a 500 for a request it could fix.
        $personValidationMessages = [];

        try {
            $out = QueryUtils::inTransaction(function () use ($pid, $relationship, $data, $telecoms, $addresses, &$personValidationMessages): array {
                $personService = new PersonService();
                $personResult = $personService->create([
                    'first_name' => $data['first_name'] ?? '',
                    'last_name' => $data['last_name'] ?? '',
                    'middle_name' => $data['middle_name'] ?? '',
                    'gender' => $data['gender'] ?? '',
                    'birth_date' => $data['birth_date'] ?? '',
                ]);
                if (!$personResult->isValid() || !$personResult->hasData()) {
                    $messages = $personResult->getValidationMessages();
                    $personValidationMessages = is_array($messages) && $messages !== []
                        ? $messages
                        : ['person' => 'Person could not be created'];
                    // Unwinds the transaction; the messages captured above are what the caller
                    // reports, so this message is never shown to a client.
                    throw new \RuntimeException('Person validation failed');
                }
                $personRows = $personResult->getData();
                $personRow = is_array($personRows) ? ($personRows[0] ?? null) : null;
                $personIdValue = is_array($personRow) ? ($personRow['id'] ?? null) : null;
                if (!is_numeric($personIdValue)) {
                    throw new \RuntimeException('Failed to create person: result carried no id');
                }
                $personId = (int) $personIdValue;

                $targetContact = $this->contactService->getOrCreateForEntity('person', $personId);
                $ownerContact = $this->contactService->getOrCreateForEntity('patient_data', $pid);

                $ownerContactId = $ownerContact->get_id();
                $relation = new ContactRelation();
                $relation->set_contact_id((int) $ownerContactId);
                $relation->set_target_table('person');
                $relation->set_target_id($personId);
                $relation->set_relationship($relationship);
                // RelatedPerson.active is optional; an omitted flag means the relationship is
                // in use. Storing 0 would hide it from the active-filtered reads.
                $relation->set_active(!isset($data['active']) || (bool) $data['active'] ? 1 : 0);
                if (!$relation->persist()) {
                    throw new \RuntimeException('Failed to persist contact_relation');
                }

                $this->writeTelecoms((int) $targetContact->get_id(), $telecoms);
                $this->writeAddresses((int) $targetContact->get_id(), $addresses);

                $personUuidString = $personRow['uuid'] ?? null;
                if (!is_string($personUuidString)) {
                    $bytes = QueryUtils::fetchSingleValue(
                        'SELECT uuid FROM person WHERE id = ?',
                        'uuid',
                        [$personId]
                    );
                    $personUuidString = is_string($bytes) ? UuidRegistry::uuidToString($bytes) : '';
                }

                return [
                    'uuid' => $personUuidString,
                    'person_id' => $personId,
                    'relation_id' => $relation->get_id(),
                ];
            });

            $result->addData($out);
        } catch (SqlQueryException | \RuntimeException | \LogicException $e) {
            if ($personValidationMessages !== []) {
                // A rejected resource, not a server fault. Reporting it as an internal error
                // would answer 500 and hide the reason behind a correlation id.
                $result->setValidationMessages($personValidationMessages);
                return $result;
            }
            $this->getLogger()->error('RelatedPerson insert failed', ['exception' => $e]);
            $result->addInternalError('RelatedPerson could not be created');
        }

        return $result;
    }

    /**
     * High-level orchestrator for FHIR RelatedPerson PUT. Locates the person row by uuid,
     * updates demographics, the relationship code on the contact_relation link, and (FHIR
     * PUT replace semantics) replaces all telecoms and addresses for the related person's
     * contact. Transactional.
     *
     * The owning patient pid MUST be supplied — a single `person` row can be linked to
     * multiple patients via separate `contact_relation` rows, so unscoped updates would
     * leak across patients. The relationship/active update is restricted to the row
     * owned by $ownerPid; demographics on the `person` row itself update once (intentional,
     * since the shared person is the same human regardless of which patient they're related to).
     *
     * @param array<string, mixed> $data
     */
    public function updateRelatedPerson(string $uuid, array $data, int $ownerPid): ProcessingResult
    {
        $result = new ProcessingResult();

        if (!UuidRegistry::isValidStringUUID($uuid)) {
            $result->setValidationMessages(['uuid' => 'invalid uuid format']);
            return $result;
        }
        if ($ownerPid <= 0) {
            $result->setValidationMessages(['patient' => 'A resolvable patient reference is required']);
            return $result;
        }
        $relationshipValue = $data['relationship'] ?? null;
        if (is_string($relationshipValue) && $relationshipValue !== '') {
            $relationshipError = $this->unknownRelationshipMessage($relationshipValue);
            if ($relationshipError !== null) {
                $result->setValidationMessages(['relationship' => $relationshipError]);
                return $result;
            }
        }

        // As on the insert path: a demographics update PersonService rejects on business rules
        // is a rejected resource, not a server fault, and has to be reported as such.
        $personValidationMessages = [];

        // The lookups below hit the database and getOrCreateForEntity() can write, so they
        // sit inside the try alongside the transaction rather than ahead of it.
        try {
            $personIdValue = QueryUtils::fetchSingleValue(
                'SELECT id FROM person WHERE uuid = ?',
                'id',
                [UuidRegistry::uuidToBytes($uuid)]
            );
            if (!is_numeric($personIdValue)) {
                $result->setValidationMessages(['uuid' => 'RelatedPerson not found']);
                return $result;
            }
            $personId = (int) $personIdValue;

            // Resolve the owner's contact id and verify the relationship row exists for
            // *this* patient — if not, treat as not-found (avoids leaking existence of
            // other-patient relationships).
            $ownerContact = $this->contactService->getOrCreateForEntity('patient_data', $ownerPid);
            $ownerContactId = (int) $ownerContact->get_id();
            $relationExists = QueryUtils::fetchSingleValue(
                "SELECT 1 AS x FROM contact_relation "
                . "WHERE target_table = 'person' AND target_id = ? AND contact_id = ?",
                'x',
                [$personId, $ownerContactId]
            );
            if ($relationExists === null) {
                $result->setValidationMessages(['uuid' => 'RelatedPerson not found']);
                return $result;
            }

            QueryUtils::inTransaction(function () use ($personId, $ownerContactId, $uuid, $data, &$personValidationMessages): array {
                $personService = new PersonService();
                $personUpdate = array_filter([
                    'first_name' => $data['first_name'] ?? null,
                    'last_name' => $data['last_name'] ?? null,
                    'middle_name' => $data['middle_name'] ?? null,
                    'gender' => $data['gender'] ?? null,
                    'birth_date' => $data['birth_date'] ?? null,
                ], static fn($v): bool => $v !== null);
                if ($personUpdate !== []) {
                    // The result was previously discarded, so a rejected demographics update
                    // (an invalid gender, a death date before the birth date) was swallowed and
                    // the PUT still answered 200.
                    $personResult = $personService->update($personId, $personUpdate);
                    if (!$personResult->isValid()) {
                        $messages = $personResult->getValidationMessages();
                        $personValidationMessages = is_array($messages) && $messages !== []
                            ? $messages
                            : ['person' => 'Person could not be updated'];
                        throw new \RuntimeException('Person validation failed');
                    }
                }

                $targetContact = $this->contactService->getOrCreateForEntity('person', $personId);

                $relationship = $data['relationship'] ?? null;
                if (is_string($relationship) && $relationship !== '') {
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE contact_relation SET relationship = ? "
                        . "WHERE target_table = 'person' AND target_id = ? AND contact_id = ?",
                        [$relationship, $personId, $ownerContactId]
                    );
                }
                if (isset($data['active'])) {
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE contact_relation SET active = ? "
                        . "WHERE target_table = 'person' AND target_id = ? AND contact_id = ?",
                        [(int) (bool) $data['active'], $personId, $ownerContactId]
                    );
                }

                $telecomsValue = $data['telecoms'] ?? null;
                if (is_array($telecomsValue)) {
                    QueryUtils::sqlStatementThrowException(
                        "DELETE FROM contact_telecom WHERE contact_id = ?",
                        [$targetContact->get_id()]
                    );
                    $this->writeTelecoms((int) $targetContact->get_id(), $telecomsValue);
                }
                $addressesValue = $data['addresses'] ?? null;
                if (is_array($addressesValue)) {
                    $addressIds = QueryUtils::fetchTableColumn(
                        "SELECT address_id FROM contact_address WHERE contact_id = ?",
                        'address_id',
                        [$targetContact->get_id()]
                    );
                    QueryUtils::sqlStatementThrowException(
                        "DELETE FROM contact_address WHERE contact_id = ?",
                        [$targetContact->get_id()]
                    );
                    if ($addressIds !== []) {
                        $placeholders = implode(',', array_fill(0, count($addressIds), '?'));
                        QueryUtils::sqlStatementThrowException(
                            "DELETE FROM addresses WHERE id IN ($placeholders)",
                            $addressIds
                        );
                    }
                    $this->writeAddresses((int) $targetContact->get_id(), $addressesValue);
                }

                return ['uuid' => $uuid, 'person_id' => $personId];
            });
        } catch (SqlQueryException | \RuntimeException | \LogicException $e) {
            if ($personValidationMessages !== []) {
                $result->setValidationMessages($personValidationMessages);
                return $result;
            }
            $this->getLogger()->error('RelatedPerson update failed', ['uuid' => $uuid, 'exception' => $e]);
            $result->addInternalError('RelatedPerson could not be updated');
            return $result;
        }

        // Read the related person back through the search path rather than returning the
        // ids the transaction produced. FhirServiceBase::update() feeds this result
        // straight into parseOpenEMRRecord(), which expects the read-side shape built by
        // getPersonFromRecord() -- uuid, puuid, active, relationship, name, telecom,
        // addresses -- not just the identifiers.
        // Scoped to the owning patient as well as the person: one `person` row can be linked
        // to several patients, and searchPatientRelationships() collapses rows by person_uuid
        // and takes puuid/relationship from the first match -- so an unscoped read-back can
        // hand another patient's puuid to the caller.
        $ownerPatientUuidBytes = QueryUtils::fetchSingleValue(
            'SELECT uuid FROM patient_data WHERE pid = ?',
            'uuid',
            [$ownerPid]
        );
        if (!is_string($ownerPatientUuidBytes)) {
            $result->addInternalError('RelatedPerson could not be read back');
            return $result;
        }

        return $this->searchPatientRelationships([
            'person_uuid' => new TokenSearchField('person_uuid', $uuid, true),
            'puuid' => new TokenSearchField('puuid', UuidRegistry::uuidToString($ownerPatientUuidBytes), true),
        ]);
    }

    /**
     * @param array<mixed> $telecoms
     */
    private function writeTelecoms(int $contactId, array $telecoms): void
    {
        foreach ($telecoms as $telecom) {
            if (!is_array($telecom)) {
                continue;
            }
            $value = $telecom['value'] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO contact_telecom (contact_id, `system`, `use`, `value`, `status`) "
                . "VALUES (?, ?, ?, ?, 'A')",
                [
                    $contactId,
                    $telecom['system'] ?? 'phone',
                    $telecom['use'] ?? 'home',
                    $value,
                ]
            );
        }
    }

    /**
     * @param array<mixed> $addresses
     */
    private function writeAddresses(int $contactId, array $addresses): void
    {
        foreach ($addresses as $address) {
            if (!is_array($address)) {
                continue;
            }
            $line1 = $address['line1'] ?? '';
            $city = $address['city'] ?? '';
            if (!is_string($line1) || !is_string($city) || ($line1 === '' && $city === '')) {
                continue;
            }

            // addresses has no AUTO_INCREMENT (legacy schema); allocate id with
            // duplicate-key retry to close the concurrent-writer race. Proper fix
            // is the AUTO_INCREMENT schema migration tracked separately.
            //
            // The candidate comes from a locking read, not SELECT MAX(id). This runs inside a
            // transaction, where a plain SELECT is a consistent read served from the snapshot
            // taken at its start: two writers would pick the same candidate and keep picking it
            // on every retry, so the retry loop could not converge. ORDER BY id DESC LIMIT 1
            // FOR UPDATE walks the primary key and locks the top row, serialising allocation.
            $newAddressId = null;
            $maxAttempts = 5;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $maxAddressId = QueryUtils::fetchSingleValue(
                    "SELECT id AS m FROM addresses ORDER BY id DESC LIMIT 1 FOR UPDATE",
                    'm',
                    []
                );
                $candidate = (is_numeric($maxAddressId) ? (int) $maxAddressId : 0) + 1;
                try {
                    QueryUtils::sqlStatementThrowException(
                        "INSERT INTO addresses (id, line1, line2, city, state, zip, country) "
                        . "VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [
                            $candidate,
                            $line1,
                            $address['line2'] ?? '',
                            $city,
                            $address['state'] ?? '',
                            $address['postal_code'] ?? '',
                            $address['country'] ?? '',
                        ]
                    );
                    $newAddressId = $candidate;
                    break;
                } catch (SqlQueryException $e) {
                    if (
                        $attempt < $maxAttempts
                        && str_contains($e->sqlError, 'Duplicate entry')
                    ) {
                        continue;
                    }
                    throw $e;
                }
            }
            if ($newAddressId === null) {
                throw new \RuntimeException(
                    'addresses id allocation failed after ' . $maxAttempts . ' attempts'
                );
            }

            QueryUtils::sqlStatementThrowException(
                "INSERT INTO contact_address (contact_id, address_id, `use`, `type`, `status`) "
                . "VALUES (?, ?, ?, ?, 'A')",
                [
                    $contactId,
                    $newAddressId,
                    $address['use'] ?? 'home',
                    $address['type'] ?? 'both',
                ]
            );
        }
    }

    /**
     * Create a new relationship between a contact and another entity
     *
     * @param int $contactId The contact who owns this relationship
     * @param string $targetTable The table of the entity being related to
     * @param int $targetId The ID of the entity being related to
     * @param array $metadata Additional relationship data (relationship, role, etc.)
     */
    public function createRelationship(
        int $contactId,
        string $targetTable,
        int $targetId,
        array $metadata = []
    ): ProcessingResult {
        $processingResult = new ProcessingResult();

        try {
            // Check if relationship already exists
            if ($this->relationshipExists($contactId, $targetTable, $targetId)) {
                $processingResult->addValidationError('relationship', 'Relationship already exists');
                return $processingResult;
            }

            // Create relationship
            $relation = new ContactRelation();
            $relation->set_contact_id($contactId);
            $relation->set_target_table($targetTable);
            $relation->set_target_id($targetId);

            // Populate metadata
            $this->populateRelationFromArray($relation, $metadata);

            if (!$relation->persist()) {
                $processingResult->addInternalError("Failed to create relationship");
                return $processingResult;
            }

            $this->getLogger()->info("Relationship created", [
                'contact_relation_id' => $relation->get_id(),
                'contact_id' => $contactId,
                'target_table' => $targetTable,
                'target_id' => $targetId
            ]);

            $processingResult->addData($relation->toArray());
        } catch (\Throwable $e) {
            $this->getLogger()->error("Error creating relationship", [
                'contact_id' => $contactId,
                'target_table' => $targetTable,
                'target_id' => $targetId,
                'error' => $e->getMessage()
            ]);
            $processingResult->addInternalError($e->getMessage());
        }

        return $processingResult;
    }


    /**
     * Update an existing relationship
     */
    public function updateRelationship(int $relationId, array $data): ProcessingResult
    {
        $processingResult = new ProcessingResult();

        try {
            $relation = new ContactRelation($relationId);

            if (empty($relation->get_id())) {
                $processingResult->addValidationError('id', 'Relationship not found');
                return $processingResult;
            }

            // Populate updated data
            $this->populateRelationFromArray($relation, $data);

            if (!$relation->persist()) {
                $processingResult->addInternalError("Failed to update relationship");
                return $processingResult;
            }

            $this->getLogger()->info("Relationship updated", [
                'contact_relation_id' => $relationId
            ]);

            $processingResult->addData($relation->toArray());
        } catch (\Throwable $e) {
            $this->getLogger()->error("Error updating relationship", [
                'contact_relation_id' => $relationId,
                'error' => $e->getMessage()
            ]);
            $processingResult->addInternalError($e->getMessage());
        }

        return $processingResult;
    }


    /**
     * Deactivate a relationship (soft delete)
     */
    public function deactivateRelationship(int $relationId): ProcessingResult
    {
        $processingResult = new ProcessingResult();

        try {
            $relation = new ContactRelation($relationId);

            if (empty($relation->get_id())) {
                $processingResult->addValidationError('id', 'Relationship not found');
                return $processingResult;
            }

            $relation->set_active(false);
            $relation->set_end_date(new \DateTime());

            if ($relation->persist()) {
                $this->getLogger()->info("Relationship deactivated", [
                    'contact_relation_id' => $relationId
                ]);
                $processingResult->addData($relation->toArray());
            } else {
                $processingResult->addInternalError("Failed to deactivate relationship");
            }
        } catch (\Throwable $e) {
            $this->getLogger()->error("Error deactivating relationship", [
                'contact_relation_id' => $relationId,
                'error' => $e->getMessage()
            ]);
            $processingResult->addInternalError($e->getMessage());
        }

        return $processingResult;
    }


    /**
     * Delete a relationship (hard delete)
     */
    public function deleteRelationship(int $relationId): ProcessingResult
    {
        $processingResult = new ProcessingResult();

        try {
            $sql = "DELETE FROM contact_relation WHERE id = ?";
            QueryUtils::sqlStatementThrowException($sql, [$relationId]);

            $this->getLogger()->info("Relationship deleted", [
                'contact_relation_id' => $relationId
            ]);
            $processingResult->addData([
                'deleted' => true,
                'contact_relation_id' => $relationId
            ]);
        } catch (SqlQueryException $e) {
            $this->getLogger()->error("Error deleting relationship", [
                'contact_relation_id' => $relationId,
                'error' => $e->getMessage()
            ]);
            $processingResult->addInternalError($e->getMessage());
        }

        return $processingResult;
    }


    /**
     * Get all relationships for a contact (FROM the owner's perspective)
     */
    public function getRelationshipsForContact(int $contactId, bool $includeInactive = false): array
    {
        $sql = "SELECT cr.*,
                cr.id as contact_relation_id
                FROM contact_relation cr
                WHERE cr.contact_id = ?";

        if (!$includeInactive) {
            $sql .= " AND cr.active = 1";
        }

        $sql .= " ORDER BY cr.contact_priority ASC, cr.start_date DESC";

        return QueryUtils::fetchRecords($sql, [$contactId]) ?? [];
    }


    /**
     * Get all relationships TO a specific entity (TO the target's perspective)
     * Returns contacts who have relationships pointing TO this entity
     */
    public function getRelationshipsToEntity(
        string $targetTable,
        int $targetId,
        bool $includeInactive = false
    ): array {
        $sql = "SELECT cr.*,
                cr.id as contact_relation_id,
                c.id as contact_id,
                c.foreign_table_name as owner_table,
                c.foreign_id as owner_id,
                FROM contact_relation cr
                JOIN contact c ON c.id = cr.contact_id
                WHERE cr.target_table = ? AND cr.target_id = ?";

        if (!$includeInactive) {
            $sql .= " AND cr.active = 1";
        }

        $sql .= " ORDER BY cr.contact_priority ASC";

        return QueryUtils::fetchRecords($sql, [$targetTable, $targetId]) ?? [];
    }

    /**
     * TODO: @adunsulag should this be moved to its own class? Need to balance cohesion vs single responsibility principles
     *
     * @param array<string, ISearchField> $searchParameters
     */
    public function searchPatientRelationships(array $searchParameters, bool $isAndCondition = true): ProcessingResult
    {
        $processingResult = new ProcessingResult();
        $sql = "SELECT
            puuid
            ,pers.person_uuid
            ,cr.active
            ,lo_relationship.relationship_code
            ,lo_relationship.relationship_code_title
            ,pers.fname
            ,pers.lname
            ,cr.updated_date
            ,ct.telecom_id
            ,ct.telecom_status
            ,ct.telecom_use
            ,ct.telecom_value
            ,ct.telecom_period_start
            ,ct.telecom_period_end
            ,ct.telecom_system
            ,ca.address_id
            ,addr.address_line1
            ,addr.address_line2
            ,addr.address_city
            ,addr.address_state
            ,addr.address_country
            ,addr.address_postal_code
            ,addr.address_postal_code_plus_four
            ,ca.address_period_start
            ,ca.address_period_end
            ,ca.address_type
            ,ca.address_priority
            ,ca.address_use
            ,ca.address_status
        FROM
            -- Address, telecom and the relationship label are LEFT JOINed: none of them is
            -- required to write a RelatedPerson, and as inner joins they made a legally-written
            -- person vanish from its own PUT read-back and from every later GET. The person and
            -- the owning patient stay inner joins -- a row without either is not a RelatedPerson.
            contact_relation cr
            JOIN contact owner_contact ON cr.contact_id = owner_contact.id
            JOIN contact target_contact ON cr.target_id = target_contact.foreign_id
                                                   AND cr.target_table = target_contact.foreign_table_name
            JOIN (
                SELECT
                    uuid AS person_uuid
                    ,id AS person_id
                    ,first_name AS fname
                    ,last_name AS lname
                FROM person
            ) pers ON target_contact.foreign_table_name='person' AND target_contact.foreign_id = pers.person_id
            JOIN (SELECT
                 uuid AS puuid,
                 pid AS patient_id
                 FROM patient_data
             ) pd ON owner_contact.foreign_table_name='patient_data' AND owner_contact.foreign_id = pd.patient_id
            LEFT JOIN (
                SELECT
                    option_id AS relationship_code
                    , title AS relationship_code_title
                FROM list_options WHERE list_id = 'related_person_relationship'
            ) lo_relationship ON cr.relationship = lo_relationship.relationship_code
            LEFT JOIN (
                SELECT
                    contact_id
                    ,address_id
                    ,priority AS address_priority
                    ,type AS address_type
                    ,`use` AS address_use
                    ,`status` AS address_status
                    ,period_start AS address_period_start
                    ,period_end AS address_period_end
                FROM contact_address
            ) ca ON target_contact.id = ca.contact_id
            LEFT JOIN (
                SELECT
                    id AS address_id
                    ,line1 AS address_line1
                    ,line2 AS address_line2
                    ,city AS address_city
                    ,state AS address_state
                    ,zip AS address_postal_code
                    ,plus_four AS address_postal_code_plus_four
                     ,country AS address_country
                 FROM
                    addresses
            ) addr ON addr.address_id = ca.address_id
            LEFT JOIN (
                SELECT
                    id AS telecom_id,
                    contact_id,
                    `use` AS telecom_use,
                    `system` AS telecom_system,
                    `value` AS telecom_value,
                    `status` AS telecom_status,
                    period_start AS telecom_period_start,
                    period_end AS telecom_period_end
                FROM
                    contact_telecom
            ) ct ON target_contact.id = ct.contact_id
        ";

        $fhirWhereClause = FhirSearchWhereClauseBuilder::build($searchParameters, $isAndCondition);
        $sql .= $fhirWhereClause->getFragment();
        $params = $fhirWhereClause->getBoundValues();
        try {
            $records = QueryUtils::fetchRecords($sql, $params) ?? [];
            $indexedResults = [];
            $personByUuids = [];
            foreach ($records as $record) {
                $record = $this->createResultRecordFromDatabaseResult($record);
                $uuid = $record['person_uuid'];
                if (!isset($personByUuids[$uuid])) {
                    $personByUuids[$record['person_uuid']] = $this->getPersonFromRecord($record);
                    $indexedResults[] = $uuid;
                }
                // Guarded because contact_telecom and contact_address are LEFT JOINed: a person
                // with neither comes back as one row with null ids, and keying on null would add
                // an empty-keyed child built from a row that has no telecom or address in it.
                $telecomId = $record['telecom_id'];
                if ($telecomId !== null) {
                    $personByUuids[$uuid]['telecom'][$telecomId] ??= $this->getTelecomFromRecord($record);
                }
                $addressId = $record['address_id'];
                if ($addressId !== null) {
                    $personByUuids[$uuid]['addresses'][$addressId] ??= $this->getAddressFromRecord($record);
                }
            }
            foreach ($indexedResults as $recordUuid) {
                $processingResult->addData($personByUuids[$recordUuid]);
            }
        } catch (\Throwable $e) {
            $this->getLogger()->error("Error searching patient relationships", [
                'error' => $e->getMessage()
            ]);
            $processingResult->addInternalError($e->getMessage());
        }
        return $processingResult;
    }


    /**
     * Get relationships with full details from the target entity (generic for any entity type)
     * Automatically detects the entity table from the contact_relation record and joins to get all details
     *
     * @param int $contactId The contact whose relationships we're querying
     * @param bool $includeInactive Whether to include inactive relationships
     * @return list<array<mixed>> Array of relationships with entity details from all target entity types
     */
    public function getRelationshipsWithDetails(
        int $ownerContactId,
        bool $includeInactive = false
    ): array {
        // Get all relationships with owner entity info from contact table
        $sql = "SELECT cr.*,
                cr.id as owner_contact_relation_id,
                c.id as owner_contact_id,
                c.foreign_table_name as owner_table,
                c.foreign_id as owner_id,
                cr.notes AS relation_notes,
                target_contact.id AS target_contact_id
                FROM contact_relation cr
                JOIN contact c ON c.id = cr.contact_id
                LEFT JOIN contact target_contact ON cr.target_id = target_contact.foreign_id
                                               AND cr.target_table = target_contact.foreign_table_name
                WHERE cr.contact_id = ?";

        $params = [$ownerContactId];

        if (!$includeInactive) {
            $sql .= " AND cr.active = 1";
        }

        $sql .= " ORDER BY cr.contact_priority ASC";

        $relationships = QueryUtils::fetchRecords($sql, $params) ?? [];

        // Now for each relationship, fetch the target entity details
        $results = [];
        foreach ($relationships as $relationship) {
            $targetTable = $relationship['target_table'];
            $targetId = $relationship['target_id'];

            // Validate table name for security
            $validTables = ['person', 'patient_data', 'company', 'users'];
            if (!in_array($targetTable, $validTables)) {
                $this->getLogger()->warning("Skipping invalid target table", [
                    'table' => $targetTable,
                    'contact_id' => $ownerContactId
                ]);
                $results[] = $relationship; // Include without entity details
                continue;
            }

            // Fetch entity details with aliased ID column
            $entitySql = "SELECT *, id as {$targetTable}_id FROM {$targetTable} WHERE id = ?";
            $entityDetails = QueryUtils::querySingleRow($entitySql, [$targetId]);

            // Merge relationship data with entity details
            if ($entityDetails) {
                unset($entityDetails['active']);
                $results[] = array_merge($relationship, $entityDetails);
            } else {
                $results[] = $relationship; // Include without entity details if entity not found
            }
        }

        return $results;
    }


    /**
     * Get bidirectional relationships between two entities
     *
     * @param string $targetTable2
     * @param int $targetId2
     */
    public function getBidirectionalRelationships(
        int $contactId1,
        int $contactId2,
        bool $includeInactive = false
    ): array {
        // Get relationships in both directions

        $forward = $this->getRelationshipBetween($contactId1, $contactId2, $includeInactive);

        $backward = $this->getRelationshipBetween($contactId2, $contactId1, $includeInactive);

        return [
            'forward' => $forward,
            'backward' => $backward
        ];
    }


    /**
     * Get specific relationship between two entities
     *
     * @param string $targetTable
     */
    public function getRelationshipBetween(
        int $contactId,
        int $targetId,
        bool $includeInactive = false
    ): array {
        $sql = "SELECT cr.*,
                cr.id as contact_relation_id
                FROM contact_relation cr
                INNER JOIN contact c ON c.foreign_table_name = cr.target_table
                                    AND c.foreign_id = cr.target_id
                WHERE cr.contact_id = ?
                AND c.id = ?";

        if (!$includeInactive) {
            $sql .= " AND cr.active = 1";
        }

        return QueryUtils::fetchRecords($sql, [$contactId, $targetId]) ?? [];
    }


    /**
     * Get relationships by type (person-to-patient, person-to-person, etc.)
     *
     * @param string $ownerTable (e.g., 'person', 'patient_data')
     */
    public function getRelationshipsByEntityTypes(
        string $ownerTable,
        string $targetTable,
        array $filters = []
    ): array {
        $sql = "SELECT cr.*,
                cr.id as contact_relation_id,
                c.id as contact_id,
                c.foreign_table_name as owner_table,
                c.foreign_id as owner_id
                FROM contact_relation cr
                JOIN contact c ON c.id = cr.contact_id
                WHERE c.foreign_table_name = ?
                AND cr.target_table = ?";

        $params = [$ownerTable, $targetTable];

        // Apply filters
        if (!empty($filters['active'])) {
            $sql .= " AND cr.active = ?";
            $params[] = $filters['active'];
        }

        if (!empty($filters['relationship'])) {
            $sql .= " AND cr.relationship = ?";
            $params[] = $filters['relationship'];
        }

        if (!empty($filters['role'])) {
            $sql .= " AND cr.role = ?";
            $params[] = $filters['role'];
        }

        if (isset($filters['is_emergency_contact'])) {
            $sql .= " AND cr.is_emergency_contact = ?";
            $params[] = $filters['is_emergency_contact'];
        }

        if (isset($filters['is_primary_contact'])) {
            $sql .= " AND cr.is_primary_contact = ?";
            $params[] = $filters['is_primary_contact'];
        }

        $sql .= " ORDER BY cr.contact_priority ASC";

        return QueryUtils::fetchRecords($sql, $params) ?? [];
    }


    /**
     * Check if a relationship already exists
     *
     * @param int $contactId - Owner contact ID
     * @param string $targetTable - Target entity table
     * @param int $targetId - Target entity ID
     */
    public function relationshipExists(int $ownerContactId, string $targetTable, int $targetId): bool
    {
        $sql = "SELECT id
                FROM contact_relation
                WHERE contact_id = ?
                AND target_table = ?
                AND target_id = ?
                AND active = 1
                LIMIT 1";

        $result = QueryUtils::querySingleRow($sql, [$ownerContactId, $targetTable, $targetId]);
        return !empty($result);
    }


    /**
     * Rejects a relationship code that is not in the `related_person_relationship` list.
     *
     * contact_relation.relationship is free text, and the read path joins it to list_options to
     * label it. An unlisted value therefore stored fine and then made the row unreadable, so the
     * write is refused up front instead.
     *
     * @return string|null The validation message, or null when the code is valid
     */
    private function unknownRelationshipMessage(string $relationship): ?string
    {
        $valid = $this->getValidRelationshipTypes();
        if (array_key_exists($relationship, $valid)) {
            return null;
        }

        return 'Unknown relationship code "' . $relationship . '"; expected one of: '
            . implode(', ', array_keys($valid));
    }

    /**
     * Get valid relationship types from list options
     */
    public function getValidRelationshipTypes(): array
    {
        static $relationships = null;

        if ($relationships === null) {
            $list = $this->listService->getOptionsByListName('related_person_relationship');
            $relationships = array_reduce($list, function (array $map, array $item): array {
                $map[$item['option_id']] = $item['title'];
                return $map;
            }, []);
        }

        return $relationships;
    }


    /**
     * Get valid role types from list options
     */
    public function getValidRoleTypes(): array
    {
        static $roles = null;

        if ($roles === null) {
            $list = $this->listService->getOptionsByListName('related_person_role');
            $roles = array_reduce($list, function (array $map, array $item): array {
                $map[$item['option_id']] = $item['title'];
                return $map;
            }, []);
        }

        return $roles;
    }


    /**
     * Transfer all relationships from one contact to another
     */
    public function transferRelationships(
        int $sourceContactId,
        int $destinationContactId
    ): ProcessingResult {
        $processingResult = new ProcessingResult();

        try {
            $sql = "UPDATE contact_relation SET contact_id = ? WHERE contact_id = ?";
            QueryUtils::sqlStatementThrowException($sql, [$destinationContactId, $sourceContactId]);

            $this->getLogger()->info("Relationships transferred", [
                'source_contact_id' => $sourceContactId,
                'destination_contact_id' => $destinationContactId
            ]);

            $processingResult->addData([
                'transferred' => true,
                'source_contact_id' => $sourceContactId,
                'destination_contact_id' => $destinationContactId
            ]);
        } catch (SqlQueryException $e) {
            $this->getLogger()->error("Error transferring relationships", [
                'error' => $e->getMessage()
            ]);
            $processingResult->addInternalError($e->getMessage());
        }

        return $processingResult;
    }


    /**
     * Get emergency contacts for an entity
     */
    public function getEmergencyContacts(string $foreignTable, int $foreignId): array
    {
        $sql = "SELECT cr.*, c.foreign_table_name, c.foreign_id,
                CASE
                    WHEN c.foreign_table_name = 'person' THEN
                        (SELECT CONCAT(p.first_name, ' ', p.last_name) FROM person p WHERE p.id = c.foreign_id)
                    ELSE 'Unknown'
                END as contact_name
                FROM contact_relation cr
                JOIN contact c ON c.id = cr.contact_id
                WHERE cr.target_table = ?
                AND cr.target_id = ?
                AND cr.is_emergency_contact = 1
                AND cr.active = 1
                ORDER BY cr.contact_priority ASC";

        return QueryUtils::fetchRecords($sql, [$foreignTable, $foreignId]) ?? [];
    }


    /**
     * Get or create a person record for a patient
     * If patient already has a linked person, return that person's ID
     * If not, create a new person from patient demographics and link them
     *
     * @param int $patientId The patient_data.id
     * @return int The person.id
     */
    private function getOrCreatePersonForPatient(int $patientId): int
    {
        $linkService = new PersonPatientLinkService();
        $personService = new PersonService();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        // Check if patient already has a linked person
        $existingPerson = $linkService->getPersonForPatient($patientId);

        if ($existingPerson) {
            $this->getLogger()->debug("Patient already has linked person", [
                'patient_id' => $patientId,
                'person_id' => $existingPerson['id']
            ]);
            return (int)$existingPerson['id'];
        }

        // Get patient demographics
        $patient = QueryUtils::querySingleRow("SELECT * FROM patient_data WHERE id = ?", [$patientId]);

        if (!$patient) {
            throw new \RuntimeException("Patient not found: $patientId");
        }

        // Create person from patient demographics
        $personData = [
            'first_name' => $patient['fname'] ?? '',
            'last_name' => $patient['lname'] ?? '',
            'middle_name' => $patient['mname'] ?? '',
            'title' => $patient['title'] ?? '',
            'suffix' => $patient['suffix'] ?? '',
            // birth date is expected to be in the format the frontend entered it so we have to convert it to an OpenEMR date
            'birth_date' => DateFormatterUtils::oeFormatShortDate($patient['DOB'] ?? ''),
            'gender' => $patient['sex'] ?? '',
            'ssn' => $patient['ss'] ?? '',
            'email_direct' => $patient['email_direct'] ?? '',
            'phone_contact' => $patient['phone_contact'] ?? '',
            'notes' => "Auto-created from patient PID: " . ($patient['pid'] ?? $patientId)
        ];

        $result = $personService->create($personData);

        if (!$result->hasData()) {
            throw new \RuntimeException("Failed to create person for patient: $patientId");
        }

        // getData() returns an array of items, get the first one
        $personData = $result->getData()[0] ?? $result->getData();
        if (empty($personData['id'])) {
            throw new \RuntimeException("Failed to create person for patient: no ID returned");
        }

        $personId = $personData['id'];

        // Link the person to the patient
        $linkResult = $linkService->linkPersonToPatient(
            $personId,
            $patientId,
            $session->get('authUserID'),
            'auto_created_for_relationship',
            'Auto-created when adding relationship to existing patient'
        );

        if (!$linkResult->hasData()) {
            throw new \RuntimeException("Failed to link person to patient: person=$personId, patient=$patientId");
        }

        $this->getLogger()->info("Created and linked person for patient", [
            'patient_id' => $patientId,
            'patient_pid' => $patient['pid'] ?? 'unknown',
            'person_id' => $personId
        ]);

        return $personId;
    }


    /**
     * Batch save relationships from form data (for LBF relation datatype)
     *
     * @param string $ownerTable The table that owns these relationships
     * @param int $ownerId The ID in that table
     * @param array $relatedPersonData Array of relationship data from form
     * @return array Array of saved relationship records
     * @throws ContactRecordOwnershipException when a submitted relation belongs to a different contact or person
     * @throws \RuntimeException when a relation or its person could not be stored; none of the relations are saved
     */
    public function saveRelatedPersons(
        string $ownerTable,
        int $ownerId,
        array $relatedPersonData
    ): array {
        return QueryUtils::inTransaction(function () use ($ownerTable, $ownerId, $relatedPersonData): array {
            $this->getLogger()->debug("Batch saving relationships", [
                'owner_table' => $ownerTable,
                'owner_id' => $ownerId,
                'related_person_data' => $relatedPersonData
            ]);

            $savedRecords = [];

            if ($relatedPersonData === []) {
                return $savedRecords;
            }

            // Iterate through array of RelatedPerson objects
            try {
                $expectedContactId = $this->contactService->getOrCreateForEntity($ownerTable, $ownerId)->get_id()
                    ?? throw new \RuntimeException('The owner of the relations has no contact');
                (new ContactRecordOwnership())->assertOwned(
                    ContactRecordTable::Relation,
                    $expectedContactId,
                    $relatedPersonData
                );

                foreach ($relatedPersonData as $index => $relatedPerson) {
                    $action = $relatedPerson['data_action'] ?? '';

                    if (empty($action)) {
                        continue;
                    }

                    $owner_contact_relation_id = $relatedPerson['owner_contact_relation_id'] ?? null;

                    // Handle INACTIVATE/DELETE
                    if ($action == 'INACTIVATE' || $action == 'DELETE') {
                        if (!empty($owner_contact_relation_id)) {
                            $result = $this->deactivateRelationship($owner_contact_relation_id);
                            $this->assertStored($result);
                            if ($result->hasData()) {
                                $savedRecords[] = $result->getData()[0];
                            }
                        }
                        continue;
                    }

                    // Handle ADD and UPDATE
                    $ownerContactId = $relatedPerson['owner_contact_id'] ?? null;

                    if (empty($ownerContactId)) {
                        $this->getLogger()->warning("Missing contact_id for relation", [
                            'index' => $index
                        ]);
                        continue;
                    }
                    if (!is_numeric($ownerContactId) || (int) $ownerContactId !== $expectedContactId) {
                        throw new ContactRecordOwnershipException('A relation was submitted for a different contact');
                    }

                    // Get target table and ID
                    $targetTable = $relatedPerson['target_table'] ?? 'person';
                    $targetId = $relatedPerson['target_id'] ?? null;

                    if (empty($targetId)) {
                        $this->getLogger()->warning("Missing target ID for relation", [
                            'index' => $index,
                            'target_table' => $targetTable
                        ]);
                        continue;
                    }
                    $targetId = (int)$targetId;

                    // If target is a patient, get or create their person record
                    if ($targetTable === 'patient_data') {
                        $originalPatientId = $targetId;
                        $targetPersonId = $this->getOrCreatePersonForPatient($targetId);
                        $targetTable = 'person';
                        $targetId = $targetPersonId;

                        $this->getLogger()->debug("Resolved patient to person", [
                            'patient_id' => $originalPatientId,
                            'person_id' => $targetPersonId
                        ]);
                    } else {
                        // Target is already a person
                        $targetTable = 'person';
                    }

                    if ($action !== 'ADD') {
                        if (empty($owner_contact_relation_id) || !is_numeric($owner_contact_relation_id)) {
                            $this->getLogger()->warning("Missing relation_id for UPDATE", [
                                'index' => $index
                            ]);
                            continue;
                        }
                        // The edit changes the related person too, so it must be the relation's own.
                        $relation = new ContactRelation((int) $owner_contact_relation_id);
                        if ($relation->get_target_table() !== 'person' || $relation->get_target_id() !== $targetId) {
                            throw new ContactRecordOwnershipException('A relation was submitted for a different person');
                        }
                    }

                    $person_metadata = [
                        'first_name' => $relatedPerson['first_name'] ?? '',
                        'middle_name' => $relatedPerson['middle_name'] ?? '',
                        'last_name' => $relatedPerson['last_name'] ?? '',
                        'gender' => $relatedPerson['gender'] ?? '',
                        'birth_date' => $relatedPerson['birth_date'] ?? ''
                    ];

                    if ($action == 'UPDATE') {
                        if (empty($targetId)) {
                            $this->getLogger()->warning("Missing person_id for UPDATE", [
                                'index' => $index
                            ]);
                            continue;
                        }

                        // UPDATE
                        $personService = new PersonService();
                        $personResult = $personService->update($targetId, $person_metadata);
                        if (!$personResult->isValid()) {
                            throw new \RuntimeException("A related person's details were rejected");
                        }
                        $this->assertStored($personResult);
                    }

                    $contact_relation_metadata = [
                        'relationship' => $relatedPerson['relationship'] ?? '',
                        'role' => $relatedPerson['role'] ?? '',
                        'contact_priority' => $relatedPerson['contact_priority'] ?? 1,
                        'is_primary_contact' => $relatedPerson['is_primary_contact'] ?? false,
                        'is_emergency_contact' => $relatedPerson['is_emergency_contact'] ?? false,
                        'can_make_medical_decisions' => $relatedPerson['can_make_medical_decisions'] ?? false,
                        'can_receive_medical_info' => $relatedPerson['can_receive_medical_info'] ?? false,
                        'start_date' => $relatedPerson['start_date'] ?? '',
                        'end_date' => $relatedPerson['end_date'] ?? '',
                        'notes' => $relatedPerson['notes'] ?? '',
                        'active' => $relatedPerson['active'] ?? true
                    ];

                    if ($action == 'ADD') {
                        // For ADD, we need to create relationship to target person
                        // createRelationship expects: contactId, targetTable, targetId
                        $result = $this->createRelationship($expectedContactId, $targetTable, $targetId, $contact_relation_metadata);
                    } else { // UPDATE
                        $result = $this->updateRelationship((int) $owner_contact_relation_id, $contact_relation_metadata);
                    }
                    $this->assertStored($result);

                    if ($result->hasData()) {
                        $savedRecords[] = $result->getData()[0];
                    }

                    // now we need to go through and save the phone number and address information for the connected
                    // relationship
                    if (!empty($relatedPerson['telecoms'])) {
                        $contact = $this->contactService->getOrCreateForEntity('person', $targetId);
                        $telecomService = new ContactTelecomService();
                        $telecoms = $relatedPerson['telecoms'] ?? [];
                        $telecomService->saveTelecomsForContact($contact->get_id(), $telecoms);
                    }

                    if (!empty($relatedPerson['addresses'])) {
                        $contact = $this->contactService->getOrCreateForEntity('person', $targetId);
                        $addressService = new ContactAddressService();
                        $addresses = $relatedPerson['addresses'] ?? [];
                        $addressService->saveAddressesForContact($contact->get_id(), $addresses);
                    }
                }

                return $savedRecords;
            } catch (\Throwable $e) {
                $this->getLogger()->error("Error batch saving relationships", [
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }


    /**
     * Turn a reported storage failure into an exception, so the surrounding transaction rolls back.
     *
     * Validation messages are not failures here: a relation that already exists is left as it is.
     */
    private function assertStored(ProcessingResult $result): void
    {
        if ($result->hasInternalErrors()) {
            throw new \RuntimeException('A related person could not be saved');
        }
    }

    /**
     * Populate ContactRelation object from array data
     */
    private function populateRelationFromArray(ContactRelation $relation, array $data): void
    {
        if (isset($data['relationship'])) {
            $relation->set_relationship($data['relationship']);
        }
        if (isset($data['role'])) {
            $relation->set_role($data['role']);
        }
        if (isset($data['contact_priority'])) {
            $relation->set_contact_priority($data['contact_priority']);
        }
        if (isset($data['is_primary_contact'])) {
            $relation->set_is_primary_contact($data['is_primary_contact']);
        }
        if (isset($data['is_emergency_contact'])) {
            $relation->set_is_emergency_contact($data['is_emergency_contact']);
        }
        if (isset($data['can_make_medical_decisions'])) {
            $relation->set_can_make_medical_decisions($data['can_make_medical_decisions']);
        }
        if (isset($data['can_receive_medical_info'])) {
            $relation->set_can_receive_medical_info($data['can_receive_medical_info']);
        }

        // Convert start_date using DateFormatterUtils to handle different date formats
        // Handle empty strings by setting to null
        if (isset($data['start_date'])) {
            if (!empty($data['start_date'])) {
                $startDate = DateFormatterUtils::dateStringToDateTime($data['start_date']);
                if ($startDate !== false) {
                    $relation->set_start_date($startDate);
                } else {
                    $this->getLogger()->warning("Invalid start_date format", [
                        'start_date' => $data['start_date']
                    ]);
                }
            } else {
                // Empty string means clear the date
                $relation->set_start_date(null);
            }
        }

        // Convert end_date using DateFormatterUtils to handle different date formats
        // Handle empty strings by setting to null
        if (isset($data['end_date'])) {
            if (!empty($data['end_date'])) {
                $endDate = DateFormatterUtils::dateStringToDateTime($data['end_date']);
                if ($endDate !== false) {
                    $relation->set_end_date($endDate);
                } else {
                    $this->getLogger()->warning("Invalid end_date format", [
                        'end_date' => $data['end_date']
                    ]);
                }
            } else {
                // Empty string means clear the date
                $relation->set_end_date(null);
            }
        }

        if (isset($data['notes'])) {
            $relation->set_notes($data['notes']);
        }
        if (isset($data['active'])) {
            $relation->set_active($data['active']);
        }
    }


    /**
     * Get statistics about relationships
     */
    public function getStatistics(): array
    {
        $stats = [];

        // Total relationships
        $sql = "SELECT COUNT(*) as total FROM contact_relation WHERE active = 1";
        $result = QueryUtils::querySingleRow($sql, []);
        $stats['total_active'] = (int)$result['total'];

        // By entity type
        $sql = "SELECT c.foreign_table_name, COUNT(*) as count
                FROM contact_relation cr
                JOIN contact c ON c.id = cr.contact_id
                WHERE cr.active = 1
                GROUP BY c.foreign_table_name";
        $results = QueryUtils::fetchRecords($sql, []) ?? [];

        $stats['by_contact_type'] = [];
        foreach ($results as $row) {
            $stats['by_contact_type'][$row['foreign_table_name']] = (int)$row['count'];
        }

        // Emergency contacts
        $sql = "SELECT COUNT(*) as count FROM contact_relation
                WHERE is_emergency_contact = 1 AND active = 1";
        $result = QueryUtils::querySingleRow($sql, []);
        $stats['emergency_contacts'] = (int)$result['count'];

        return $stats;
    }

    protected function getPersonFromRecord(array $record): array
    {
        /**
         * puuid
         * ,pers.person_uuid
         * ,cr.active
         * ,lo_relationship.relationship_code
         * ,pers.fname
         * ,pers.lname
         * ,cr.updated_date
         */
        return [
            'uuid' => $record['person_uuid'],
            'puuid' => $record['puuid'],
            'active' => $record['active'],
            'relationship_code' => $record['relationship_code'],
            'relationship_code_title' => $record['relationship_code_title'],
            'fname' => $record['fname'],
            'lname' => $record['lname']
        ];
    }

    protected function getTelecomFromRecord(array $record): array
    {
        return [
            'telecom_id' => $record['telecom_id'],
            'use' => $record['telecom_use'],
            'system' => $record['telecom_system'],
            'value' => $record['telecom_value'],
            'status' => $record['telecom_status']
        ];
    }

    protected function getAddressFromRecord(array $record): array
    {
        return [
            'address_id' => $record['address_id'],
            'line1' => $record['address_line1'],
            'line2' => $record['address_line2'],
            'city' => $record['address_city'],
            'state' => $record['address_state'],
            'postal_code' => $record['address_postal_code'],
            'postal_code_plus_four' => $record['address_postal_code_plus_four'],
            'country' => $record['address_country'],
            'priority' => $record['address_priority'],
            'type' => $record['address_type'],
            'period_start' => $record['address_period_start'],
            'period_end' => $record['address_period_end'],
            'use' => $record['address_use'],
            'status' => $record['address_status']
        ];
    }
}
