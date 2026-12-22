<?php

/**
 * Isolated tests for the symbologies BarcodeType encodes through mPDF and tc-lib-barcode.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Barcode;

use OpenEMR\Common\Barcode\BarcodeGeometry;
use OpenEMR\Common\Barcode\BarcodeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BarcodeTypeTest extends TestCase
{
    #[DataProvider('labelTypeProvider')]
    public function testMapsTheBarcodeLabelTypeGlobal(string $setting, ?BarcodeType $expected): void
    {
        $this->assertSame($expected, BarcodeType::fromBarcodeLabelType($setting));
    }

    /**
     * @return array<string, array{string, ?BarcodeType}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function labelTypeProvider(): array
    {
        return [
            'none' => ['0', null],
            'std25' => ['1', BarcodeType::Standard2of5],
            'int25' => ['2', BarcodeType::Interleaved2of5],
            'ean8' => ['3', BarcodeType::Ean8],
            'ean13' => ['4', BarcodeType::Ean13],
            'upc' => ['5', BarcodeType::UpcA],
            'code11' => ['6', BarcodeType::Code11],
            'code39' => ['7', BarcodeType::Code39],
            'code93' => ['8', BarcodeType::Code93],
            'code128' => ['9', BarcodeType::Code128B],
            'codabar' => ['10', BarcodeType::Codabar],
            'msi' => ['11', BarcodeType::Msi],
            'datamatrix' => ['12', BarcodeType::DataMatrix],
            'empty' => ['', null],
            'unknown' => ['code128', null],
        ];
    }

    #[DataProvider('encodableProvider')]
    public function testCanEncode(BarcodeType $type, string $text, bool $expected): void
    {
        $this->assertSame($expected, $type->canEncode($text));
    }

    /**
     * @return array<string, array{BarcodeType, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encodableProvider(): array
    {
        return [
            'std25 digits' => [BarcodeType::Standard2of5, '12345', true],
            'std25 letter' => [BarcodeType::Standard2of5, '12A45', false],
            'std25 empty' => [BarcodeType::Standard2of5, '', false],
            'int25 digits' => [BarcodeType::Interleaved2of5, '1234', true],
            'int25 trailing newline' => [BarcodeType::Interleaved2of5, '1234' . PHP_EOL, false],
            'ean8 seven digits' => [BarcodeType::Ean8, '1234567', true],
            'ean8 with check digit' => [BarcodeType::Ean8, '12345670', true],
            'ean8 wrong check digit' => [BarcodeType::Ean8, '12345671', false],
            'ean8 too short' => [BarcodeType::Ean8, '123456', false],
            'ean13 twelve digits' => [BarcodeType::Ean13, '123456789012', true],
            'ean13 with check digit' => [BarcodeType::Ean13, '1234567890128', true],
            'ean13 wrong check digit' => [BarcodeType::Ean13, '1234567890120', false],
            'ean13 too long' => [BarcodeType::Ean13, '12345678901234', false],
            'upc eleven digits' => [BarcodeType::UpcA, '03600029145', true],
            'upc with check digit' => [BarcodeType::UpcA, '036000291452', true],
            'upc wrong check digit' => [BarcodeType::UpcA, '036000291453', false],
            'code11 digits and dash' => [BarcodeType::Code11, '12-34', true],
            'code11 letter' => [BarcodeType::Code11, '12A4', false],
            'code39 symbols' => [BarcodeType::Code39, 'AB-12 .$/+%', true],
            'code39 lowercase' => [BarcodeType::Code39, 'abc', true],
            'code39 asterisk' => [BarcodeType::Code39, 'AB*1', false],
            'code93 uppercase' => [BarcodeType::Code93, 'ABC-12', true],
            'code93 underscore' => [BarcodeType::Code93, 'AB_1', false],
            'codabar symbols' => [BarcodeType::Codabar, '12-$:/.+', true],
            'codabar start character' => [BarcodeType::Codabar, 'A123', false],
            'msi digits' => [BarcodeType::Msi, '12345', true],
            'msi hex letter' => [BarcodeType::Msi, '12AB', false],
            'datamatrix printable ascii' => [BarcodeType::DataMatrix, 'Pt-1001 &#65;', true],
            'datamatrix largest symbol' => [BarcodeType::DataMatrix, str_repeat('a', 1558), true],
            'datamatrix too long' => [BarcodeType::DataMatrix, str_repeat('a', 1559), false],
            'datamatrix empty' => [BarcodeType::DataMatrix, '', false],
            'datamatrix accented letter' => [BarcodeType::DataMatrix, 'café', false],
        ];
    }

    #[DataProvider('unencodableProvider')]
    public function testEncodeRefusesTextItCannotDraw(BarcodeType $type, string $text): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $type->encode($text);
    }

    /**
     * @return array<string, array{BarcodeType, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unencodableProvider(): array
    {
        return [
            'character mPDF has no pattern for' => [BarcodeType::Msi, '12AB'],
            'check digit mPDF rejects' => [BarcodeType::Ean13, '1234567890120'],
        ];
    }

    #[DataProvider('humanReadableProvider')]
    public function testHumanReadable(BarcodeType $type, string $text, string $expected): void
    {
        $this->assertSame($expected, $type->humanReadable($text));
    }

    /**
     * @return array<string, array{BarcodeType, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function humanReadableProvider(): array
    {
        return [
            'ean8 adds the check digit' => [BarcodeType::Ean8, '1234567', '12345670'],
            'ean13 adds the check digit' => [BarcodeType::Ean13, '123456789012', '1234567890128'],
            'upc adds the check digit' => [BarcodeType::UpcA, '03600029145', '036000291452'],
            'code39 prints what it encodes' => [BarcodeType::Code39, 'ab-1', 'AB-1'],
            'code93 prints what it encodes' => [BarcodeType::Code93, 'ab-1', 'AB-1'],
            'code128 keeps case' => [BarcodeType::Code128B, 'Pt-1001', 'Pt-1001'],
            'int25 leaves out its check digit' => [BarcodeType::Interleaved2of5, '12345', '12345'],
            'codabar leaves out its start and stop' => [BarcodeType::Codabar, '12345', '12345'],
            'datamatrix keeps case' => [BarcodeType::DataMatrix, 'Pt-1001', 'Pt-1001'],
        ];
    }

    /**
     * Bars from the BarCode Coder Library that library/classes/php-barcode.php
     * bundled, so labels scan as they did before mPDF drew them.
     */
    #[DataProvider('retiredLibraryProvider')]
    public function testDrawsTheBarsTheRetiredLibraryDrew(BarcodeType $type, string $text, string $expected): void
    {
        $rows = self::modules($type->encode($text));

        $this->assertCount(1, $rows);
        // the old library drew no quiet zone
        $this->assertSame($expected, trim($rows[0], '0'));
    }

    /**
     * @return array<string, array{BarcodeType, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function retiredLibraryProvider(): array
    {
        return [
            'int25' => [BarcodeType::Interleaved2of5, '12345', '10101101001010110011011010010100110101101001001101'],
            'int25 even length' => [BarcodeType::Interleaved2of5, '1234', '10101001011011010010011001010110100101101001101101'],
            'int25 every digit' => [BarcodeType::Interleaved2of5, '0123456789', '10101010110011001011010010101100110110100101001101001100101010010101100110100110100110101101'],
            'code11' => [BarcodeType::Code11, '12-34', '1011001011010110100101101011010110010101011011011010101011001'],
            'code39' => [BarcodeType::Code39, 'AB-12', '100101101101011010100101101011010010110100101011011011010010101101011001010110100101101101'],
            'codabar' => [BarcodeType::Codabar, '12-$:', '101100100101010110010101001011010100110101011001010110101101101011001001'],
            'codabar every symbol' => [BarcodeType::Codabar, '-$:/.+', '1011001001010100110101011001010110101101101101101011011011011010101101101101011001001'],
            'codabar every digit' => [BarcodeType::Codabar, '0123456789', '1011001001010101001101010110010101001011011001010101011010010110101001010010101101001011010100110101011010010101011001001'],
            'ean8' => [BarcodeType::Ean8, '1234567', '1010011001001001101111010100011010101001110101000010001001110010101'],
            'ean13' => [BarcodeType::Ean13, '123456789012', '10100100110111101001110101100010000101001000101010100100011101001110010110011011011001001000101'],
            'upc' => [BarcodeType::UpcA, '03600029145', '10100011010111101010111100011010001101000110101010110110011101001100110101110010011101101100101'],
            'code93' => [BarcodeType::Code93, 'ABC-12', '1010111101101010001101001001101000101001011101010010001010001001011011101101001001010111101'],
            'msi' => [BarcodeType::Msi, '12345', '1101001001001101001001101001001001101101001101001001001101001101001'],
        ];
    }

    /**
     * The retired library drew the start and stop with two-module wide bars
     * against three-module ones in the digits; this follows one ratio throughout.
     */
    public function testDrawsStandard2of5FromItsDigitPatterns(): void
    {
        $start = '1110111010';
        $eight = '11101010111010';
        $zero = '10101110111010';
        // 0 x 3 + 8 x 1 = 8, so the check digit is 2
        $two = '10111010101110';
        $stop = '111010111';

        $rows = self::modules(BarcodeType::Standard2of5->encode('80'));

        $this->assertSame([$start . $eight . $zero . $two . $stop], array_map(static fn(string $row): string => trim($row, '0'), $rows));
    }

    /**
     * 00000000007 has C = 7 and K = 10, which Code 11 writes as "-". mPDF
     * wrote "10" instead and dropped the stop character.
     */
    public function testDrawsCode11CheckDigitTenAsADash(): void
    {
        // A narrow space follows each character
        $start = '10110010';
        $zero = '1010110';
        $seven = '10100110';
        $dash = '1011010';
        $stop = '1011001';
        $expected = $start . str_repeat($zero, 10) . $seven . $seven . $dash . $stop;

        $rows = self::modules(BarcodeType::Code11->encode('00000000007'));

        $this->assertSame([$expected], array_map(static fn(string $row): string => trim($row, '0'), $rows));
    }

    public function testDrawsTheDataMatrixTheRetiredLibraryDrew(): void
    {
        $this->assertSame([
            '000000000000',
            '010101010100',
            '011011001110',
            '011000101100',
            '011001101010',
            '011001110000',
            '010000111110',
            '011010111100',
            '011100001110',
            '011011001000',
            '011111111110',
            '000000000000',
        ], self::modules(BarcodeType::DataMatrix->encode('12345')));
    }

    public function testOnlyDataMatrixIsTwoDimensional(): void
    {
        foreach (BarcodeType::cases() as $type) {
            $this->assertSame($type === BarcodeType::DataMatrix, $type->isTwoDimensional(), $type->name);
        }
    }

    /**
     * The geometry as rows of '1' for dark modules and '0' for light ones.
     *
     * @return list<string>
     */
    private static function modules(BarcodeGeometry $geometry): array
    {
        self::assertIsInt($geometry->width, 'a fractional width means a print ratio the old library did not use');
        self::assertIsInt($geometry->height);
        $rows = array_fill(0, $geometry->height, str_repeat('0', $geometry->width));
        foreach ($geometry->rects as $rect) {
            ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h] = $rect;
            self::assertIsInt($x);
            self::assertIsInt($y);
            self::assertIsInt($w);
            self::assertIsInt($h);
            for ($row = $y; $row < $y + $h; $row++) {
                $rows[$row] = substr_replace($rows[$row], str_repeat('1', $w), $x, $w);
            }
        }
        return array_values($rows);
    }
}
