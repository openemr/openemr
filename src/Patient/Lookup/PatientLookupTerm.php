<?php

/**
 * What a person typed into a live patient search box, and which fields it is matched against.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Lookup;

use Composer\Pcre\Preg;
use OpenEMR\Services\PatientFinder\PatientFinderSearchMode;

final readonly class PatientLookupTerm
{
    /**
     * The fewest characters searched. One letter is enough: every search reads the whole
     * patient table (a name can start the last, first or middle name), so a short term costs
     * about what a long one does, and the list shows only the first matches.
     */
    public const MIN_LENGTH = 1;

    /**
     * The most characters a site may ask for before a search starts
     * (gbl_live_patient_search_min_chars).
     */
    public const MAX_MIN_LENGTH = 5;

    /**
     * The fewest digits matched against phone numbers, which are searched anywhere in the
     * number, and against the end of an SSN.
     */
    public const MIN_NUMBER_DIGITS = 4;

    /**
     * The fewest digits that make a date-shaped term (555/12/3456) a phone number too, so a
     * phone typed with slashes or dots is still found.
     */
    public const MIN_DATE_PHONE_DIGITS = 7;

    /** A year, which the DOB is searched for as well as the phone numbers and ID. */
    private const YEAR = '/^(?:19|20)\d{2}$/';

    /** A whole or partial date: 3/14, 3/14/19, 1980-03-14. */
    private const DATE = '/^\d{1,4}[\/.\-]\d{1,2}(?:[\/.\-]\d{0,4})?$/';

    /** The characters a phone number is typed with besides its digits. */
    private const PHONE = '/^[\d\s().+\-\/]+$/';

    private function __construct(public string $text, public bool $ssn)
    {
    }

    /**
     * The term, trimmed, or null when nothing but spaces was typed.
     *
     * @param bool $ssn search the last digits of the SSN, as the Patient Finder popup can,
     *                  rather than the name, DOB, phone and ID
     */
    public static function parse(string $text, bool $ssn = false): ?self
    {
        $text = trim($text);
        return mb_strlen($text) < self::MIN_LENGTH ? null : new self($text, $ssn);
    }

    /**
     * The characters typed before a search starts, from the site's setting
     * (gbl_live_patient_search_min_chars), kept from MIN_LENGTH to MAX_MIN_LENGTH.
     */
    public static function minLength(int $setting): int
    {
        return max(self::MIN_LENGTH, min(self::MAX_MIN_LENGTH, $setting));
    }

    /**
     * Whether fewer characters were typed than the site asks for before a search starts. An
     * SSN search has its own minimum, MIN_NUMBER_DIGITS, so the setting does not apply to it.
     */
    public function tooShort(int $minLength): bool
    {
        return !$this->ssn && mb_strlen($this->text) < $minLength;
    }

    /**
     * The searches the term is run as; a patient found by any of them is a match. Words are
     * a name or an ID; a date is a DOB or an ID (1234-56), and a phone number too when it has
     * enough digits; a number is a phone number or an ID, and a short number only an ID; a year
     * is also a DOB. Phone comes first: a patient found twice keeps the first search's row, which
     * then shows the number that matched.
     *
     * @return list<PatientFinderSearchMode>
     */
    public function modes(): array
    {
        $digits = strlen(Preg::replace('/\D+/', '', $this->text));
        if ($this->ssn) {
            return $digits >= self::MIN_NUMBER_DIGITS ? [PatientFinderSearchMode::Ssn] : [];
        }
        if (Preg::isMatch(self::DATE, $this->text)) {
            return $digits >= self::MIN_DATE_PHONE_DIGITS
                ? [PatientFinderSearchMode::Phone, PatientFinderSearchMode::Dob, PatientFinderSearchMode::ExternalId]
                : [PatientFinderSearchMode::Dob, PatientFinderSearchMode::ExternalId];
        }
        if (!Preg::isMatch(self::PHONE, $this->text)) {
            return [PatientFinderSearchMode::Name, PatientFinderSearchMode::ExternalId];
        }
        $modes = $digits >= self::MIN_NUMBER_DIGITS
            ? [PatientFinderSearchMode::Phone, PatientFinderSearchMode::ExternalId]
            : [PatientFinderSearchMode::ExternalId];
        if (Preg::isMatch(self::YEAR, $this->text)) {
            $modes[] = PatientFinderSearchMode::Dob;
        }
        return $modes;
    }
}
