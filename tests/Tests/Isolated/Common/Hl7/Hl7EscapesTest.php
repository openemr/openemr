<?php

/**
 * Isolated tests for Hl7Escapes: escape sequences in received HL7 text, read as UTF-8.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Hl7;

use OpenEMR\Common\Hl7\Hl7Charset;
use OpenEMR\Common\Hl7\Hl7Escapes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Hl7EscapesTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string, string}> a segment, the encoding its message
     *     declares, and the text it holds
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function receivedText(): array
    {
        return [
            'Latin-1, declared' => ['JOS\XC9\\', 'Windows-1252', 'JOSÉ'],
            'Latin-1, not declared' => ['JOS\XC9\\', null, 'JOSÉ'],
            'UTF-8, declared' => ['JOS\XC389\\', 'UTF-8', 'JOSÉ'],
            'UTF-8, not declared' => ['JOS\XC389\\', null, 'JOSÉ'],
            'UTF-8 in a message that declares Latin-1' => ['JOS\XC389\\', 'Windows-1252', 'JOSÉ'],
            'UTF-8 with an escape for each byte' => ['JOS\XC3\\\X89\\', null, 'JOSÉ'],
            'Cyrillic' => ['\XB8D2D0DD\\', 'ISO-8859-5', 'Иван'],
            'lowercase digits' => ['Jos\Xe9\\', null, 'José'],
            'several escapes' => ['Mu\XF1\oz Garc\XED\a', null, 'Muñoz García'],
            'raw Latin-1 next to an escape' => ["Mu\xF1oz Garc\\XED\\a", null, 'Muñoz García'],
            'raw UTF-8 in a message whose escapes are Latin-1' => ['Muñoz Garc\XED\a', null, 'Muñoz García'],
            'an escaped component delimiter' => ['a\X5E\b', null, 'a^b'],
            'an escaped delimiter in the same escape as other text' => ['\X5EC9\\', null, '^É'],
            'an escaped carriage return' => ['a\X0D\b', null, "a\rb"],
            'an escaped escape character' => ['\E\XC9\E\\', null, '\XC9\\'],
            'an odd number of digits' => ['a\XC\b', null, 'a\XC\b'],
            'digits that are not hex' => ['a\XZZ\b', null, 'a\XZZ\b'],
            'no digits' => ['a\X\b', null, 'a\X\b'],
            'no closing backslash' => ['a\XC9', null, 'a\XC9'],
            'no escapes' => ['Smith', null, 'Smith'],
            'nothing' => ['', null, ''],
        ];
    }

    /**
     * Runs the steps receive_hl7_results() takes for each field.
     */
    #[DataProvider('receivedText')]
    public function testReceivedText(string $segment, ?string $declared, string $expected): void
    {
        $escapeCharset = Hl7Charset::forMessage([Hl7Escapes::hexToBytes($segment)], 0, $declared);
        $field = Hl7Charset::toUtf8($segment, Hl7Charset::forMessage([$segment], 0, $declared));
        $text = Hl7Escapes::decode(Hl7Escapes::nonAsciiToUtf8($field, $escapeCharset), '~');

        $this->assertSame($expected, $text);
    }

    public function testNonAsciiToUtf8KeepsDelimitersEscaped(): void
    {
        $field = Hl7Escapes::nonAsciiToUtf8('GARC\XCD\A\X5E\B^JOS\X5EC9\\', 'Windows-1252');

        $components = explode('^', $field);

        $this->assertSame(['GARCÍA\X5E\B', 'JOS\X5E\É'], $components);
        $this->assertSame('GARCÍA^B', Hl7Escapes::decode($components[0], '~'));
    }

    public function testDecodeLeavesBytesOfAnUnknownCharsetEscaped(): void
    {
        $this->assertSame('JOS\XC9\\', Hl7Escapes::decode('JOS\XC9\\', '~'));
    }

    /**
     * @return array<string, array{string, string}> escaped text, and what it decodes to
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function namedEscapes(): array
    {
        return [
            'component delimiter' => ['a\S\b', 'a^b'],
            'field delimiter' => ['a\F\b', 'a|b'],
            'repetition delimiter' => ['a\R\b', 'a~b'],
            'subcomponent delimiter' => ['a\T\b', 'a&b'],
            'escape character' => ['a\E\b', 'a\b'],
            'line break' => ['a\.br\b', "a\nb"],
            'all of them in a row' => ['\S\\\F\\\R\\\T\\\E\\\.br\\', "^|~&\\\n"],
            'an escaped sequence, which is decoded only once' => ['\E\F\E\\', '\F\\'],
            'highlighting, which is not supported' => ['\H\a\N\\', '\H\a\N\\'],
            'other formatting, which is not supported' => ['a\.sp2\b', 'a\.sp2\b'],
        ];
    }

    #[DataProvider('namedEscapes')]
    public function testDecodeNamedEscapes(string $escaped, string $expected): void
    {
        $this->assertSame($expected, Hl7Escapes::decode($escaped, "\n"));
    }

    public function testLongTextWithoutEscapesIsUnchanged(): void
    {
        $document = '^TEXT^PDF^Base64^' . str_repeat('JVBERi0x', 1_000_000);

        $this->assertSame($document, Hl7Escapes::nonAsciiToUtf8(Hl7Escapes::hexToBytes($document), 'UTF-8'));
    }

    public function testLongHexEscape(): void
    {
        $escaped = '\X' . str_repeat('C9', 500_000) . '\\';

        $this->assertSame(str_repeat('É', 500_000), Hl7Escapes::nonAsciiToUtf8($escaped, 'Windows-1252'));
    }
}
