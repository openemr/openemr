<?php

/**
 * Isolated tests for SvgBarcodeRenderer, BarcodeGeometry's reading of mPDF
 * data, and BarcodeType's Code 128.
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
use OpenEMR\Common\Barcode\SvgBarcodeRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SvgBarcodeRendererTest extends TestCase
{
    public function testCode128BDrawsTheSameModulesAsTheRetiredRequisitionScript(): void
    {
        $svg = new \SimpleXMLElement((new SvgBarcodeRenderer())->render(BarcodeType::Code128B->encode('123456')));

        // Start B, the six digits, check digit "0" (531 mod 103 = 16), and stop,
        // as interface/forms/requisition/barcode.php wrote them.
        $expected = implode('', ['211214', '123221', '223211', '221132', '221231', '213212', '223112', '123122', '2331112']);
        $this->assertSame($expected, self::runLengths($svg));
    }

    public function testSizesTheImageByModuleWidthWithTheQuietZones(): void
    {
        $svg = new \SimpleXMLElement((new SvgBarcodeRenderer(3, 40))->render(BarcodeType::Code128B->encode('123456')));

        // start, six digits and a check digit of 11 modules each, a 13-module stop, and 10 quiet modules each side
        $this->assertSame('0 0 121 1', (string) $svg['viewBox']);
        $this->assertSame('363', (string) $svg['width']);
        $this->assertSame('40', (string) $svg['height']);
        $bars = $svg->g->rect;
        $this->assertSame('10', (string) $bars[0]['x']);
    }

    public function testDataUriCarriesTheSvg(): void
    {
        $renderer = new SvgBarcodeRenderer();
        $barcode = BarcodeType::Code128B->encode('A1b2');

        $this->assertSame(
            'data:image/svg+xml;base64,' . base64_encode($renderer->render($barcode)),
            $renderer->renderDataUri($barcode),
        );
    }

    public function testFormatsFractionalGeometryWithoutTrailingZeros(): void
    {
        $barcode = $this->createStub(BarcodeInterface::class);
        $barcode->method('getData')->willReturn([
            'lightmL' => 0.5,
            'lightmR' => 0,
            'maxw' => 2.25,
            'maxh' => 3,
            'bcode' => [
                ['t' => true, 'w' => 1.25, 'h' => 2, 'p' => 0.5],
                ['t' => false, 'w' => 1, 'h' => 1, 'p' => 0],
                ['t' => true, 'w' => 0, 'h' => 1, 'p' => 0],
            ],
        ]);

        $svg = new \SimpleXMLElement((new SvgBarcodeRenderer(4, 30))->render(BarcodeGeometry::fromBarcode($barcode)));

        $this->assertSame('0 0 2.75 3', (string) $svg['viewBox']);
        $this->assertSame('11', (string) $svg['width']);
        $bar = $svg->g->rect[0];
        $this->assertSame(['0.5', '0.5', '1.25', '2'], [(string) $bar['x'], (string) $bar['y'], (string) $bar['width'], (string) $bar['height']]);
        $this->assertCount(1, $svg->g->rect);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('malformedDataProvider')]
    public function testRejectsMalformedBarcodeData(array $data, string $message): void
    {
        $barcode = $this->createStub(BarcodeInterface::class);
        $barcode->method('getData')->willReturn($data);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        BarcodeGeometry::fromBarcode($barcode);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedDataProvider(): array
    {
        $valid = ['lightmL' => 10, 'lightmR' => 10, 'maxw' => 1, 'maxh' => 1, 'bcode' => [['t' => true, 'w' => 1, 'h' => 1, 'p' => 0]]];
        return [
            'missing quiet zone' => [array_diff_key($valid, ['lightmL' => true]), 'no numeric "lightmL"'],
            'non-numeric width' => [['maxw' => 'wide'] + $valid, 'no numeric "maxw"'],
            'array width' => [['maxw' => [1]] + $valid, 'no numeric "maxw"'],
            'missing bar list' => [array_diff_key($valid, ['bcode' => true]), 'no bar list'],
            'bar is not an array' => [['bcode' => ['bar']] + $valid, 'malformed bar'],
            'bar has no type' => [['bcode' => [['w' => 1, 'h' => 1, 'p' => 0]]] + $valid, 'malformed bar'],
            'bar has no width' => [['bcode' => [['t' => true, 'h' => 1, 'p' => 0]]] + $valid, 'no numeric "w"'],
        ];
    }

    #[DataProvider('code128BTextProvider')]
    public function testCode128BCanEncodeOnlyPrintableAscii(string $text, bool $expected): void
    {
        $this->assertSame($expected, BarcodeType::Code128B->canEncode($text));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function code128BTextProvider(): array
    {
        return [
            'digits' => ['482913', true],
            'mixed printable ascii' => ['A1b2 ~&;', true],
            'character reference' => ['12&#65;', true],
            'empty' => ['', true],
            'accented letter' => ['café', false],
            'trailing newline' => ['482913' . PHP_EOL, false],
            'delete control character' => ['48' . chr(127) . '13', false],
        ];
    }

    #[DataProvider('characterReferenceProvider')]
    public function testCode128BEncodesCharacterReferencesLiterally(string $text): void
    {
        // Eleven modules for the start character, each character of the text, and
        // the check character, thirteen for the stop, and ten of quiet zone each side.
        // A decoded reference would encode fewer characters and draw a shorter barcode.
        $this->assertSame(11 * (strlen($text) + 2) + 13 + 20, BarcodeType::Code128B->encode($text)->width);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function characterReferenceProvider(): array
    {
        return [
            'decimal' => ['12&#65;'],
            'hex' => ['12&#x41;'],
            'the escape itself' => ['&#x26;'],
            'bare ampersand' => ['a&b'],
        ];
    }

    public function testCode128BRefusesToEncodeTextItCannotDraw(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BarcodeType::Code128B->encode('café');
    }

    /**
     * Bar and space widths, left to right, read back from the drawn rectangles.
     */
    private static function runLengths(\SimpleXMLElement $svg): string
    {
        $runs = '';
        $end = null;
        foreach ($svg->g->rect as $rect) {
            $x = self::wholeNumber($rect['x']);
            $width = self::wholeNumber($rect['width']);
            if ($end !== null) {
                $runs .= $x - $end;
            }
            $runs .= $width;
            $end = $x + $width;
        }
        return $runs;
    }

    private static function wholeNumber(?\SimpleXMLElement $attribute): int
    {
        $value = (string) $attribute;
        self::assertTrue(ctype_digit($value), sprintf('"%s" is not a whole number', $value));
        return (int) $value;
    }
}
