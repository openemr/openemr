<?php

/**
 * Isolated tests for FpdfBarcodeRenderer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Barcode;

use Mpdf\Barcode\BarcodeInterface;
use OpenEMR\Common\Barcode\BarcodeGeometry;
use OpenEMR\Common\Barcode\BarcodeType;
use OpenEMR\Common\Barcode\FpdfBarcodeRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FpdfBarcodeRendererTest extends TestCase
{
    public function testDrawsEachBarAfterTheQuietZone(): void
    {
        $barcode = $this->createStub(BarcodeInterface::class);
        $barcode->method('getData')->willReturn([
            'lightmL' => 2,
            'lightmR' => 2,
            'maxw' => 4.5,
            'maxh' => 2,
            'bcode' => [
                ['t' => true, 'w' => '1', 'h' => 2, 'p' => 0],
                ['t' => false, 'w' => 1.5, 'h' => 2, 'p' => 0],
                ['t' => true, 'w' => 2, 'h' => 1, 'p' => 1],
                ['t' => true, 'w' => 0, 'h' => 2, 'p' => 0],
            ],
        ]);
        // Records the rectangles drawn instead of writing them
        $pdf = new class ('L', 'mm', [102, 252]) extends \FPDF {
            /** @var list<list<mixed>> */
            public array $rects = [];

            public function Rect(mixed $x, mixed $y, mixed $w, mixed $h, mixed $style = ''): void
            {
                $this->rects[] = [$x, $y, $w, $h, $style];
            }
        };

        (new FpdfBarcodeRenderer(0.5, 5))->draw($pdf, BarcodeGeometry::fromBarcode($barcode), 3, 7);

        $this->assertSame([
            [4.0, 7.0, 0.5, 10.0, 'F'],
            [5.25, 12.0, 1.0, 5.0, 'F'],
        ], $pdf->rects);
    }

    public function testWritesTheBarsIntoThePage(): void
    {
        $pdf = new \FPDF('L', 'mm', [102, 252]);
        $pdf->AddPage();

        (new FpdfBarcodeRenderer(1, 40))->draw($pdf, BarcodeType::Code128B->encode('123456'), 10, 10);

        $document = $pdf->Output('S');
        $this->assertIsString($document);
        $this->assertStringStartsWith('%PDF-', $document);
    }

    #[DataProvider('nonPositiveSizeProvider')]
    public function testRejectsANonPositiveSize(float $moduleWidth, float $rowHeight): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FpdfBarcodeRenderer($moduleWidth, $rowHeight);
    }

    /**
     * @return array<string, array{float, float}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonPositiveSizeProvider(): array
    {
        return [
            'zero module width' => [0.0, 40.0],
            'negative height' => [1.0, -1.0],
        ];
    }
}
