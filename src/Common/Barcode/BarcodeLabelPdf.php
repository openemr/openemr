<?php

/**
 * Builds the patient barcode label PDF.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Barcode;

/**
 * The label is a 102 x 252 mm portrait page that reads bottom to top: the
 * barcode with the patient ID printed under it. This class draws it upright on a
 * landscape page that the PDF viewer turns a quarter turn.
 */
final class BarcodeLabelPdf
{
    private const PAGE_WIDTH = 252;
    private const PAGE_HEIGHT = 102;
    private const MARGIN = 6;
    private const BARCODE_TOP = 10;
    /** The tallest barcode that leaves room for the text under it */
    private const MAX_BARCODE_HEIGHT = 54;
    private const LINEAR_HEIGHT = 40;
    private const TEXT_GAP = 33;
    private const FONT_SIZE = 28;

    /**
     * @throws \InvalidArgumentException when the type cannot encode the text
     */
    public static function build(BarcodeType $type, string $code): string
    {
        $pdf = new \FPDF('L', 'mm', [self::PAGE_HEIGHT, self::PAGE_WIDTH]);
        $pdf->AddPage('L', [self::PAGE_HEIGHT, self::PAGE_WIDTH], 270);
        self::draw($pdf, $type, $code);

        $document = $pdf->Output('S');
        if (!is_string($document)) {
            throw new \UnexpectedValueException('FPDF returned no document');
        }
        return $document;
    }

    /**
     * Draw the label on the current page, which must be a landscape page
     * sized in millimeters.
     *
     * @throws \InvalidArgumentException when the type cannot encode the text
     */
    public static function draw(\FPDF $pdf, BarcodeType $type, string $code): void
    {
        $barcode = $type->encode($code);
        $usableWidth = self::PAGE_WIDTH - 2 * self::MARGIN;
        $widthFit = $usableWidth / $barcode->width;
        if ($type->isTwoDimensional()) {
            // Four-millimeter square modules, smaller when the symbol would not fit
            $moduleWidth = min(4.0, $widthFit, self::MAX_BARCODE_HEIGHT / $barcode->height);
            $rowHeight = $moduleWidth;
        } else {
            // One millimeter per module, narrower when that would run off the page
            $moduleWidth = min(1.0, $widthFit);
            $rowHeight = self::LINEAR_HEIGHT / $barcode->height;
        }
        $center = self::PAGE_WIDTH / 2;
        $barcodeWidth = $barcode->width * $moduleWidth;
        $barcodeHeight = $barcode->height * $rowHeight;

        (new FpdfBarcodeRenderer($moduleWidth, $rowHeight))->draw($pdf, $barcode, $center - $barcodeWidth / 2, self::BARCODE_TOP);

        $text = $type->humanReadable($code);
        $pdf->SetFont('Arial', 'B', self::FONT_SIZE);
        $textWidth = self::stringWidth($pdf, $text);
        if ($textWidth > $usableWidth) {
            // Shrink a long ID so it stays on the page
            $pdf->SetFontSize(self::FONT_SIZE * $usableWidth / $textWidth);
            $textWidth = self::stringWidth($pdf, $text);
        }
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Text($center - $textWidth / 2, self::BARCODE_TOP + $barcodeHeight + self::TEXT_GAP, $text);
    }

    private static function stringWidth(\FPDF $pdf, string $text): float
    {
        $width = $pdf->GetStringWidth($text);
        if (!is_float($width)) {
            throw new \UnexpectedValueException('FPDF returned no string width');
        }
        return $width;
    }
}
