<?php

/**
 * Isolated tests for the deprecated Data Matrix barcode type.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Barcode;

use ErrorException;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Barcode\BarcodeLabelPdf;
use OpenEMR\Common\Barcode\BarcodeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @deprecated since 8.7.0; delete this test along with BarcodeType::DataMatrix.
 */
final class BarcodeTypeDataMatrixTest extends TestCase
{
    private DeprecationMode $originalMode;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Error;
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
    }

    public function testTheSettingEmitsADeprecation(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: barcode_label_type 12 (datamatrix) is deprecated');

        BarcodeType::fromBarcodeLabelType('12');
    }

    public function testTheSettingStillSelectsDataMatrix(): void
    {
        Deprecation::$mode = DeprecationMode::Warning;
        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $type = BarcodeType::fromBarcodeLabelType('12');
        } finally {
            restore_error_handler();
        }

        $this->assertSame(BarcodeType::DataMatrix, $type);
        $this->assertCount(1, $notices);
    }

    #[DataProvider('encodableProvider')]
    public function testCanEncode(string $text, bool $expected): void
    {
        $this->assertSame($expected, BarcodeType::DataMatrix->canEncode($text));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encodableProvider(): array
    {
        return [
            'printable ascii' => ['Pt-1001 &#65;', true],
            'largest symbol' => [str_repeat('a', 1558), true],
            'too long' => [str_repeat('a', 1559), false],
            'empty' => ['', false],
            'accented letter' => ['café', false],
        ];
    }

    public function testKeepsCaseInTheHumanReadableText(): void
    {
        $this->assertSame('Pt-1001', BarcodeType::DataMatrix->humanReadable('Pt-1001'));
    }

    public function testDrawsTheDataMatrixTheRetiredLibraryDrew(): void
    {
        $geometry = BarcodeType::DataMatrix->encode('12345');

        self::assertIsInt($geometry->width);
        self::assertIsInt($geometry->height);
        $rows = array_fill(0, $geometry->height, str_repeat('0', $geometry->width));
        foreach ($geometry->rects as ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h]) {
            self::assertIsInt($x);
            self::assertIsInt($y);
            self::assertIsInt($w);
            self::assertIsInt($h);
            for ($row = $y; $row < $y + $h; $row++) {
                $rows[$row] = substr_replace($rows[$row], str_repeat('1', $w), $x, $w);
            }
        }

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
        ], array_values($rows));
    }

    public function testOnlyDataMatrixIsTwoDimensional(): void
    {
        foreach (BarcodeType::cases() as $type) {
            $this->assertSame($type === BarcodeType::DataMatrix, $type->isTwoDimensional(), $type->name);
        }
    }

    #[DataProvider('labelProvider')]
    public function testBuildsALabel(string $code): void
    {
        $this->assertStringStartsWith('%PDF-', BarcodeLabelPdf::build(BarcodeType::DataMatrix, $code));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function labelProvider(): array
    {
        return [
            'short' => ['12345'],
            'long' => [str_repeat('W', 40)],
        ];
    }
}
