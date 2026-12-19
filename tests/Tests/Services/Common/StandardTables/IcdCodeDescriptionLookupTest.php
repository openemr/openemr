<?php

/**
 * Checks that lookup_code_descriptions() and return_code_information() still find ICD-10 codes for
 * diagnoses saved as "I10." from the list that icd_import() built before #15254.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\StandardTables;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class IcdCodeDescriptionLookupTest extends TestCase
{
    private int $revision;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 5) . '/custom/code_types.inc.php';
    }

    protected function setUp(): void
    {
        $max = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(`revision`), 0) AS rev FROM `icd10_dx_order_code`', 'rev');
        $this->revision = (is_numeric($max) ? (int) $max : 0) + 1000;
        // ICD-10-CM codes start with a letter, so these fixture codes cannot collide with loaded ones.
        $this->insertDx('0Z0', '0Z0', 'Three-character fixture');
        $this->insertDx('0Z01', '0Z0.1', 'Longer fixture');
        // A row as icd_import() stored it before #15254 and before the upgrade step ran.
        $this->insertDx('0Z1', '0Z1.', 'Not yet upgraded fixture');
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `icd10_dx_order_code` WHERE `revision` = ?', [$this->revision]);
    }

    public function testSavedThreeCharacterCodesFindTheirDescription(): void
    {
        $this->assertSame('Three-character fixture', lookup_code_descriptions('ICD10:0Z0'));
        $this->assertSame('Three-character fixture', lookup_code_descriptions('ICD10:0Z0.'));
        $this->assertSame('Three-character fixture', lookup_code_descriptions('ICD10:0Z0.    '));
        $this->assertSame('Three-character fixture; Longer fixture', lookup_code_descriptions('ICD10:0Z0.;ICD10:0Z0.1'));
    }

    public function testThreeCharacterCodesFindRowsTheUpgradeHasNotCleanedYet(): void
    {
        $this->assertSame('Not yet upgraded fixture', lookup_code_descriptions('ICD10:0Z1.'));
        $this->assertSame('Not yet upgraded fixture', lookup_code_descriptions('ICD10:0Z1'));
    }

    public function testSingleCodeLookupMatchesEitherForm(): void
    {
        foreach (['0Z0' => 'Three-character fixture', '0Z0.' => 'Three-character fixture', '0Z1' => 'Not yet upgraded fixture', '0Z0.1' => 'Longer fixture'] as $code => $desc) {
            $row = $this->singleCode($code);
            $this->assertIsArray($row, $code);
            $this->assertSame($desc, $row['code_text'], $code);
        }
        $this->assertFalse($this->singleCode('0Z01'));
    }

    /**
     * @return array<mixed>|false
     */
    private function singleCode(string $code): array|false
    {
        $result = return_code_information('ICD10', $code, false);
        $this->assertInstanceOf(\ADORecordSet::class, $result);
        return QueryUtils::fetchArrayFromResultSet($result);
    }

    public function testLongerCodesMatchOnlyTheirFormattedForm(): void
    {
        $this->assertSame('Longer fixture', lookup_code_descriptions('ICD10:0Z0.1'));
        $this->assertSame('', lookup_code_descriptions('ICD10:0Z01'));
    }

    private function insertDx(string $code, string $formatted, string $desc): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO `icd10_dx_order_code` (`dx_code`, `formatted_dx_code`, `valid_for_coding`, `short_desc`, `long_desc`, `active`, `revision`) VALUES (?, ?, ?, ?, ?, 1, ?)',
            [$code, $formatted, '1', $desc, $desc, $this->revision],
        );
    }
}
