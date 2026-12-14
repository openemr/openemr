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
     * The fewest digits matched against phone numbers, which are searched anywhere in the
     * number, and against the end of an SSN.
     */
    public const MIN_NUMBER_DIGITS = 4;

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
     * The searches the term is run as; a patient found by any of them is a match. Words are
     * a name or an ID; a date is a DOB; a number is a phone number or an ID, and a short
     * number only an ID.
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
            return [PatientFinderSearchMode::Dob];
        }
        if (!Preg::isMatch(self::PHONE, $this->text)) {
            return [PatientFinderSearchMode::Name, PatientFinderSearchMode::ExternalId];
        }
        return $digits >= self::MIN_NUMBER_DIGITS
            ? [PatientFinderSearchMode::Phone, PatientFinderSearchMode::ExternalId]
            : [PatientFinderSearchMode::ExternalId];
    }
}
