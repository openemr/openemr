<?php

/**
 * Saving a fee sheet with automatic replication of justification codes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use FeeSheet;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../../../../library/FeeSheet.class.php';

final class FeeSheetReplicateJustificationTest extends TestCase
{
    private const PID = 987760;
    private const ENCOUNTER = 987761;

    private bool $savedReplicate = false;

    protected function setUp(): void
    {
        $this->savedReplicate = OEGlobalsBag::getInstance()->getBoolean('replicate_justification');
        OEGlobalsBag::getInstance()->set('replicate_justification', true);
        CodeTypeRegistry::reset();
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('replicate_justification', $this->savedReplicate);
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        CodeTypeRegistry::reset();
    }

    /**
     * Saves the fee sheet lines in order and returns the justification stored for each.
     *
     * @param list<array{string, string, string}> $lines code type, code and posted justification
     * @param int|null $deleted index of the line to delete
     * @return list<mixed>
     */
    private function save(array $lines, ?int $deleted = null): array
    {
        $bill = [];
        foreach ($lines as $index => [$codeType, $code, $justify]) {
            $id = QueryUtils::sqlInsert(
                'INSERT INTO billing (date, code_type, code, pid, provider_id, authorized, encounter, billed, activity, units, fee, justify)'
                . " VALUES (NOW(), ?, ?, ?, 1, 1, ?, 0, 1, 1, '100.00', '')",
                [$codeType, $code, self::PID, self::ENCOUNTER]
            );
            $bill[] = ['id' => $id, 'code_type' => $codeType, 'code' => $code, 'justify' => $justify, 'auth' => '1', 'del' => $index === $deleted];
        }

        $feeSheet = (new ReflectionClass(FeeSheet::class))->newInstanceWithoutConstructor();
        $feeSheet->pid = self::PID;
        $feeSheet->encounter = self::ENCOUNTER;
        $prod = [];
        $feeSheet->save($bill, $prod);

        $rows = QueryUtils::fetchRecords('SELECT justify FROM billing WHERE pid = ? AND encounter = ? ORDER BY id', [self::PID, self::ENCOUNTER]);
        return array_column($rows, 'justify');
    }

    public function testBlankJustificationTakesTheNearestOneAbove(): void
    {
        $this->assertSame(['ICD10|E11.9:', 'ICD10|E11.9:', 'ICD10|I10:', 'ICD10|I10:'], $this->save([
            ['CPT4', '99213', 'ICD10|E11.9'],
            ['CPT4', '99214', ''],
            ['CPT4', '99215', 'ICD10|I10'],
            ['HCPCS', 'G0101', ''],
        ]));
    }

    public function testDeletedLineIsNotCopiedFrom(): void
    {
        $this->assertSame(['ICD10|E11.9:', '', 'ICD10|E11.9:'], $this->save([
            ['CPT4', '99213', 'ICD10|E11.9'],
            ['CPT4', '99214', 'ICD10|I10'],
            ['CPT4', '99215', ''],
        ], 1));
    }

    public function testBlankJustificationAboveEveryOtherStaysBlank(): void
    {
        $this->assertSame(['', 'ICD10|E11.9:'], $this->save([
            ['CPT4', '99213', ''],
            ['CPT4', '99214', 'ICD10|E11.9'],
        ]));
    }

    public function testCodeTypeWithoutJustificationIsLeftAlone(): void
    {
        $this->assertSame(['ICD10|E11.9:', ''], $this->save([
            ['CPT4', '99213', 'ICD10|E11.9'],
            ['ICD10', 'I10', ''],
        ]));
    }

    public function testBlankJustificationStaysBlankWithTheSettingOff(): void
    {
        OEGlobalsBag::getInstance()->set('replicate_justification', false);

        $this->assertSame(['ICD10|E11.9:', ''], $this->save([
            ['CPT4', '99213', 'ICD10|E11.9'],
            ['CPT4', '99214', ''],
        ]));
    }
}
