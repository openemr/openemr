<?php

/**
 * Saving a contact's addresses, telecoms and relations only touches that contact's own records
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\ORDataObject\ContactAddress;
use OpenEMR\Services\ContactAddressService;
use OpenEMR\Services\ContactRecordOwnershipException;
use OpenEMR\Services\ContactRelationService;
use OpenEMR\Services\ContactTelecomService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContactRecordOwnershipTest extends TestCase
{
    /** Two owners that no real patient has. */
    private const OWNER_ID = 987654301;
    private const OTHER_ID = 987654302;

    private int $ownContact;
    private int $otherContact;
    private int $ownPerson;
    private int $otherPerson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeTestRows();
        $this->ownContact = $this->insertContact('patient_data', self::OWNER_ID);
        $this->otherContact = $this->insertContact('patient_data', self::OTHER_ID);
        $this->ownPerson = $this->insertPerson('Own');
        $this->otherPerson = $this->insertPerson('Other');
    }

    protected function tearDown(): void
    {
        $this->removeTestRows();
        parent::tearDown();
    }

    #[DataProvider('existingRecordActionProvider')]
    public function testAddressOfAnotherContactIsRefused(string $action): void
    {
        $id = $this->insertAddress($this->otherContact, '1 Other St');
        $before = $this->addressRow($id);

        $this->assertRefused(fn(): array => (new ContactAddressService())->saveAddressesForContact(
            $this->ownContact,
            [$this->addressForm($action, (string) $id)]
        ));

        $this->assertSame($before, $this->addressRow($id));
    }

    #[DataProvider('existingRecordActionProvider')]
    public function testTelecomOfAnotherContactIsRefused(string $action): void
    {
        $id = $this->insertTelecom($this->otherContact, '555-0100');
        $before = $this->row('contact_telecom', $id);

        $this->assertRefused(fn(): array => (new ContactTelecomService())->saveTelecomsForContact(
            $this->ownContact,
            [$this->telecomForm($action, (string) $id)]
        ));

        $this->assertSame($before, $this->row('contact_telecom', $id));
    }

    #[DataProvider('existingRecordActionProvider')]
    public function testRelationOfAnotherContactIsRefused(string $action): void
    {
        $id = $this->insertRelation($this->otherContact, $this->otherPerson);
        $relation = $this->row('contact_relation', $id);
        $person = $this->row('person', $this->otherPerson);

        $this->assertRefused(fn(): array => $this->saveRelation(
            $this->relationForm($action, (string) $id, $this->ownContact, $this->otherPerson)
        ));

        $this->assertSame($relation, $this->row('contact_relation', $id));
        $this->assertSame($person, $this->row('person', $this->otherPerson));
    }

    public function testNothingIsSavedWhenOneOfSeveralAddressesIsRefused(): void
    {
        $own = $this->insertAddress($this->ownContact, '1 Own St');
        $other = $this->insertAddress($this->otherContact, '1 Other St');
        $before = $this->addressRow($own);

        $this->assertRefused(fn(): array => (new ContactAddressService())->saveAddressesForContact(
            $this->ownContact,
            [$this->addressForm('UPDATE', (string) $own), $this->addressForm('UPDATE', (string) $other)]
        ));

        $this->assertSame($before, $this->addressRow($own));
    }

    public function testIdThatOnlyStartsWithAnotherContactsIdIsRefused(): void
    {
        $id = $this->insertAddress($this->otherContact, '1 Other St');
        $before = $this->addressRow($id);

        // MySQL reads "12x" as 12 when it is compared with a number.
        $this->assertRefused(fn(): array => (new ContactAddressService())->saveAddressesForContact(
            $this->ownContact,
            [$this->addressForm('UPDATE', $id . 'x')]
        ));

        $this->assertSame($before, $this->addressRow($id));
    }

    public function testAddedAddressIgnoresASubmittedId(): void
    {
        $id = $this->insertAddress($this->otherContact, '1 Other St');
        $before = $this->addressRow($id);

        (new ContactAddressService())->saveAddressesForContact(
            $this->ownContact,
            [$this->addressForm('ADD', (string) $id)]
        );

        $this->assertSame($before, $this->addressRow($id));
        $this->assertSame(['9 New St'], $this->linesOf($this->ownContact));
    }

    public function testAddedTelecomIgnoresASubmittedId(): void
    {
        $id = $this->insertTelecom($this->otherContact, '555-0100');
        $before = $this->row('contact_telecom', $id);

        (new ContactTelecomService())->saveTelecomsForContact(
            $this->ownContact,
            [$this->telecomForm('ADD', (string) $id)]
        );

        $this->assertSame($before, $this->row('contact_telecom', $id));
        $this->assertSame(1, $this->rowCount('contact_telecom', $this->ownContact));
    }

    public function testRelationIsNotAddedToAnotherContact(): void
    {
        $this->assertRefused(fn(): array => $this->saveRelation(
            $this->relationForm('ADD', '', $this->otherContact, $this->ownPerson)
        ));

        $this->assertSame(0, $this->rowCount('contact_relation', $this->otherContact));
    }

    public function testRelationUpdateCannotNameAnotherPerson(): void
    {
        $id = $this->insertRelation($this->ownContact, $this->ownPerson);
        $person = $this->row('person', $this->otherPerson);

        $this->assertRefused(fn(): array => $this->saveRelation(
            $this->relationForm('UPDATE', (string) $id, $this->ownContact, $this->otherPerson)
        ));

        $this->assertSame($person, $this->row('person', $this->otherPerson));
    }

    public function testRelationUpdateWithoutAnIdLeavesThePersonAlone(): void
    {
        $person = $this->row('person', $this->otherPerson);

        $saved = $this->saveRelation(
            $this->relationForm('UPDATE', '', $this->ownContact, $this->otherPerson)
        );

        $this->assertSame([], $saved);
        $this->assertSame($person, $this->row('person', $this->otherPerson));
    }

    public function testRelatedPersonsAddressMustBelongToThatPerson(): void
    {
        $relation = $this->insertRelation($this->ownContact, $this->ownPerson);
        $address = $this->insertAddress($this->otherContact, '1 Other St');
        $person = $this->row('person', $this->ownPerson);
        $before = $this->addressRow($address);

        $form = $this->relationForm('UPDATE', (string) $relation, $this->ownContact, $this->ownPerson);
        $form['addresses'] = [$this->addressForm('UPDATE', (string) $address)];
        $this->assertRefused(fn(): array => $this->saveRelation($form));

        $this->assertSame($before, $this->addressRow($address));
        $this->assertSame($person, $this->row('person', $this->ownPerson), 'the whole save is undone');
    }

    public function testOwnAddressesCanBeUpdatedAndInactivated(): void
    {
        $update = $this->insertAddress($this->ownContact, '1 Own St');
        $inactivate = $this->insertAddress($this->ownContact, '2 Own St');

        (new ContactAddressService())->saveAddressesForContact($this->ownContact, [
            $this->addressForm('UPDATE', (string) $update),
            $this->addressForm('INACTIVATE', (string) $inactivate),
        ]);

        $this->assertSame('9 New St', $this->addressRow($update)['line1']);
        $this->assertSame('I', $this->addressRow($inactivate)['status']);
        $this->assertSame('2 Own St', $this->addressRow($inactivate)['line1']);
        $this->assertNull($this->row('contact_address', $inactivate)['use'], 'inactivating keeps an empty use empty');
    }

    public function testStoredAddressWithNoUseDoesNotTakeTheDefault(): void
    {
        $this->assertSame(ContactAddress::DEFAULT_USE, (new ContactAddress())->get_use());

        $loaded = new ContactAddress();
        $loaded->populate_array(['use' => null]);
        $this->assertNull($loaded->get_use());
    }

    public function testOwnTelecomsCanBeUpdatedAndInactivated(): void
    {
        $update = $this->insertTelecom($this->ownContact, '555-0100');
        $inactivate = $this->insertTelecom($this->ownContact, '555-0101');

        (new ContactTelecomService())->saveTelecomsForContact($this->ownContact, [
            $this->telecomForm('UPDATE', (string) $update),
            $this->telecomForm('INACTIVATE', (string) $inactivate),
        ]);

        $this->assertSame('555-0199', $this->row('contact_telecom', $update)['value']);
        $this->assertSame('I', $this->row('contact_telecom', $inactivate)['status']);
    }

    public function testOwnRelationCanBeAddedUpdatedAndInactivated(): void
    {
        $this->saveRelation($this->relationForm('ADD', '', $this->ownContact, $this->ownPerson));
        $this->assertSame(1, $this->rowCount('contact_relation', $this->ownContact));

        $id = QueryUtils::fetchSingleValue(
            'SELECT id FROM contact_relation WHERE contact_id = ?',
            'id',
            [$this->ownContact]
        );
        $this->assertIsNumeric($id);

        $this->saveRelation($this->relationForm('UPDATE', (string) $id, $this->ownContact, $this->ownPerson));
        $this->assertSame('New', $this->row('person', $this->ownPerson)['first_name']);

        $this->saveRelation($this->relationForm('INACTIVATE', (string) $id, $this->ownContact, $this->ownPerson));
        $this->assertEquals(0, $this->row('contact_relation', (int) $id)['active']);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function existingRecordActionProvider(): array
    {
        return [
            'update' => ['UPDATE'],
            'inactivate' => ['INACTIVATE'],
            'delete' => ['DELETE'],
            'unchanged' => ['NO CHANGE'],
        ];
    }

    private function assertRefused(\Closure $save): void
    {
        $refused = false;
        try {
            $save();
        } catch (ContactRecordOwnershipException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'the save should be refused');
    }

    /**
     * @param array<string, mixed> $form
     * @return array<mixed>
     */
    private function saveRelation(array $form): array
    {
        return (new ContactRelationService())->saveRelatedPersons('patient_data', self::OWNER_ID, [$form]);
    }

    /**
     * @return array<string, string>
     */
    private function addressForm(string $action, string $id): array
    {
        return [
            'data_action' => $action,
            'contact_address_id' => $id,
            'line_1' => '9 New St',
            'city' => 'Newtown',
            'status' => 'A',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function telecomForm(string $action, string $id): array
    {
        return [
            'data_action' => $action,
            'contact_telecom_id' => $id,
            'value' => '555-0199',
            'rank' => '1',
            'status' => 'A',
            'is_primary' => 'N',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function relationForm(string $action, string $id, int $ownerContact, int $person): array
    {
        return [
            'data_action' => $action,
            'owner_contact_relation_id' => $id,
            'owner_contact_id' => (string) $ownerContact,
            'target_table' => 'person',
            'target_id' => (string) $person,
            'first_name' => 'New',
            'last_name' => 'Ownershiptest',
            'contact_priority' => '1',
            'notes' => 'changed',
        ];
    }

    private function insertContact(string $table, int $id): int
    {
        return $this->insert('INSERT INTO contact (foreign_table_name, foreign_id) VALUES (?, ?)', [$table, $id]);
    }

    private function insertPerson(string $firstName): int
    {
        $sql = 'INSERT INTO person (first_name, last_name) VALUES (?, ?)';
        return $this->insert($sql, [$firstName, 'Ownershiptest']);
    }

    private function insertAddress(int $contact, string $line1): int
    {
        $max = QueryUtils::fetchSingleValue('SELECT MAX(id) AS id FROM addresses', 'id');
        $addressId = (is_numeric($max) ? (int) $max : 0) + 1;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO addresses (id, line1, city) VALUES (?, ?, ?)',
            [$addressId, $line1, 'Oldtown']
        );
        return $this->insert(
            "INSERT INTO contact_address (contact_id, address_id, status) VALUES (?, ?, 'A')",
            [$contact, $addressId]
        );
    }

    private function insertTelecom(int $contact, string $value): int
    {
        $sql = "INSERT INTO contact_telecom (contact_id, `system`, `value`, status) VALUES (?, 'phone', ?, 'A')";
        return $this->insert($sql, [$contact, $value]);
    }

    private function insertRelation(int $contact, int $person): int
    {
        $sql = "INSERT INTO contact_relation (contact_id, target_table, target_id) VALUES (?, 'person', ?)";
        return $this->insert($sql, [$contact, $person]);
    }

    /**
     * @param list<string|int> $binds
     */
    private function insert(string $sql, array $binds): int
    {
        return QueryUtils::sqlInsert($sql, $binds);
    }

    /**
     * @return array<mixed>
     */
    private function row(string $table, int $id): array
    {
        $row = QueryUtils::querySingleRow("SELECT * FROM $table WHERE id = ?", [$id]);
        $this->assertIsArray($row);
        return $row;
    }

    /**
     * @return array<mixed>
     */
    private function addressRow(int $id): array
    {
        $row = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                ca.id,
                ca.contact_id,
                ca.status,
                ca.period_end,
                a.line1,
                a.city
            FROM contact_address ca JOIN addresses a ON a.id = ca.address_id
            WHERE ca.id = ?
            SQL,
            [$id]
        );
        $this->assertIsArray($row);
        return $row;
    }

    /**
     * @return array<mixed>
     */
    private function linesOf(int $contact): array
    {
        return QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT a.line1
            FROM contact_address ca
            JOIN addresses a ON a.id = ca.address_id
            WHERE ca.contact_id = ?
            SQL,
            'line1',
            [$contact]
        );
    }

    private function rowCount(string $table, int $contact): int
    {
        $count = QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM $table WHERE contact_id = ?", 'n', [$contact]);
        $this->assertIsNumeric($count);
        return (int) $count;
    }

    private function removeTestRows(): void
    {
        $contacts = <<<'SQL'
        SELECT id FROM contact
        WHERE
            (foreign_table_name = 'patient_data' AND foreign_id IN (?, ?))
            OR (
                foreign_table_name = 'person' AND foreign_id IN (
                    SELECT id FROM person
                    WHERE last_name = 'Ownershiptest'
                )
            )
        SQL;
        $owners = [self::OWNER_ID, self::OTHER_ID];
        foreach (
            [
                "DELETE FROM addresses WHERE id IN (SELECT address_id FROM contact_address WHERE contact_id IN ($contacts))",
                "DELETE FROM contact_address WHERE contact_id IN ($contacts)",
                "DELETE FROM contact_telecom WHERE contact_id IN ($contacts)",
                "DELETE FROM contact_relation WHERE contact_id IN ($contacts)",
                "DELETE FROM contact WHERE id IN (SELECT id FROM ($contacts) AS doomed)",
            ] as $sql
        ) {
            QueryUtils::sqlStatementThrowException($sql, $owners);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM person WHERE last_name = 'Ownershiptest'");
    }
}
