<?php

/**
 * Referring-provider field checks for the address book.
 *
 * Person entries used on claims need a main address, and a valid NPI
 * when that requirement is enabled. NPI is the US HIPAA identifier from
 * CMS/NPPES, not a locale setting. Labs, vendors, EMR Direct, and local login users
 * skip those rules.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\OEGlobalsBag;

final class AddressBookReferrerFields
{
    /**
     * Trim a posted string.
     */
    public static function asString(string $value): string
    {
        return trim($value);
    }

    /**
     * Text of one database cell.
     *
     * A string is kept, so a ZIP of 00501 and a street of 3.5 stay text.
     * A whole number becomes digits. List option values use optionValueText().
     */
    public static function rowText(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value)) {
            return sprintf('%d', $value);
        }
        if (is_float($value) && is_finite($value) && fmod($value, 1.0) === 0.0) {
            return sprintf('%.0F', $value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return '';
    }

    /**
     * Text of a list option value for the editor script.
     *
     * A whole number stays a string the script can compare with 3.
     * A fractional number is empty, the same as a missing value.
     */
    public static function optionValueText(string $value): string
    {
        $value = trim($value);
        if ($value === '' || !is_numeric($value)) {
            return $value;
        }
        if (stripos($value, 'e') !== false) {
            return '';
        }
        $number = (float) $value;
        if (!is_finite($number) || fmod($number, 1.0) !== 0.0) {
            return '';
        }

        return sprintf('%.0F', $number);
    }

    /**
     * True when the row is an external person (not a local login, not a company).
     *
     * Company types use list_options.option_value 3 (labs and vendors).
     * EMR Direct uses option_value 4. That column is FLOAT, so a driver
     * may return '3', 3.0, '4', or 4.0. Compare the same way
     * addrbook_edit.php does ($option_abook_type == 3). asString() would
     * turn a numeric 3 into '' and treat labs as referring providers.
     * External Organization uses option_value 1, the same number as a
     * person, so the type id is what keeps it out of this guard.
     *
     * @param string $username         users.username; empty for address-book-only rows
     * @param string $abookOptionValue list_options.option_value for abook_type
     * @param string $abookTypeId     list_options.option_id for abook_type
     */
    public static function isExternalPerson(string $username, string $abookOptionValue, string $abookTypeId = ''): bool
    {
        if (self::asString($username) !== '') {
            return false;
        }
        // Claims use External Provider and Specialist. Other, Care Coordination,
        // and a row with no type are not referring providers, so they are not held
        // to the NPI and address rule.
        // The list collation matches this id either way, and a saved row can keep the uppercase form.
        $typeId = strtolower(self::asString($abookTypeId));
        if ($typeId === 'external_provider' || $typeId === 'spe') {
            $option = self::optionValueText($abookOptionValue);

            return $option !== '3' && $option !== '4';
        }

        return false;
    }

    /**
     * True when the value is a valid NPI (10 digits and Luhn with prefix 80840).
     *
     * @see ValidationUtils::isValidNPI()
     */
    public static function npiIsValid(string $npi): bool
    {
        return ValidationUtils::isValidNPI(self::asString($npi));
    }

    /**
     * True when street, city, state, and postal code are all non-empty.
     */
    public static function mailingAddressComplete(
        string $street,
        string $city,
        string $state,
        string $zip
    ): bool {
        return self::asString($street) !== ''
            && self::asString($city) !== ''
            && self::asString($state) !== ''
            && self::asString($zip) !== '';
    }

    /**
     * True when Address Book should require a valid NPI on external persons.
     *
     * NPI is US-only (CMS/NPPES). This is not tied to UI language. New
     * installs default on. Upgrades insert the setting off and leave it
     * off. A site with no stored value has not finished its upgrade, so
     * the rule stays off there too.
     */
    public static function npiRequired(): bool
    {
        return OEGlobalsBag::getInstance()->getBoolean('addrbook_require_npi', false);
    }

    /**
     * True when an external person save may proceed.
     *
     * @param bool $requireNpi When false, an upgrade has left the setting off and neither check runs.
     */
    public static function saveAllowed(
        string $npi,
        string $street,
        string $city,
        string $state,
        string $zip,
        bool $requireNpi = true
    ): bool {
        if (!$requireNpi) {
            return true;
        }
        if (!self::npiIsValid($npi)) {
            return false;
        }
        return self::mailingAddressComplete($street, $city, $state, $zip);
    }

    /**
     * True when the list should flag a missing NPI (empty, not merely invalid).
     */
    public static function npiMissingOnList(string $npi): bool
    {
        return self::asString($npi) === '';
    }

    /**
     * users columns that have a matching form_* field on the address-book editor.
     *
     * @return list<string>
     */
    public static function editorRowColumns(): array
    {
        return [
            'abook_type', 'title', 'fname', 'lname', 'mname', 'suffix',
            'specialty', 'organization', 'valedictory', 'assistant',
            'federaltaxid', 'upin', 'npi', 'taxonomy', 'cpoe',
            'email', 'email_direct', 'url', 'street', 'streetb',
            'city', 'state', 'country_code', 'zip', 'street2',
            'streetb2', 'city2', 'state2', 'country_code2', 'zip2',
            'phone', 'phonew1', 'phonew2', 'phonecell', 'fax', 'notes',
        ];
    }

    /**
     * Copy posted form_* values onto a users row after a rejected save.
     *
     * form_cpoe is a checkbox with no hidden fallback, so an absent key means
     * unchecked. Other missing keys keep the loaded row value.
     *
     * @param array<mixed> $row
     * @param callable(string): bool $has
     * @param callable(string): mixed $get
     * @return array<mixed>
     */
    public static function applyPostedEditorFields(array $row, callable $has, callable $get): array
    {
        foreach (self::editorRowColumns() as $col) {
            $postkey = 'form_' . $col;
            if ($has($postkey)) {
                $row[$col] = $get($postkey);
            } elseif ($col === 'cpoe') {
                $row['cpoe'] = '0';
            }
        }

        return $row;
    }

    /**
     * Director name posted beside the person name.
     * A missing key keeps the loaded row, which is what a company stores.
     *
     * @param callable(string): bool $has
     * @param callable(string): mixed $get
     * @param array<mixed> $fallback
     * @return array{title: string, fname: string, lname: string, mname: string, suffix: string}
     */
    public static function postedDirectorName(callable $has, callable $get, array $fallback): array
    {
        $name = [];
        foreach (['title', 'fname', 'lname', 'mname', 'suffix'] as $column) {
            $key = 'form_director_' . $column;
            if ($has($key)) {
                $name[$column] = self::rowText($get($key));
                continue;
            }
            $name[$column] = self::rowText($fallback[$column] ?? '');
        }

        return $name;
    }

    /**
     * The stored title of an inactive address-book type.
     * An active type, or a type with no stored title, keeps the usual label.
     */
    public static function inactiveTypeTitle(string $activity, string $title): ?string
    {
        if (self::typeIsActive($activity)) {
            return null;
        }
        $stored = self::asString($title);

        return $stored === '' ? null : $stored;
    }

    /**
     * Active is 1. An empty value keeps the usual label.
     */
    private static function typeIsActive(string $activity): bool
    {
        return $activity === '' || $activity === '1';
    }
}
