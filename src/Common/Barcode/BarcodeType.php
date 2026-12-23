<?php

/**
 * The barcode symbologies OpenEMR draws: most linear ones encoded by mPDF's
 * barcode classes, and the rest by tc-lib-barcode where mPDF gets them wrong
 * or lacks them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Barcode;

use Com\Tecnick\Barcode\Barcode as TecnickBarcode;
use Composer\Pcre\Preg;
use Mpdf\Barcode;
use Mpdf\Barcode\Code128;
use Mpdf\Barcode\Code39;
use Mpdf\Barcode\Code93;
use Mpdf\Barcode\EanUpc;
use Mpdf\Barcode\I25;
use OpenEMR\BC\Deprecation;

enum BarcodeType
{
    /** Standard 2 of 5 with a check digit. */
    case Standard2of5;
    /** Interleaved 2 of 5 with a check digit, padded with a leading zero to an even length. */
    case Interleaved2of5;
    /** EAN-8: seven digits, or eight with a valid check digit. */
    case Ean8;
    /** EAN-13: twelve digits, or thirteen with a valid check digit. */
    case Ean13;
    /** UPC-A: eleven digits, or twelve with a valid check digit. */
    case UpcA;
    /** Code 11 with its C check digit, and K too for more than ten characters. */
    case Code11;
    /** Code 39 without a check digit; lowercase letters encode as uppercase. */
    case Code39;
    /** Code 93 with its C and K check characters; lowercase letters encode as uppercase. */
    case Code93;
    /** Code 128 with code set B: printable ASCII, upper and lower case. */
    case Code128B;
    /** Codabar between A start and stop characters. */
    case Codabar;
    /** MSI without a check digit. */
    case Msi;
    /**
     * Data Matrix ECC 200, square, drawn by tc-lib-barcode since mPDF has no 2D symbologies.
     *
     * @deprecated since 8.7.0; use Code128B, barcode_label_type 9. Scheduled for
     *             removal no earlier than 8.8.0.
     */
    case DataMatrix;

    /** Code 39 and Code 93 characters, before mPDF uppercases them. */
    private const CODE39_PATTERN = '/^[0-9A-Za-z .$\/+%-]+\z/';

    /**
     * The symbology a `barcode_label_type` global names, or null for none
     * ('0') and for any value this enum does not draw. Choosing Data Matrix
     * ('12') emits a deprecation notice.
     */
    public static function fromBarcodeLabelType(string $setting): ?self
    {
        return match ($setting) {
            '1' => self::Standard2of5,
            '2' => self::Interleaved2of5,
            '3' => self::Ean8,
            '4' => self::Ean13,
            '5' => self::UpcA,
            '6' => self::Code11,
            '7' => self::Code39,
            '8' => self::Code93,
            '9' => self::Code128B,
            '10' => self::Codabar,
            '11' => self::Msi,
            '12' => self::deprecatedDataMatrixSetting(),
            default => null,
        };
    }

    private static function deprecatedDataMatrixSetting(): self
    {
        Deprecation::emit('barcode_label_type 12 (datamatrix) is deprecated since 8.7.0, and a release no earlier than 8.8.0 removes it; choose another type, such as 9 (code128).');
        return self::DataMatrix;
    }

    public function canEncode(string $text): bool
    {
        return match ($this) {
            self::Standard2of5, self::Interleaved2of5, self::Msi => Preg::isMatch('/^\d+\z/', $text),
            self::Ean8 => self::isEanNumber($text, 8),
            self::Ean13 => self::isEanNumber($text, 13),
            self::UpcA => self::isEanNumber($text, 12),
            self::Code11 => Preg::isMatch('/^[0-9-]+\z/', $text),
            self::Code39, self::Code93 => Preg::isMatch(self::CODE39_PATTERN, $text),
            self::Code128B => Preg::isMatch('/^[\x20-\x7E]*\z/', $text),
            self::Codabar => Preg::isMatch('/^[0-9$:\/.+-]+\z/', $text),
            // one data codeword per character fits the largest symbol's 1558
            self::DataMatrix => Preg::isMatch('/^[\x20-\x7E]{1,1558}\z/', $text),
        };
    }

    /** Whether the symbol is a grid of square modules rather than a row of bars. */
    public function isTwoDimensional(): bool
    {
        return $this === self::DataMatrix;
    }

    /** @throws \InvalidArgumentException when canEncode() refuses the text */
    public function encode(string $text): BarcodeGeometry
    {
        if (!$this->canEncode($text)) {
            throw new \InvalidArgumentException(sprintf('%s cannot encode the given text', $this->name));
        }
        return $this->build($text);
    }

    /**
     * The text to print under the bars: what a scanner reads, minus the check
     * characters, except for EAN and UPC, whose check digit is part of the number.
     *
     * @throws \InvalidArgumentException when canEncode() refuses the text
     */
    public function humanReadable(string $text): string
    {
        if (!$this->canEncode($text)) {
            throw new \InvalidArgumentException(sprintf('%s cannot encode the given text', $this->name));
        }
        return match ($this) {
            self::Ean8 => self::withCheckDigit($text, 8),
            self::Ean13 => self::withCheckDigit($text, 13),
            self::UpcA => self::withCheckDigit($text, 12),
            self::Code39, self::Code93 => strtoupper($text),
            self::Standard2of5, self::Interleaved2of5, self::Code11, self::Code128B, self::Codabar, self::Msi, self::DataMatrix => $text,
        };
    }

    /**
     * Digits that mPDF draws as an EAN or UPC of $length digits: all but the
     * check digit, which mPDF computes, or all of them with a correct one.
     */
    private static function isEanNumber(string $text, int $length): bool
    {
        if (!Preg::isMatch('/^\d+\z/', $text)) {
            return false;
        }
        return match (strlen($text)) {
            $length - 1 => true,
            $length => self::withCheckDigit(substr($text, 0, -1), $length) === $text,
            default => false,
        };
    }

    /** Appends the EAN check digit when $digits lacks it. */
    private static function withCheckDigit(string $digits, int $length): string
    {
        return strlen($digits) === $length ? $digits : $digits . self::checkDigit($digits);
    }

    /**
     * The modulo 10 check digit EAN, UPC and 2 of 5 share, weighting digits
     * 3, 1, 3, ... from the right. mPDF and tc-lib-barcode weight 2 of 5
     * from the left, which is wrong for an even number of digits.
     */
    private static function checkDigit(string $digits): string
    {
        $sum = 0;
        foreach (str_split(strrev($digits)) as $position => $digit) {
            $sum += (ord($digit) - ord('0')) * ($position % 2 === 0 ? 3 : 1);
        }
        return (string) ((10 - $sum % 10) % 10);
    }

    private function build(string $text): BarcodeGeometry
    {
        return match ($this) {
            // mPDF's S25 draws 8 the same as 0, so tc-lib-barcode draws Standard 2 of 5
            self::Standard2of5 => self::tecnick('S25', $text . self::checkDigit($text), 10, 0),
            // mPDF pads to an even length with a leading zero, which the check digit ignores
            self::Interleaved2of5 => BarcodeGeometry::fromBarcode(new I25($text . self::checkDigit($text), 0, 2, false)),
            // mPDF's own EAN and UPC dimensions, from Mpdf\Barcode::getBarcode()
            self::Ean8 => BarcodeGeometry::fromBarcode(new EanUpc($text, 8, 7, 7, 0.33, 21.64)),
            self::Ean13 => BarcodeGeometry::fromBarcode(new EanUpc($text, 13, 11, 7, 0.33, 25.93)),
            self::UpcA => BarcodeGeometry::fromBarcode(new EanUpc($text, 12, 9, 9, 0.33, 25.91)),
            // mPDF writes a K check digit of 10 as "10" and then drops the stop character
            self::Code11 => self::tecnick('CODE11', $text, 10, 0),
            self::Code39 => BarcodeGeometry::fromBarcode(new Code39($text, 2)),
            self::Code93 => BarcodeGeometry::fromBarcode(new Code93($text)),
            // mPDF decodes character references such as &#65; before encoding; escaping
            // each & as one it decodes back to & keeps the text literal.
            self::Code128B => BarcodeGeometry::fromBarcode(new Code128(str_replace('&', '&#x26;', $text), 'B')),
            // mPDF's Codabar draws + with five wide elements instead of three; tc-lib-barcode
            // adds the A start and stop characters itself
            self::Codabar => self::tecnick('CODABAR', $text, 10, 0),
            // Mpdf\Barcode\Msi documents its code as an int, which would drop leading zeros
            self::Msi => BarcodeGeometry::fromBarcode((new Barcode())->getBarcode($text, 'MSI')),
            // ISO/IEC 16022 asks for a quiet zone one module wide
            self::DataMatrix => self::tecnick('DATAMATRIX', $text, 1, 1),
        };
    }

    /**
     * Draws a symbology with tc-lib-barcode.
     *
     * @param int<0, max> $quietColumns modules of light margin left and right
     * @param int<0, max> $quietRows rows of light margin above and below
     */
    private static function tecnick(string $type, string $text, int $quietColumns, int $quietRows): BarcodeGeometry
    {
        $grid = (new TecnickBarcode())->getBarcodeObj($type, $text)->getGridArray();
        return BarcodeGeometry::fromGrid(array_values(array_map(implode(...), $grid)), $quietColumns, $quietRows);
    }
}
