<?php

/**
 * A barcode as dark rectangles on a grid of modules, quiet zone included,
 * so each renderer draws linear and two-dimensional symbols the same way.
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

final readonly class BarcodeGeometry
{
    /**
     * @param int|float $width in modules
     * @param int|float $height in rows
     * @param list<array{x: int|float, y: int|float, w: int|float, h: int|float}> $rects dark
     *        rectangles, in modules across and rows down from the top left
     */
    private function __construct(
        public int|float $width,
        public int|float $height,
        public array $rects,
    ) {
    }

    /**
     * Reads the bars mPDF computes for a linear barcode.
     *
     * @throws \UnexpectedValueException when mPDF's data lacks a field or has the wrong type
     */
    public static function fromBarcode(BarcodeInterface $barcode): self
    {
        $data = $barcode->getData();
        $quietLeft = self::number($data, 'lightmL');
        $width = $quietLeft + self::number($data, 'maxw') + self::number($data, 'lightmR');
        $height = self::number($data, 'maxh');

        $codes = $data['bcode'] ?? null;
        if (!is_array($codes)) {
            throw new \UnexpectedValueException('Barcode data has no bar list');
        }
        $rects = [];
        $x = $quietLeft;
        foreach ($codes as $code) {
            if (!is_array($code) || !is_bool($code['t'] ?? null)) {
                throw new \UnexpectedValueException('Barcode data has a malformed bar');
            }
            $w = self::number($code, 'w');
            $h = self::number($code, 'h');
            $p = self::number($code, 'p');
            if ($code['t'] && $w > 0) {
                $rects[] = ['x' => $x, 'y' => $p, 'w' => $w, 'h' => $h];
            }
            $x += $w;
        }
        return new self($width, $height, $rects);
    }

    /**
     * Reads a grid of modules, one row per string, '1' for a dark module,
     * and joins each row's adjacent dark modules into one rectangle.
     *
     * @param list<string> $rows
     * @param int<0, max> $quietColumns modules of light margin left and right
     * @param int<0, max> $quietRows rows of light margin above and below
     */
    public static function fromGrid(array $rows, int $quietColumns, int $quietRows): self
    {
        $columns = 0;
        $rects = [];
        foreach ($rows as $y => $row) {
            $columns = max($columns, strlen($row));
            $start = null;
            foreach ([...str_split($row), '0'] as $x => $module) {
                if ($module === '1') {
                    $start ??= $x;
                    continue;
                }
                if ($start !== null) {
                    $rects[] = ['x' => $start + $quietColumns, 'y' => $y + $quietRows, 'w' => $x - $start, 'h' => 1];
                    $start = null;
                }
            }
        }
        return new self($columns + 2 * $quietColumns, count($rows) + 2 * $quietRows, $rects);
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
}
