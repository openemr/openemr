<?php

/**
 * Database-backed tests for the fee sheet review's reading of a visit's
 * billing lines, which feeds the justify dialog and the review of past visits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\FeeSheet\Review;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Forms\FeeSheet\Review\CodeInfo;
use OpenEMR\Forms\FeeSheet\Review\ReviewCodes;
use PHPUnit\Framework\TestCase;

final class ReviewCodesTest extends TestCase
{
    // An encounter number no real visit uses.
    private const ENCOUNTER = 990099017;

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM billing WHERE encounter = ?", [self::ENCOUNTER]);
    }

    public function testLinesWithNullColumnsAreReadAsBlanks(): void
    {
        // Lines written outside the fee sheet, as an import may leave them:
        // every nullable column the review reads is NULL.
        QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, pid, encounter, activity) VALUES (NOW(), 'ICD10', 'C50.911', 0, ?, 1)",
            [self::ENCOUNTER]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, pid, encounter, activity) VALUES (NOW(), 'CPT4', '99213', 0, ?, 1)",
            [self::ENCOUNTER]
        );
        // A procedure line with no code at all: nothing a review could copy.
        QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, pid, encounter, activity) VALUES (NOW(), 'CPT4', 0, ?, 1)",
            [self::ENCOUNTER]
        );
        // Neither a diagnosis nor a code type with fees: the review leaves it out.
        QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, pid, encounter, activity) VALUES (NOW(), 'LOINC', '2345-7', 0, ?, 1)",
            [self::ENCOUNTER]
        );

        ['diagnoses' => $diagnoses, 'procedures' => $procedures] = (new ReviewCodes())->forEncounter(self::ENCOUNTER);

        $this->assertCount(1, $diagnoses);
        $this->assertSame('C50.911', $diagnoses[0]->code);
        $this->assertSame('', $diagnoses[0]->description);

        $this->assertCount(1, $procedures);
        $procedure = $procedures[0];
        $this->assertSame('99213', $procedure->code);
        $this->assertSame('', $procedure->description);
        $this->assertSame('', $procedure->modifiers);
        $this->assertSame('', $procedure->justify);
        $this->assertSame('', $procedure->ndc_info);
        $this->assertSame('1', $procedure->units);
        $this->assertEquals(0, $procedure->fee);
    }

    public function testSavedValuesAreReadUnchanged(): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, pid, encounter, activity, code_text, fee, modifier, justify, units, ndc_info)"
            . " VALUES (NOW(), 'CPT4', '96413', 0, ?, 1, 'Chemo IV infusion', 250.00, '25', 'ICD10|C50.911:', 2, 'N4')",
            [self::ENCOUNTER]
        );

        ['diagnoses' => $diagnoses, 'procedures' => $procedures] = (new ReviewCodes())->forEncounter(self::ENCOUNTER);

        $this->assertCount(1, $procedures);
        $procedure = $procedures[0];
        $this->assertSame('Chemo IV infusion', $procedure->description);
        $this->assertSame('25', $procedure->modifiers);
        $this->assertSame('ICD10|C50.911:', $procedure->justify);
        $this->assertSame('N4', $procedure->ndc_info);
        $this->assertSame('2', $procedure->units);
        $this->assertEquals(250, $procedure->fee);
    }

    public function testMostCommonDiagnosesReadsANullDescriptionAsBlank(): void
    {
        // Not a real ICD-10 code. Billed three times with no description, as an import may leave it.
        for ($i = 0; $i < 3; $i++) {
            QueryUtils::sqlInsert(
                "INSERT INTO billing (date, code_type, code, pid, encounter, activity) VALUES (NOW(), 'ICD10', 'Z99.ZZ9', 0, ?, 1)",
                [self::ENCOUNTER]
            );
        }
        // Diagnosis lines with no code, billed often enough to rank: never offered.
        for ($i = 0; $i < 3; $i++) {
            QueryUtils::sqlInsert(
                "INSERT INTO billing (date, code_type, pid, encounter, activity) VALUES (NOW(), 'ICD10', 0, ?, 1)",
                [self::ENCOUNTER]
            );
        }

        $found = array_values(array_filter(
            (new ReviewCodes())->mostCommonDiagnoses(1000),
            static fn(CodeInfo $diagnosis): bool => $diagnosis->code === 'Z99.ZZ9'
        ));

        $this->assertCount(1, $found);
        $this->assertSame('ICD10', $found[0]->code_type);
        $this->assertSame('', $found[0]->description);
        $this->assertFalse($found[0]->selected);
        $this->assertSame(
            [],
            array_filter(
                (new ReviewCodes())->mostCommonDiagnoses(1000),
                static fn(CodeInfo $diagnosis): bool => $diagnosis->code === ''
            )
        );
    }

    public function testANullAndABlankDescriptionAreOneCommonDiagnosis(): void
    {
        // Not a real ICD-10 code. Imported with no description, then added from the review with a blank one.
        foreach (["NULL", "''", "''"] as $description) {
            QueryUtils::sqlInsert(
                "INSERT INTO billing (date, code_type, code, code_text, pid, encounter, activity) VALUES (NOW(), 'ICD10', 'Z99.ZZ8', $description, 0, ?, 1)",
                [self::ENCOUNTER]
            );
        }

        $found = array_values(array_filter(
            (new ReviewCodes())->mostCommonDiagnoses(1000),
            static fn(CodeInfo $diagnosis): bool => $diagnosis->code === 'Z99.ZZ8'
        ));

        $this->assertCount(1, $found, 'one entry for the code, not one per stored form of "no description"');
        $this->assertSame('', $found[0]->description);
    }
}
