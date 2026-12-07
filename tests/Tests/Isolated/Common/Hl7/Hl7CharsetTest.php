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
use OpenEMR\Common\Utils\Json;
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
            'an ISO 8859 part that is not a number' => ['8859/X', null],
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
            'UTF-8 with no encoding' => ['José', null, 'José'],
            'Latin-1 bytes with no encoding' => ['Jos' . chr(0xE9), null, 'José'],
            'declared Latin-1' => ['Jos' . chr(0xE9), 'ISO-8859-1', 'José'],
            'declared Latin-1 whose bytes are also valid UTF-8' => [chr(0xC3) . chr(0xA9), 'ISO-8859-1', 'Ã©'],
            'declared Latin-9' => [chr(0xA4), 'ISO-8859-15', '€'],
            'declared UTF-8' => ['José', 'UTF-8', 'José'],
            'declared UTF-8 that the bytes break' => ['Jos' . chr(0xE9), 'UTF-8', 'José'],
        ];
    }

    #[DataProvider('texts')]
    public function testToUtf8(string $text, ?string $encoding, string $utf8): void
    {
        $this->assertSame($utf8, Hl7Charset::toUtf8($text, $encoding));
    }

    public function testToUtf8KeepsDifferentBytesApart(): void
    {
        $this->assertNotSame(
            Hl7Charset::toUtf8('Jos' . chr(0xE9), null),
            Hl7Charset::toUtf8('Jos' . chr(0xE8), null),
        );
    }

    public function testFieldsToUtf8ConvertsStringsAndPassesOthersThrough(): void
    {
        $this->assertSame(
            ['fname' => 'José', 'pid' => 42, 'mname' => null],
            Hl7Charset::fieldsToUtf8(['fname' => 'Jos' . chr(0xE9), 'pid' => 42, 'mname' => null], null),
        );
    }

    public function testMatchKeyFieldsEncodeAsJson(): void
    {
        $fields = Hl7Charset::fieldsToUtf8(['fname' => 'Jos' . chr(0xE9), 'lname' => 'Mu' . chr(0xF1) . 'oz'], null);
        $this->assertSame(['fname' => 'José', 'lname' => 'Muñoz'], Json::decode(Json::encode($fields)));
    }
}
