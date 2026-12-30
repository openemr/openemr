<?php

/**
 * Isolated tests for AddressBookReferrerFields.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\AddressBookReferrerFields;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class AddressBookReferrerFieldsIsolatedTest extends TestCase
{
    /**
     * A site that has not finished its upgrade has no stored value, and the
     * rule must not turn on there.
     */
    public function testNpiIsRequiredOnlyWhenTheSettingIsStoredOn(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->remove('addrbook_require_npi');

        try {
            $this->assertFalse(AddressBookReferrerFields::npiRequired());

            $globals->set('addrbook_require_npi', '0');
            $this->assertFalse(AddressBookReferrerFields::npiRequired());

            $globals->set('addrbook_require_npi', '1');
            $this->assertTrue(AddressBookReferrerFields::npiRequired());
        } finally {
            $globals->remove('addrbook_require_npi');
        }
    }

    /**
     * Local login users and company types skip the referring-provider save guard.
     */
    public function testLocalUsersAndCompaniesSkipTheGuard(): void
    {
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('admin', '1', 'external_provider'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('admin', '1', 'spe'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('admin', AddressBookReferrerFields::rowText('1e3'), 'external_provider'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', '3', 'external_provider'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', AddressBookReferrerFields::rowText(3), 'external_provider'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', AddressBookReferrerFields::rowText(3.0), 'external_provider'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', '1'));
        $this->assertTrue(AddressBookReferrerFields::isExternalPerson('', '1', 'external_provider'));
        $this->assertTrue(AddressBookReferrerFields::isExternalPerson('', '2', 'spe'));
        $this->assertTrue(AddressBookReferrerFields::isExternalPerson('', '1', 'EXTERNAL_PROVIDER'));
        $this->assertTrue(AddressBookReferrerFields::isExternalPerson('', '2', 'SPE'));
        $this->assertTrue(AddressBookReferrerFields::isExternalPerson('', '1', 'External_Provider'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', '1', 'oth'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', '2', 'ccda'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', '1', 'external_org'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', '4', 'emr_direct'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', AddressBookReferrerFields::rowText(4), 'spe'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', AddressBookReferrerFields::rowText(4.0), 'spe'));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson('', ''));
        $this->assertFalse(AddressBookReferrerFields::isExternalPerson(AddressBookReferrerFields::rowText(null), '2'));
    }

    /**
     * NPI checks use ValidationUtils::isValidNPI (Luhn), not a 10-digit shape.
     */
    public function testNpiUsesValidationUtils(): void
    {
        $this->assertTrue(AddressBookReferrerFields::npiIsValid('1234567893'));
        $this->assertTrue(AddressBookReferrerFields::npiIsValid('1245319599'));
        $this->assertTrue(AddressBookReferrerFields::npiIsValid(' 1003000126'));
        $this->assertFalse(AddressBookReferrerFields::npiIsValid('1234567890'));
        $this->assertFalse(AddressBookReferrerFields::npiIsValid('123456789'));
        $this->assertFalse(AddressBookReferrerFields::npiIsValid('12345678901'));
        $this->assertFalse(AddressBookReferrerFields::npiIsValid('123456789a'));
        $this->assertFalse(AddressBookReferrerFields::npiIsValid(''));
        $this->assertFalse(AddressBookReferrerFields::npiIsValid(AddressBookReferrerFields::rowText(null)));
    }

    /**
     * Street, city, state, and postal code are all required.
     */
    public function testMailingAddressNeedsEveryLine(): void
    {
        $this->assertTrue(
            AddressBookReferrerFields::mailingAddressComplete('1 Main', 'Fargo', 'ND', '58103')
        );
        $this->assertFalse(
            AddressBookReferrerFields::mailingAddressComplete('', 'Fargo', 'ND', '58103')
        );
        $this->assertFalse(
            AddressBookReferrerFields::mailingAddressComplete('1 Main', '', 'ND', '58103')
        );
        $this->assertFalse(
            AddressBookReferrerFields::mailingAddressComplete('1 Main', 'Fargo', '', '58103')
        );
        $this->assertFalse(
            AddressBookReferrerFields::mailingAddressComplete('1 Main', 'Fargo', 'ND', '')
        );
    }

    /**
     * A save needs both a valid NPI and a complete mailing address.
     */
    public function testSaveAllowedRequiresNpiAndAddress(): void
    {
        $this->assertTrue(AddressBookReferrerFields::saveAllowed(
            '1234567893',
            '1 Main',
            'Fargo',
            'ND',
            '58103'
        ));
        $this->assertFalse(AddressBookReferrerFields::saveAllowed(
            '1234567890',
            '1 Main',
            'Fargo',
            'ND',
            '58103'
        ));
        $this->assertFalse(AddressBookReferrerFields::saveAllowed(
            '1234567893',
            '',
            'Fargo',
            'ND',
            '58103'
        ));
        $this->assertTrue(AddressBookReferrerFields::saveAllowed(
            'not-an-npi',
            '1 Main',
            'Fargo',
            'ND',
            '58103',
            false
        ));
        $this->assertTrue(AddressBookReferrerFields::saveAllowed(
            'not-an-npi',
            '',
            'Fargo',
            'ND',
            '58103',
            false
        ));
    }

    public function testListFlagsEmptyNpiNotInvalidFormat(): void
    {
        $this->assertTrue(AddressBookReferrerFields::npiMissingOnList(''));
        $this->assertTrue(AddressBookReferrerFields::npiMissingOnList(AddressBookReferrerFields::rowText(null)));
        $this->assertFalse(AddressBookReferrerFields::npiMissingOnList('123'));
        $this->assertFalse(AddressBookReferrerFields::npiMissingOnList('1234567890'));
    }

    /**
     * asString trims a posted string. A database cell is narrowed first.
     */
    public function testAsStringTrimsPostedText(): void
    {
        $this->assertSame('', AddressBookReferrerFields::rowText(null));
        $this->assertSame('10', AddressBookReferrerFields::rowText(10));
        $this->assertSame('npi', AddressBookReferrerFields::asString(' npi '));
    }

    /**
     * A FLOAT option value of 3 reaches the editor script as "3".
     */
    public function testOptionValueTextKeepsAWholeNumber(): void
    {
        $this->assertSame('3', AddressBookReferrerFields::rowText(3));
        $this->assertSame('3', AddressBookReferrerFields::rowText(3.0));
        $this->assertSame('3', AddressBookReferrerFields::optionValueText(' 3 '));
        $this->assertSame('', AddressBookReferrerFields::rowText(null));
        $this->assertSame('', AddressBookReferrerFields::rowText(3.5));
        $this->assertSame('007', AddressBookReferrerFields::rowText('007'));
        $this->assertSame('3.5', AddressBookReferrerFields::rowText('3.5'));
        $this->assertSame('1e3', AddressBookReferrerFields::rowText('1e3'));
        $this->assertSame('00501', AddressBookReferrerFields::rowText('00501'));
    }

    /**
     * A rejected save restores every editor field that was posted, not a subset.
     */
    public function testApplyPostedEditorFieldsCopiesTheFullForm(): void
    {
        $posted = [
            'form_email' => 'doc@example.com',
            'form_notes' => 'keep this',
            'form_zip2' => '58104',
            'form_npi' => '1234567893',
        ];
        $row = AddressBookReferrerFields::applyPostedEditorFields(
            ['email' => 'old@example.com', 'organization' => 'Clinic'],
            static fn (string $key): bool => array_key_exists($key, $posted),
            static fn (string $key): mixed => $posted[$key]
        );
        $this->assertSame('doc@example.com', $row['email']);
        $this->assertSame('keep this', $row['notes']);
        $this->assertSame('58104', $row['zip2']);
        $this->assertSame('1234567893', $row['npi']);
        $this->assertSame('Clinic', $row['organization']);
        $this->assertSame('0', $row['cpoe']);
        $this->assertContains('email_direct', AddressBookReferrerFields::editorRowColumns());
        $this->assertContains('taxonomy', AddressBookReferrerFields::editorRowColumns());
        $this->assertContains('country_code2', AddressBookReferrerFields::editorRowColumns());
    }

    /**
     * An unchecked CPOE checkbox is not posted, so restore it as off.
     */
    public function testApplyPostedEditorFieldsTreatsAbsentCpoeAsUnchecked(): void
    {
        $posted = [
            'form_email' => 'doc@example.com',
        ];
        $row = AddressBookReferrerFields::applyPostedEditorFields(
            ['cpoe' => '1', 'email' => 'old@example.com', 'notes' => 'keep'],
            static fn (string $key): bool => array_key_exists($key, $posted),
            static fn (string $key): mixed => $posted[$key]
        );
        $this->assertSame('0', $row['cpoe']);
        $this->assertSame('doc@example.com', $row['email']);
        $this->assertSame('keep', $row['notes']);
    }

    /**
     * A posted CPOE checkbox keeps the submitted on value.
     */
    public function testApplyPostedEditorFieldsKeepsPostedCpoe(): void
    {
        $posted = ['form_cpoe' => '1'];
        $row = AddressBookReferrerFields::applyPostedEditorFields(
            ['cpoe' => '0'],
            static fn (string $key): bool => array_key_exists($key, $posted),
            static fn (string $key): mixed => $posted[$key]
        );
        $this->assertSame('1', $row['cpoe']);
    }

    public function testInactiveTypeTitleUsesTheStoredTitle(): void
    {
        $this->assertSame('Outside lab', AddressBookReferrerFields::inactiveTypeTitle(AddressBookReferrerFields::rowText(0), 'Outside lab'));
        $this->assertNull(AddressBookReferrerFields::inactiveTypeTitle(AddressBookReferrerFields::rowText(1), 'Outside lab'));
        $this->assertNull(AddressBookReferrerFields::inactiveTypeTitle(AddressBookReferrerFields::rowText(null), 'Outside lab'));
        $this->assertNull(AddressBookReferrerFields::inactiveTypeTitle(AddressBookReferrerFields::rowText(0), '  '));
        $this->assertSame('Outside lab', AddressBookReferrerFields::inactiveTypeTitle('0', 'Outside lab'));
        $this->assertNull(AddressBookReferrerFields::inactiveTypeTitle('1', 'Outside lab'));
    }

    public function testARejectedSaveKeepsTheDirectorNameBesideThePersonName(): void
    {
        $posted = [
            'form_lname' => 'Person',
            'form_fname' => 'Pat',
            'form_director_lname' => 'Director',
            'form_director_fname' => 'Dana',
            'form_director_title' => 'Dr.',
            'form_director_mname' => 'Q',
            'form_director_suffix' => 'Jr',
        ];
        $stored = ['lname' => 'Stored', 'fname' => 'Sam', 'title' => 'Ms.', 'mname' => '', 'suffix' => ''];
        $has = static fn (string $key): bool => array_key_exists($key, $posted);
        $get = static fn (string $key): mixed => $posted[$key];
        $director = AddressBookReferrerFields::postedDirectorName($has, $get, $stored);
        $row = AddressBookReferrerFields::applyPostedEditorFields($stored, $has, $get);
        $this->assertSame('Person', $row['lname']);
        $this->assertSame('Director', $director['lname']);
        $this->assertSame('Dana', $director['fname']);
        $this->assertSame('Dr.', $director['title']);
        $this->assertSame('Q', $director['mname']);
        $this->assertSame('Jr', $director['suffix']);
    }
}
