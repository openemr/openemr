<?php

/**
 * Isolated tests for PDF_Label on the setasign/fpdf package.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Pdf;

use PHPUnit\Framework\TestCase;

final class PdfLabelTest extends TestCase
{
    public function testDisablesPrintScalingInTheCatalog(): void
    {
        $pdf = new \PDF_Label('5160');
        $pdf->AddPage();
        $pdf->Add_Label('Jane Doe' . PHP_EOL . '123 Main St');

        $document = $pdf->Output('S');

        $this->assertIsString($document);
        $this->assertStringStartsWith('%PDF-', $document);
        $this->assertStringContainsString('/ViewerPreferences <</PrintScaling /None>>', $document);
    }

    public function testRejectsAnUnknownFormat(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('FPDF error: Unknown label format: ' . var_export('nope', true));

        new \PDF_Label('nope');
    }

    public function testRejectsAnUnsupportedFontSize(): void
    {
        $pdf = new \PDF_Label('5160');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('FPDF error: Invalid font size: 99');

        $pdf->Set_Font_Size(99);
    }
}
