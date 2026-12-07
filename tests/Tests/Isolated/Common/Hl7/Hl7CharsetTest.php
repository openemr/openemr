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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Hl7CharsetTest extends TestCase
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
            'Latin-1' => ['8859/1', 'ISO-8859-1'],
            'Latin-9' => ['8859/15', 'ISO-8859-15'],
            'UTF-8' => ['UNICODE UTF-8', 'UTF-8'],
            'lowercase, with spaces around it' => [' unicode utf-8 ', 'UTF-8'],
            'a second repetition, which does not count' => ['8859/1~UNICODE UTF-8', 'ISO-8859-1'],
            'an ISO 8859 part that does not exist' => ['8859/99', null],
            'UTF-16, which this does not map' => ['UNICODE', null],
        ];
    }

    #[DataProvider('declaredCharsets')]
    public function testFromMsh18(string $msh18, ?string $encoding): void
    {
        $this->assertSame($encoding, Hl7Charset::fromMsh18($msh18, '~'));
    }

    public function testFromMsh18WithNoRepetitionDelimiter(): void
    {
        $this->assertSame('ISO-8859-1', Hl7Charset::fromMsh18('8859/1', ''));
    }

    /**
     * @return array<string, array{string, ?string, string}> the bytes, their encoding, then the UTF-8 text
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function texts(): array
    {
        return [
            'ASCII with no encoding' => ['Smith', null, 'Smith'],
            'UTF-8 with no encoding' => ["Jos\u{e9}", null, "Jos\u{e9}"],
            'Latin-1 bytes with no encoding' => ["Jos\xE9", null, "Jos\u{e9}"],
            'declared Latin-1' => ["Jos\xE9", 'ISO-8859-1', "Jos\u{e9}"],
            'declared Latin-1 whose bytes are also valid UTF-8' => ["\xC3\xA9", 'ISO-8859-1', "\u{c3}\u{a9}"],
            'declared Latin-9' => ["\xA4", 'ISO-8859-15', "\u{20ac}"],
            'declared UTF-8' => ["Jos\u{e9}", 'UTF-8', "Jos\u{e9}"],
            'declared UTF-8 that the bytes break' => ["Jos\xE9", 'UTF-8', "Jos\u{e9}"],
        ];
    }

    #[DataProvider('texts')]
    public function testToUtf8(string $text, ?string $encoding, string $utf8): void
    {
        $this->assertSame($utf8, Hl7Charset::toUtf8($text, $encoding));
    }

    public function testToUtf8KeepsDifferentBytesApart(): void
    {
        $this->assertNotSame(Hl7Charset::toUtf8("Jos\xE9", null), Hl7Charset::toUtf8("Jos\xE8", null));
    }

    public function testMatchKeyFieldsEncodeAsJson(): void
    {
        $fields = array_map(
            static fn(string $field): string => Hl7Charset::toUtf8($field, null),
            ['fname' => "Jos\xE9", 'lname' => "Mu\xF1oz"],
        );
        $this->assertSame(
            '{"fname":"Jos\u00e9","lname":"Mu\u00f1oz"}',
            json_encode($fields, JSON_THROW_ON_ERROR),
        );
    }
}
