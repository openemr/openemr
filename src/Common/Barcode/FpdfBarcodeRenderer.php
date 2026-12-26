<?php

/**
 * Draws a barcode onto an FPDF page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Barcode;

final readonly class FpdfBarcodeRenderer
{
    /**
     * @param float $moduleWidth width of one module, in the document's unit
     * @param float $rowHeight height of one row, in the document's unit
     */
    public function __construct(
        private float $moduleWidth,
        private float $rowHeight,
    ) {
        if ($moduleWidth <= 0 || $rowHeight <= 0) {
            throw new \InvalidArgumentException('Barcode module width and row height must be positive');
        }
    }

    /** Draws the barcode with its quiet zone starting at ($left, $top), in the document's unit. */
    public function draw(\FPDF $pdf, BarcodeGeometry $barcode, float $left, float $top): void
    {
        $pdf->SetFillColor(0, 0, 0);
        foreach ($barcode->rects as $rect) {
            $pdf->Rect(
                $left + $rect['x'] * $this->moduleWidth,
                $top + $rect['y'] * $this->rowHeight,
                $rect['w'] * $this->moduleWidth,
                $rect['h'] * $this->rowHeight,
                'F',
            );
        }
    }
}
