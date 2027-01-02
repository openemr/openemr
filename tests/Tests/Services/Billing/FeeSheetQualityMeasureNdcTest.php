<?php

/**
 * Database-backed tests for the fee sheet's NDC fields on a quality measure code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\FeeSheet;
use OpenEMR\Billing\NoChargeLine;
use OpenEMR\Billing\ServiceCategory;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FeeSheetQualityMeasureNdcTest extends TestCase
{
    // Not real HCPCS codes, so the test owns its codes rows.
    private const MEASURE_CODE = 'ZZ951';
    private const DRUG_CODE = 'ZZ952';

    /** @var list<int> */
    private array $codeIds = [];

    public static function setUpBeforeClass(): void
    {
        // Here rather than at file level: Rector loads this class to read its constants,
        // and FeeSheet.class.php starts OpenEMR (globals.php).
        require_once __DIR__ . '/../../../../library/FeeSheet.class.php';
    }

    protected function setUp(): void
    {
        $codeTypeId = QueryUtils::fetchSingleValue("SELECT ct_id FROM code_types WHERE ct_key = 'HCPCS'", 'ct_id');
        foreach ([[self::MEASURE_CODE, NoChargeLine::QUALITY_MEASURES_CATEGORY], [self::DRUG_CODE, '']] as [$code, $category]) {
            $this->codeIds[] = (int) QueryUtils::sqlInsert(
                "INSERT INTO codes (code_text, code, code_type, modifier, superbill, active) VALUES (?, ?, ?, '', ?, 1)",
                ['ZZTEST ' . $code, $code, $codeTypeId, $category]
            );
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->codeIds as $id) {
            QueryUtils::sqlStatementThrowException("DELETE FROM codes WHERE id = ?", [$id]);
        }
    }

    /**
     * A line added to a FeeSheet built without its constructor, which needs a
     * patient, encounter and session.
     *
     * @param array<string, mixed> $args
     * @return array<mixed>
     */
    private function addLine(string $code, array $args = []): array
    {
        $fs = (new ReflectionClass(FeeSheet::class))->newInstanceWithoutConstructor();
        $fs->patient_pricelevel = 'standard';
        $fs->addServiceLineItem(['codetype' => 'HCPCS', 'code' => $code, 'provider_id' => 1] + $args);
        $items = $fs->serviceitems;
        $this->assertIsArray($items);
        $line = end($items);
        $this->assertIsArray($line);
        return $line;
    }

    public function testCategoryLookup(): void
    {
        $this->assertTrue(ServiceCategory::hasCode(NoChargeLine::QUALITY_MEASURES_CATEGORY, 'HCPCS', self::MEASURE_CODE));
        $this->assertFalse(ServiceCategory::hasCode(NoChargeLine::QUALITY_MEASURES_CATEGORY, 'HCPCS', self::DRUG_CODE));
        $this->assertFalse(ServiceCategory::hasCode(NoChargeLine::QUALITY_MEASURES_CATEGORY, 'CPT4', self::MEASURE_CODE));
    }

    public function testOtherHcpcsLineHasNdcFields(): void
    {
        $line = $this->addLine(self::DRUG_CODE);

        $this->assertSame('', $line['ndcnum'] ?? null);
        $this->assertSame('UN', $line['ndcuom'] ?? null);
    }

    public function testQualityMeasureLineHasNoNdcFields(): void
    {
        $line = $this->addLine(self::MEASURE_CODE, ['fee' => '0.00']);

        $this->assertArrayNotHasKey('ndcnum', $line);
        $this->assertArrayNotHasKey('ndc_info', $line);
    }

    public function testQualityMeasureLineWithAnNdcKeepsIt(): void
    {
        $line = $this->addLine(self::MEASURE_CODE, ['ndc_info' => 'N412345678901   UN1']);

        $this->assertSame('12345678901', $line['ndcnum'] ?? null);
    }
}
