<?php

/**
 * Isolated tests for document template field formatting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jasper Chen <jasperchen925@gmail.com>
 * @copyright Copyright (c) 2026 Jasper Chen <jasperchen925@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\DocumentTemplates;

use DOMDocument;
use OpenEMR\Services\DocumentTemplates\TemplateField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemplateFieldTest extends TestCase
{
    public function testRtfEscapesLabelAndValueAndScopesUnicodeFallbacks(): void
    {
        $field = TemplateField::format('rtf', 'A\B {x} & <y> é2😀z', 'Café {a}\b');
        self::assertSame(
            'Caf{\uc1\u233?} \{a\}\\\\b: A\\\\B \{x\} & <y> {\uc1\u233?}2{\uc1\u-10179?\u-8704?}z',
            $field,
        );
    }

    public function testRtfDelimitsLineBreaksAndTabs(): void
    {
        self::assertSame(
            'A\line B\line  C\tab D\tab  E',
            TemplateField::format('rtf', "A\r\nB\n C\tD\t E"),
        );
    }

    public function testRtfReplacesInvalidTextAndClosesTheFinalUnicodeRun(): void
    {
        self::assertSame(
            'A{\uc1\u-3?}B{\uc1\u-3?\u-3?\u-3?}C{\uc1\u-3?\u-3?\u233?}',
            TemplateField::format('rtf', "A\xFFB\0\x0B\x1FC\u{FFFE}\u{FFFF}é"),
        );
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function openDocumentProvider(): array
    {
        return [
            'text' => ['odt'],
            'template' => ['ott'],
            'spreadsheet' => ['ods'],
        ];
    }

    #[DataProvider('openDocumentProvider')]
    public function testOpenDocumentRoundTrip(string $extension): void
    {
        $label = 'A & <B>';
        $value = 'Café 😀 {x} \ &amp; "a" <b>';
        $field = TemplateField::format($extension, $value . "\r\n1\n2\xFFa\0b\x0Bc\u{FFFE}d\u{FFFF}e", $label);
        self::assertStringContainsString('<text:line-break />1<text:line-break />2', $field);

        $document = new DOMDocument();
        self::assertTrue($document->loadXML('<p xmlns:text="urn:test">' . $field . '</p>'));
        self::assertSame($label . ': ' . $value . "12�a�b�c�d�e", $document->textContent);
    }

    public function testHtmlKeepsTheOriginalLabelAndValueSubstitutions(): void
    {
        self::assertSame(
            "A & <B>: Café [and] [less]x[greater]\r\n",
            TemplateField::format('html', "Café & <x>\r\n", 'A & <B>'),
        );
    }

    public function testDatabaseScalars(): void
    {
        self::assertSame('', TemplateField::format('rtf', null));
        self::assertSame('ID: 0', TemplateField::format('odt', 0, 'ID'));
        self::assertSame('42', TemplateField::format('txt', 42));
    }
}
