<?php

/**
 * Saving related persons reports a relation it could not store, and saves none of them
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\ContactRelationService;
use PHPUnit\Framework\TestCase;

final class ContactRelationStorageFailureTest extends TestCase
{
    /** An owner that no real patient has. */
    private const OWNER_ID = 987654303;

    private int $contact;
    private int $firstPerson;
    private int $secondPerson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeTestRows();
        $this->contact = QueryUtils::sqlInsert(
            'INSERT INTO contact (foreign_table_name, foreign_id) VALUES (?, ?)',
            ['patient_data', self::OWNER_ID]
        );
        $this->firstPerson = $this->insertPerson('First');
        $this->secondPerson = $this->insertPerson('Second');
    }

    protected function tearDown(): void
    {
        $this->removeTestRows();
        parent::tearDown();
    }

    public function testARelationThatCannotBeAddedUndoesTheWholeSave(): void
    {
        $this->assertNotStored([
            $this->relationForm('ADD', $this->firstPerson),
            // The role is longer than a relation accepts.
            ['role' => str_repeat('x', 1000)] + $this->relationForm('ADD', $this->secondPerson),
        ]);

        $this->assertSame(0, $this->relationCount());
    }

    public function testARelationThatCannotBeUpdatedLeavesThePersonUnchanged(): void
    {
        $relation = QueryUtils::sqlInsert(
            "INSERT INTO contact_relation (contact_id, target_table, target_id) VALUES (?, 'person', ?)",
            [$this->contact, $this->firstPerson]
        );

        $this->assertNotStored([
            [
                'role' => str_repeat('x', 1000),
                'owner_contact_relation_id' => (string) $relation,
            ] + $this->relationForm('UPDATE', $this->firstPerson),
        ]);

        $this->assertSame('First', $this->firstName($this->firstPerson));
    }

    public function testARejectedPersonLeavesTheRelationUnchanged(): void
    {
        $relation = QueryUtils::sqlInsert(
            "INSERT INTO contact_relation (contact_id, target_table, target_id, role) VALUES (?, 'person', ?, 'before')",
            [$this->contact, $this->firstPerson]
        );

        $this->assertNotStored([
            [
                'role' => 'after',
                'owner_contact_relation_id' => (string) $relation,
                // A person can't be born in the future.
                'birth_date' => '2999-01-01',
            ] + $this->relationForm('UPDATE', $this->firstPerson),
        ]);

        $this->assertSame('First', $this->firstName($this->firstPerson));
        $this->assertSame(
            'before',
            QueryUtils::fetchSingleValue('SELECT role FROM contact_relation WHERE id = ?', 'role', [$relation])
        );
    }

    public function testAPatientWhoCannotBeRelatedIsReported(): void
    {
        $this->assertNotStored([
            $this->relationForm('ADD', $this->firstPerson),
            // No patient has this id.
            ['target_table' => 'patient_data'] + $this->relationForm('ADD', self::OWNER_ID),
        ]);

        $this->assertSame(0, $this->relationCount());
    }

    /**
     * @param list<array<string, string>> $forms
     */
    private function assertNotStored(array $forms): void
    {
        $failed = false;
        try {
            (new ContactRelationService())->saveRelatedPersons('patient_data', self::OWNER_ID, $forms);
        } catch (\RuntimeException) {
            $failed = true;
        }
        $this->assertTrue($failed, 'the save should report the failure');
    }

    /**
     * @return array<string, string>
     */
    private function relationForm(string $action, int $target): array
    {
        return [
            'data_action' => $action,
            'owner_contact_id' => (string) $this->contact,
            'target_table' => 'person',
            'target_id' => (string) $target,
            'first_name' => 'Changed',
            'last_name' => 'Storagefailuretest',
            'contact_priority' => '1',
        ];
    }

    private function insertPerson(string $firstName): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO person (first_name, last_name) VALUES (?, ?)',
            [$firstName, 'Storagefailuretest']
        );
    }

    private function firstName(int $person): mixed
    {
        return QueryUtils::fetchSingleValue('SELECT first_name FROM person WHERE id = ?', 'first_name', [$person]);
    }

    private function relationCount(): int
    {
        $count = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM contact_relation WHERE contact_id = ?',
            'n',
            [$this->contact]
        );
        $this->assertIsNumeric($count);
        return (int) $count;
    }

    private function removeTestRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE FROM contact_relation
            WHERE
                contact_id IN (
                    SELECT id FROM contact
                    WHERE foreign_table_name = 'patient_data' AND foreign_id = ?
                )
            SQL,
            [self::OWNER_ID]
        );
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM contact WHERE foreign_table_name = 'patient_data' AND foreign_id = ?",
            [self::OWNER_ID]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM person WHERE last_name = 'Storagefailuretest'");
    }
}
