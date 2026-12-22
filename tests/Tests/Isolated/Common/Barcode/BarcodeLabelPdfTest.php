<?php

/**
 * Isolated tests for BarcodeLabelPdf.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Barcode;

use OpenEMR\Common\Barcode\BarcodeLabelPdf;
use OpenEMR\Common\Barcode\BarcodeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BarcodeLabelPdfTest extends TestCase
{
    public function testBuildsARotatedPdf(): void
    {
        $document = BarcodeLabelPdf::build(BarcodeType::Code128B, '12345');

        $this->assertStringStartsWith('%PDF-', $document);
        $this->assertStringContainsString('/Rotate 270', $document);
    }

    #[DataProvider('labelProvider')]
    public function testKeepsTheIdOnThePage(BarcodeType $type, string $code): void
    {
        $pdf = new class ('L', 'mm', [102, 252]) extends \FPDF {
            /** @var list<array{float, float}> where each printed text starts and ends */
            public array $texts = [];

            public function Text(mixed $x, mixed $y, mixed $txt): void
            {
                if (!is_float($x) || !is_string($txt)) {
                    throw new \UnexpectedValueException('Unexpected text arguments');
                }
                $width = $this->GetStringWidth($txt);
                if (!is_float($width)) {
                    throw new \UnexpectedValueException('Unexpected string width');
                }
                $this->texts[] = [$x, $x + $width];
                parent::Text($x, $y, $txt);
            }
        };
        $pdf->AddPage('L', [102, 252], 270);

        BarcodeLabelPdf::draw($pdf, $type, $code);

        $this->assertCount(1, $pdf->texts);
        [$start, $end] = $pdf->texts[0];
        $this->assertGreaterThanOrEqual(6.0, round($start, 6));
        $this->assertLessThanOrEqual(246.0, round($end, 6));
    }

    /**
     * @return array<string, array{BarcodeType, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function labelProvider(): array
    {
        return [
            'code128' => [BarcodeType::Code128B, '12345'],
            'long code128' => [BarcodeType::Code128B, str_repeat('W', 40)],
            'datamatrix' => [BarcodeType::DataMatrix, '12345'],
            'long datamatrix' => [BarcodeType::DataMatrix, str_repeat('W', 40)],
        ];
    }

    public function testRefusesTextTheTypeCannotEncode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BarcodeLabelPdf::build(BarcodeType::Ean8, 'ABC');
    }
}
