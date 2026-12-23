<?php

/**
 * Draws a barcode as an SVG image, for pages that show a barcode in HTML
 * rather than in a PDF.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Barcode;

final readonly class SvgBarcodeRenderer
{
    private const TEMPLATE = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %s %s" preserveAspectRatio="none" shape-rendering="crispEdges"><rect width="100%%" height="100%%" fill="#fff"/><g fill="#000">%s</g></svg>
        SVG;

    /**
     * @param positive-int $moduleWidth pixels per narrowest bar
     * @param positive-int $height pixels
     */
    public function __construct(
        private int $moduleWidth = 2,
        private int $height = 50,
    ) {
    }

    public function render(BarcodeGeometry $barcode): string
    {
        $rects = '';
        foreach ($barcode->rects as $rect) {
            $rects .= sprintf(
                '<rect x="%s" y="%s" width="%s" height="%s"/>',
                self::format($rect['x']),
                self::format($rect['y']),
                self::format($rect['w']),
                self::format($rect['h']),
            );
        }

        return sprintf(
            self::TEMPLATE,
            (int) ceil($barcode->width * $this->moduleWidth),
            $this->height,
            self::format($barcode->width),
            self::format($barcode->height),
            $rects,
        );
    }

    /** The SVG as a data URI, for an `<img src>`. */
    public function renderDataUri(BarcodeGeometry $barcode): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($this->render($barcode));
    }

    private static function format(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }
}
