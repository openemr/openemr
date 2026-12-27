<?php

/**
 * A layout-form charge picks up the diagnosis on the same save.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeLineJustification;
use PHPUnit\Framework\TestCase;

final class FeeLineJustificationTest extends TestCase
{
    public function testFeeLineTakesTheDiagnosisWhenJustifyIsEmpty(): void
    {
        $lines = [
            1 => ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            2 => ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertIsArray($saved[2]);
        $this->assertSame('', $saved[1]['justify']);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
        $this->assertSame(0, FeeLineJustification::omittedCount());
    }

    public function testTwoDiagnosesStayInOrderWithoutARepeat(): void
    {
        $lines = [
            ['code_type' => ' ICD10 ', 'code' => ' I10 ', 'justify' => ''],
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'ICD10', 'code' => 'E11.9', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[3]);
        $this->assertSame('ICD10|I10,ICD10|E11.9', $saved[3]['justify']);
    }

    public function testExistingJustifyIsKept(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => 'ICD10|E11.9'],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertSame('ICD10|E11.9', $saved[1]['justify']);
    }

    public function testAFeeCodeThatDoesNotJustifyIsLeftEmpty(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CASH', 'code' => 'X', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CASH' => ['diag' => false, 'just' => ''],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertSame('', $saved[1]['justify']);
    }

    public function testNoDiagnosisLeavesTheFeeLineAlone(): void
    {
        $lines = [
            2 => ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertSame('', $saved[2]['justify']);
    }

    public function testADeletedDiagnosisIsNotCopiedAndADeletedFeeLineIsLeftAlone(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => '', 'del' => '1'],
            ['code_type' => 'ICD10', 'code' => 'E11.9', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => '', 'del' => 1],
            ['code_type' => 'CPT4', 'code' => '93010', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertIsArray($saved[2]);
        $this->assertIsArray($saved[3]);
        $this->assertSame('', $saved[1]['justify']);
        $this->assertSame('', $saved[2]['justify']);
        $this->assertSame('ICD10|E11.9', $saved[3]['justify']);
    }

    public function testJustifyStopsBeforeTheColumnLimit(): void
    {
        $lines = [];
        for ($i = 0; $i < 40; $i++) {
            $lines[] = ['code_type' => 'ICD10', 'code' => sprintf('A%02d.1', $i), 'justify' => ''];
        }
        $lines[] = ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[40]);
        $justify = $saved[40]['justify'];
        $this->assertIsString($justify);
        $stored = str_replace(',', ':', $justify) . ':';
        $this->assertLessThanOrEqual(255, strlen($stored));
        $this->assertGreaterThan(0, FeeLineJustification::omittedCount());
        $this->assertStringStartsWith('ICD10|A00.1', $justify);
    }

    public function testFlagsFromReadsTheJustColumn(): void
    {
        $flags = FeeLineJustification::flagsFrom([
            'CPT4' => ['diag' => 0, 'fee' => 1, 'just' => 1],
            3 => 'skip',
        ]);

        $this->assertSame('*', $flags['CPT4']['just']);
        $this->assertFalse($flags['CPT4']['diag']);
        $this->assertArrayNotHasKey('3', $flags);
    }

    public function testFlagsFromKeepsAJustificationName(): void
    {
        $flags = FeeLineJustification::flagsFrom([
            'CPT4' => ['diag' => '0', 'just' => 'ICD10'],
            'ICD10' => ['diag' => '1', 'just' => ''],
        ]);

        $this->assertSame('ICD10', $flags['CPT4']['just']);
        $this->assertFalse($flags['CPT4']['diag']);
        $this->assertTrue($flags['ICD10']['diag']);
        $this->assertSame('', $flags['ICD10']['just']);
    }

    public function testANamedJustifierOmitsOtherDiagnosisTypes(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'SNOMED', 'code' => '38341003', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'SNOMED' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => 'ICD10'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
    }

    public function testTwoProceduresKeepTheirOwnDiagnosisTypes(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'ICD9', 'code' => '401.9', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
            ['code_type' => 'HCPCS', 'code' => 'G0438', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'ICD9' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => 'ICD10'],
            'HCPCS' => ['diag' => false, 'just' => 'ICD9'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertIsArray($saved[3]);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
        $this->assertSame('ICD9|401.9', $saved[3]['justify']);
    }

    public function testAMultibyteDiagnosisIsMeasuredInCharacters(): void
    {
        $code = str_repeat('ä', 200);
        $lines = [
            ['code_type' => 'ICD10', 'code' => $code, 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);
        $charge = $saved[1] ?? null;
        $this->assertIsArray($charge);

        $this->assertSame('ICD10|' . $code, $charge['justify']);
        $this->assertSame(0, FeeLineJustification::omittedCount());
    }

    public function testACodeWithASeparatorIsLeftOff(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'ICD10', 'code' => 'A,B', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
        $this->assertSame(0, FeeLineJustification::omittedCount());
        $this->assertSame(1, FeeLineJustification::rejectedCount());
    }

    public function testAProcedureCodeWithAColonIsNotARejectedDiagnosis(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000:1', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertSame('ICD10|I10', $saved[1]['justify']);
        $this->assertSame(0, FeeLineJustification::rejectedCount());
    }

    public function testAnAlreadyJustifiedLineDoesNotCountOmissions(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'A,B', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => 'ICD10|I10'],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        FeeLineJustification::apply($lines, $types);

        $this->assertSame(0, FeeLineJustification::rejectedCount());
        $this->assertSame(0, FeeLineJustification::omittedCount());
    }

    public function testABilledLineDoesNotReceiveAJustify(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => '', 'billed' => '1'],
            ['code_type' => 'CPT4', 'code' => '93010', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertIsArray($saved[2]);
        $this->assertSame('', $saved[1]['justify']);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
    }

    public function testAnEmptyCodeDoesNotReceiveAJustify(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertSame('', $saved[1]['justify']);
        $this->assertSame(0, FeeLineJustification::omittedCount());
    }

    public function testASeparatorInAnUnusedDiagnosisTypeIsNotRejected(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'SNOMED', 'code' => 'a,b', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'SNOMED' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => 'ICD10'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
        $this->assertSame(0, FeeLineJustification::rejectedCount());
    }

    public function testAStarLineStillRejectsASeparator(): void
    {
        $lines = [
            ['code_type' => 'SNOMED', 'code' => 'a,b', 'justify' => ''],
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'SNOMED' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
        $this->assertSame(1, FeeLineJustification::rejectedCount());
    }

    public function testOneOversizedDiagnosisIsOmittedOnce(): void
    {
        $long = str_repeat('A', 250);
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'ICD10', 'code' => $long, 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify' => ''],
            ['code_type' => 'HCPCS', 'code' => 'G0438', 'justify' => ''],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => 'ICD10'],
            'HCPCS' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[2]);
        $this->assertIsArray($saved[3]);
        $this->assertSame('ICD10|I10', $saved[2]['justify']);
        $this->assertSame('ICD10|I10', $saved[3]['justify']);
        $this->assertSame(1, FeeLineJustification::omittedCount());
    }

    public function testAnUnusedDiagnosisTypeDoesNotAddAnEmptyJustify(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10'],
            ['id' => 50, 'code_type' => 'CPT4', 'code' => '93000'],
            ['id' => 60, 'code_type' => 'HCPCS', 'code' => 'G0438'],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => 'ICD10'],
            'HCPCS' => ['diag' => false, 'just' => 'ICD9'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertIsArray($saved[2]);
        $this->assertSame('ICD10|I10', $saved[1]['justify']);
        $this->assertArrayNotHasKey('justify', $saved[2]);
    }

    public function testALockedLineIsNotFilled(): void
    {
        $lines = [
            ['code_type' => 'ICD10', 'code' => 'I10', 'justify' => ''],
            ['code_type' => 'CPT4', 'code' => '93000', 'justify_locked' => true],
        ];
        $types = [
            'ICD10' => ['diag' => true, 'just' => ''],
            'CPT4' => ['diag' => false, 'just' => '*'],
        ];

        $saved = FeeLineJustification::apply($lines, $types);

        $this->assertIsArray($saved[1]);
        $this->assertArrayNotHasKey('justify', $saved[1]);
        $this->assertSame(0, FeeLineJustification::omittedCount());
    }
}
