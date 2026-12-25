<?php

/**
 * Isolated tests for how a live patient search reads what was typed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Lookup;

use OpenEMR\Patient\Lookup\PatientLookupTerm;
use OpenEMR\Services\PatientFinder\PatientFinderSearchMode as Mode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class PatientLookupTermTest extends TestCase
{
    #[Test]
    public function aBlankTermIsNotSearched(): void
    {
        $this->assertNull(PatientLookupTerm::parse(''));
        $this->assertNull(PatientLookupTerm::parse('   '));
    }

    #[Test]
    public function oneLetterIsSearched(): void
    {
        $this->assertSame('s', PatientLookupTerm::parse('  s ')?->text);
        $this->assertSame('é', PatientLookupTerm::parse('é')?->text);
    }

    #[Test]
    public function theSiteMinimumIsKeptInRange(): void
    {
        $this->assertSame(1, PatientLookupTerm::minLength(0));
        $this->assertSame(1, PatientLookupTerm::minLength(-3));
        $this->assertSame(3, PatientLookupTerm::minLength(3));
        $this->assertSame(PatientLookupTerm::MAX_MIN_LENGTH, PatientLookupTerm::minLength(99));
    }

    #[Test]
    public function aTermShorterThanTheMinimumIsTooShort(): void
    {
        $term = PatientLookupTerm::parse(' sé ');
        $this->assertNotNull($term);
        $this->assertTrue($term->tooShort(3));
        $this->assertFalse($term->tooShort(2));
        $this->assertFalse($term->tooShort(1));
    }

    #[Test]
    public function theMinimumDoesNotApplyToAnSsnSearch(): void
    {
        $term = PatientLookupTerm::parse('67', true);
        $this->assertNotNull($term);
        $this->assertFalse($term->tooShort(5));
    }

    #[Test]
    public function theTermIsTrimmed(): void
    {
        $term = PatientLookupTerm::parse('  Smith ');
        $this->assertNotNull($term);
        $this->assertSame('Smith', $term->text);
        $this->assertFalse($term->ssn);
    }

    /**
     * @param list<Mode> $expected
     */
    #[Test]
    #[DataProvider('terms')]
    public function theTermIsSearchedTheWaysItCanBeRead(string $text, bool $ssn, array $expected): void
    {
        $term = PatientLookupTerm::parse($text, $ssn);
        $this->assertNotNull($term);
        $this->assertSame($expected, $term->modes());
    }

    /**
     * @return array<string, array{string, bool, list<Mode>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function terms(): array
    {
        return [
            'one letter' => ['S', false, [Mode::Name, Mode::ExternalId]],
            'a last name' => ['Smi', false, [Mode::Name, Mode::ExternalId]],
            'last, first' => ['Smith, Jo', false, [Mode::Name, Mode::ExternalId]],
            'an ID with letters' => ['AB123', false, [Mode::Name, Mode::ExternalId]],
            'a slashed date' => ['3/14/1980', false, [Mode::Phone, Mode::Dob, Mode::ExternalId]],
            'a short date is not a phone number' => ['3/14/80', false, [Mode::Dob, Mode::ExternalId]],
            'a phone number typed like a date' => ['555/12/3456', false, [Mode::Phone, Mode::Dob, Mode::ExternalId]],
            'a year' => ['1981', false, [Mode::Phone, Mode::ExternalId, Mode::Dob]],
            'four digits that are not a year' => ['0314', false, [Mode::Phone, Mode::ExternalId]],
            'an ID typed like a date' => ['1234-56', false, [Mode::Dob, Mode::ExternalId]],
            'a partial date' => ['3/14', false, [Mode::Dob, Mode::ExternalId]],
            'an ISO date' => ['1980-03-14', false, [Mode::Phone, Mode::Dob, Mode::ExternalId]],
            'a dotted date' => ['14.03.1980', false, [Mode::Phone, Mode::Dob, Mode::ExternalId]],
            'a phone number' => ['(555) 444-3333', false, [Mode::Phone, Mode::ExternalId]],
            'four digits' => ['3333', false, [Mode::Phone, Mode::ExternalId]],
            'a short number is only an ID' => ['123', false, [Mode::ExternalId]],
            'one digit is only an ID' => ['7', false, [Mode::ExternalId]],
            'the last digits of an SSN' => ['6789', true, [Mode::Ssn]],
            'a dashed SSN' => ['123-45-6789', true, [Mode::Ssn]],
            'too few SSN digits' => ['678', true, []],
            'an SSN search of letters' => ['Smith', true, []],
        ];
    }
}
