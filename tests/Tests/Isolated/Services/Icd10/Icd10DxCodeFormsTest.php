<?php

/**
 * Isolated tests for the stored forms of an ICD-10-CM diagnosis code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Icd10;

use OpenEMR\Services\Icd10\Icd10DxCodeForms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Icd10DxCodeFormsTest extends TestCase
{
    /**
     * @param non-empty-list<string> $expected
     */
    #[DataProvider('codeProvider')]
    public function testMatchValues(string $code, array $expected): void
    {
        $this->assertSame($expected, Icd10DxCodeForms::matchValues($code));
    }

    public function testSavedCodeUndotsWhenNoTwinExists(): void
    {
        $asked = [];
        $saved = Icd10DxCodeForms::savedCode(' I10. ', function (string $undotted) use (&$asked): bool {
            $asked[] = $undotted;
            return false;
        });
        $this->assertSame('I10', $saved);
        $this->assertSame(['I10'], $asked);
    }

    public function testSavedCodeKeepsTheDotBesideATwin(): void
    {
        $this->assertSame('I10.', Icd10DxCodeForms::savedCode('I10. ', fn(string $undotted): bool => true));
    }

    public function testSavedCodeDoesNotLookUpCodesWithoutADot(): void
    {
        $lookup = function (string $undotted): bool {
            $this->fail('no twin lookup for ' . $undotted);
        };
        $this->assertSame('I10', Icd10DxCodeForms::savedCode('I10', $lookup));
        $this->assertSame('A00.1', Icd10DxCodeForms::savedCode('A00.1', $lookup));
    }

    public function testDuplicateValues(): void
    {
        $this->assertSame(['I10', 'I10.'], Icd10DxCodeForms::duplicateValues('I10'));
        $this->assertSame(['I10.'], Icd10DxCodeForms::duplicateValues('I10.'));
        $this->assertSame(['A00.1'], Icd10DxCodeForms::duplicateValues('A00.1'));
    }

    #[DataProvider('canonicalProvider')]
    public function testCanonical(string $code, string $expected): void
    {
        $this->assertSame($expected, Icd10DxCodeForms::canonical($code));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function canonicalProvider(): array
    {
        return [
            'dotted three-character code' => ['I10.', 'I10'],
            'padded dotted code' => ['I10.  ', 'I10'],
            'bare three-character code' => ['I10', 'I10'],
            'longer formatted code' => ['A00.1', 'A00.1'],
            'padded longer code' => ['A00.1 ', 'A00.1'],
            'leading space before a dotted code' => [' I10.', 'I10'],
        ];
    }

    /**
     * @return array<string, array{string, non-empty-list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function codeProvider(): array
    {
        return [
            'bare three-character code' => ['I10', ['I10', 'I10.']],
            'dotted three-character code' => ['I10.', ['I10', 'I10.']],
            'padded dotted code' => ['I10.    ', ['I10', 'I10.']],
            'padded bare code' => ['I10  ', ['I10', 'I10.']],
            'longer formatted code' => ['A00.1', ['A00.1']],
            'unformatted longer code' => ['A001', ['A001']],
            'seven-character code' => ['S27.322A', ['S27.322A']],
        ];
    }
}
