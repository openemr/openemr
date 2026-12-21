<?php

/**
 * Draws a barcode as an SVG image from the bars mPDF computes, for pages
 * that show a barcode in HTML rather than in a PDF.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Barcode;

use Mpdf\Barcode\BarcodeInterface;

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

    public function render(BarcodeInterface $barcode): string
    {
        $data = $barcode->getData();
        $quietLeft = self::number($data, 'lightmL');
        $totalWidth = $quietLeft + self::number($data, 'maxw') + self::number($data, 'lightmR');

        $rects = '';
        $x = $quietLeft;
        foreach (self::bars($data) as $bar) {
            if ($bar['t'] && $bar['w'] > 0) {
                $rects .= sprintf(
                    '<rect x="%s" y="%s" width="%s" height="%s"/>',
                    self::format($x),
                    self::format($bar['p']),
                    self::format($bar['w']),
                    self::format($bar['h']),
                );
            }
            $x += $bar['w'];
        }

        return sprintf(
            self::TEMPLATE,
            (int) ceil($totalWidth * $this->moduleWidth),
            $this->height,
            self::format($totalWidth),
            self::format(self::number($data, 'maxh')),
            $rects,
        );
    }

    /** The SVG as a data URI, for an `<img src>`. */
    public function renderDataUri(BarcodeInterface $barcode): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($this->render($barcode));
    }

    /**
     * mPDF mixes numbers and numeric strings: Code 128 bar widths are digits from its pattern table.
     *
     * @param mixed[] $data
     */
    private static function number(array $data, string $key): int|float
    {
        $value = $data[$key] ?? null;
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (!is_string($value) || !is_numeric($value)) {
            throw new \UnexpectedValueException(sprintf('Barcode data has no numeric "%s"', $key));
        }
        return $value + 0;
    }

    /**
     * Bars and spaces left to right: `t` is true for a bar, `w` is its width
     * in modules, `p` and `h` its top and height in rows.
     *
     * @param mixed[] $data
     * @return list<array{t: bool, w: int|float, h: int|float, p: int|float}>
     */
    private static function bars(array $data): array
    {
        $codes = $data['bcode'] ?? null;
        if (!is_array($codes)) {
            throw new \UnexpectedValueException('Barcode data has no bar list');
        }
        $bars = [];
        foreach ($codes as $code) {
            if (!is_array($code) || !is_bool($code['t'] ?? null)) {
                throw new \UnexpectedValueException('Barcode data has a malformed bar');
            }
            $bars[] = [
                't' => $code['t'],
                'w' => self::number($code, 'w'),
                'h' => self::number($code, 'h'),
                'p' => self::number($code, 'p'),
            ];
        }
        return $bars;
    }

    private static function format(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }
}
