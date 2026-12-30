<?php

/**
 * Isolated tests for Hl7Charset: HL7 text read in its declared character set, as UTF-8.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Hl7;

use OpenEMR\Common\Hl7\Hl7Charset;
use OpenEMR\Common\Hl7\UnsupportedCharsetException;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Hl7CharsetTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string}> MSH-18, then the encoding it maps to
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function declaredCharsets(): array
    {
        return [
            'none' => ['', null],
            'ASCII' => ['ASCII', null],
            'Latin-1, read as its Windows superset' => ['8859/1', 'Windows-1252'],
            'Latin-5' => ['8859/5', 'ISO-8859-5'],
            'Latin-9' => ['8859/15', 'ISO-8859-15'],
            'UTF-8' => ['UNICODE UTF-8', 'UTF-8'],
            'lowercase, with spaces around it' => [' unicode utf-8 ', 'UTF-8'],
            'a second repetition, which does not count' => ['8859/1~UNICODE UTF-8', 'Windows-1252'],
            'UTF-8 spelled as mbstring does' => ['UTF-8', 'UTF-8'],
            'UTF-8 without the hyphen' => ['UTF8', 'UTF-8'],
            'ISO 8859 spelled as mbstring does' => ['ISO-8859-1', 'Windows-1252'],
            'ISO 8859 without the first hyphen' => ['ISO8859-15', 'ISO-8859-15'],
        ];
    }

    #[DataProvider('declaredCharsets')]
    public function testFromMsh18(string $msh18, ?string $encoding): void
    {
        $this->assertSame($encoding, Hl7Charset::fromMsh18($msh18, '~'));
    }

    public function testFromMsh18WithNoRepetitionDelimiter(): void
    {
        $this->assertSame('ISO-8859-5', Hl7Charset::fromMsh18('8859/5', ''));
    }

    /**
     * @return array<string, array{string}> an MSH-18 naming a character set this cannot read
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unsupportedCharsets(): array
    {
        return [
            'an ISO 8859 part that does not exist' => ['8859/99'],
            'an ISO 8859 part that is not a number' => ['8859/1X'],
            'UCS-2' => ['UNICODE'],
            'UTF-16' => ['UNICODE UTF-16'],
            'GB 18030, whose second bytes can be delimiters' => ['GB 18030-2000'],
            'BIG-5' => ['BIG-5'],
            'JIS X 0208' => ['ISO IR87'],
        ];
    }

    #[DataProvider('unsupportedCharsets')]
    public function testFromMsh18RefusesACharsetItCannotRead(string $msh18): void
    {
        $this->expectException(UnsupportedCharsetException::class);
        Hl7Charset::fromMsh18($msh18, '~');
    }

    /**
     * @return array<string, array{list<string>, int, ?string, string}>
     *     the segments, where the MSH is, the declared encoding, then the encoding to read in
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function messages(): array
    {
        $latin1 = 'PID|1||||Mu' . chr(0xF1) . 'oz';
        return [
            'UTF-8 under a Latin-1 declaration' => [['MSH|^~\&', 'PID|1||||Muñoz'], 0, 'Windows-1252', 'UTF-8'],
            'Latin-1 under a Latin-1 declaration' => [['MSH|^~\&', $latin1], 0, 'Windows-1252', 'Windows-1252'],
            'Latin-1 with nothing declared' => [['MSH|^~\&', $latin1], 0, null, 'Windows-1252'],
            'UTF-8 with nothing declared' => [['MSH|^~\&', 'PID|1||||Muñoz'], 0, null, 'UTF-8'],
            'declared UTF-8 that the bytes break' => [['MSH|^~\&', $latin1], 0, 'UTF-8', 'UTF-8'],
            'Latin-1 in the next message, which does not count' => [
                ['MSH|^~\&', 'PID|1||||Muñoz', 'MSH|^~\&', $latin1],
                0,
                'Windows-1252',
                'UTF-8',
            ],
            'Latin-1 in this message, after a UTF-8 one' => [
                ['MSH|^~\&', 'PID|1||||Muñoz', 'MSH|^~\&', $latin1],
                2,
                'Windows-1252',
                'Windows-1252',
            ],
        ];
    }

    /**
     * @param list<string> $segments
     */
    #[DataProvider('messages')]
    public function testForMessage(array $segments, int $mshIndex, ?string $declared, string $encoding): void
    {
        $this->assertSame($encoding, Hl7Charset::forMessage($segments, $mshIndex, $declared));
    }

    public function testForMessageReadsAllCapsCyrillicInItsDeclaredCharset(): void
    {
        // In 8859/5, ТА is C2 B0, which is also valid UTF-8 for °. Another field gives it away.
        $segments = ['MSH|^~\&', 'PID|1||||' . chr(0xC2) . chr(0xB0) . '^' . chr(0xB8) . chr(0xD2)];
        $encoding = Hl7Charset::forMessage($segments, 0, 'ISO-8859-5');
        $this->assertSame('ТА', Hl7Charset::toUtf8(chr(0xC2) . chr(0xB0), $encoding));
    }

    /**
     * @return array<string, array{string, string, string}> the bytes, their encoding, then the UTF-8 text
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function texts(): array
    {
        return [
            'UTF-8' => ['José', 'UTF-8', 'José'],
            'UTF-8 cut in the middle of a character' => ['Muñoz r' . chr(0xC3), 'UTF-8', 'Muñoz r?'],
            'Latin-1' => ['Jos' . chr(0xE9), 'Windows-1252', 'José'],
            'a Windows curly quote' => ['O' . chr(0x92) . 'Neil', 'Windows-1252', 'O’Neil'],
            'Latin-9' => [chr(0xA4), 'ISO-8859-15', '€'],
        ];
    }

    #[DataProvider('texts')]
    public function testToUtf8(string $text, string $encoding, string $utf8): void
    {
        $this->assertSame($utf8, Hl7Charset::toUtf8($text, $encoding));
    }

    public function testFieldsToUtf8ReadsEachField(): void
    {
        $this->assertSame(
            ['PID', 'José', 'Muñoz'],
            Hl7Charset::fieldsToUtf8(['PID', 'Jos' . chr(0xE9), 'Mu' . chr(0xF1) . 'oz'], 'Windows-1252'),
        );
    }

    public function testFieldsEncodeAsJson(): void
    {
        $fields = Hl7Charset::fieldsToUtf8(['Jos' . chr(0xE9), 'Mu' . chr(0xF1) . 'oz'], 'Windows-1252');
        $this->assertSame(['José', 'Muñoz'], Json::decode(Json::encode($fields)));
    }
}
