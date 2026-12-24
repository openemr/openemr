<?php

/**
 * Tests the array shape that XmlExtended gives the CDA and CCD imports.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cda;

use OpenEMR\Services\Cda\XmlExtended;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class XmlExtendedTest extends TestCase
{
    /**
     * Each document gives the array the import code expects.
     *
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('documentProvider')]
    public function readsDocumentIntoArray(string $xml, array $expected): void
    {
        self::assertSame($expected, (new XmlExtended())->fromString($xml));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function documentProvider(): array
    {
        return [
            'empty string' => ['', []],
            'root name and attributes are dropped' => ['<a k="1"><b>x</b></a>', ['b' => 'x']],
            'prolog is skipped' => ['<?xml version="1.0"?><!-- c --><?p x?><a><b>x</b></a>', ['b' => 'x']],
            'single element is not a list' => ['<a><b><c>x</c></b></a>', ['b' => ['c' => 'x']]],
            'repeated element is a list' => ['<a><b>x</b><b>y</b><b>z</b></a>', ['b' => ['x', 'y', 'z']]],
            'empty element is an empty array' => ['<a><b/><b>x</b></a>', ['b' => [[], 'x']]],
            'attributes join the children' => ['<a><b k="1"><c>x</c></b></a>', ['b' => ['c' => 'x', 'k' => '1']]],
            'text beside attributes' => ['<a><b k="1">x</b></a>', ['b' => ['_' => 'x', 'k' => '1']]],
            'attribute wins over child' => ['<a><id id="1"><id>2</id></id></a>', ['id' => ['id' => '1']]],
            'text beside elements is dropped' => ['<a>t<b>x</b>u</a>', ['b' => 'x']],
            'cdata is text' => ['<a><b><![CDATA[<z>]]></b></a>', ['b' => '<z>']],
        ];
    }

    /**
     * A document that can't give an array is an error, not an empty result.
     */
    #[Test]
    #[DataProvider('unusableDocumentProvider')]
    public function rejectsUnusableDocument(string $xml): void
    {
        $this->expectException(\RuntimeException::class);
        (new XmlExtended())->fromString($xml);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableDocumentProvider(): array
    {
        return [
            'not well formed' => ['<a><b></a>'],
            'not xml' => ['plain text'],
            'root has only text' => ['<a>x</a>'],
            'root is empty' => ['<a/>'],
        ];
    }

    /**
     * The caller's error handler is back in place after a failed parse.
     */
    #[Test]
    public function restoresErrorHandlerAfterFailure(): void
    {
        $handler = static fn(): bool => true;
        set_error_handler($handler);
        try {
            (new XmlExtended())->fromString('<a><b></a>');
            self::fail('Expected a RuntimeException');
        } catch (\RuntimeException) {
            self::assertSame($handler, set_error_handler(null));
            restore_error_handler();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * A malformed or truncated document is an error even when libxml internal errors are on, and the
     * caller's setting is back in place afterwards.
     */
    #[Test]
    #[DataProvider('malformedWithInternalErrorsProvider')]
    public function rejectsMalformedDocumentWithInternalErrorsOn(string $xml): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            (new XmlExtended())->fromString($xml);
            self::fail('Expected a RuntimeException');
        } catch (\RuntimeException) {
            self::assertTrue(libxml_use_internal_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedWithInternalErrorsProvider(): array
    {
        return [
            'mismatched end tag' => ['<a><b>x</b><c></a>'],
            'large and truncated' => ['<a>' . str_repeat('<b>x</b>', 20000) . '<c>y'],
        ];
    }

    /**
     * A file that doesn't exist is an error.
     */
    #[Test]
    public function rejectsMissingFile(): void
    {
        $this->expectException(\RuntimeException::class);
        (new XmlExtended())->fromFile(__DIR__ . '/no-such-file.xml');
    }

    /**
     * A document that uses XInclude is rejected, so nothing is imported without the included data.
     */
    #[Test]
    #[DataProvider('xincludeProvider')]
    public function rejectsXInclude(string $xml): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('XInclude is not supported');
        (new XmlExtended())->fromString($xml);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function xincludeProvider(): array
    {
        return [
            'nested element' => [
                '<a xmlns:xi="http://www.w3.org/2001/XInclude"><b><xi:include parse="text" href="c.xml"/></b></a>',
            ],
            'root element' => [
                '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="c.xml"><b>x</b></xi:include>',
            ],
        ];
    }

    /**
     * A text node over libxml's 10 MB limit reads by default and is rejected when huge documents are off.
     */
    #[Test]
    public function hugeTextNeedsHugeDocuments(): void
    {
        $text = str_repeat('x', 10_000_001);
        $xml = '<a><b>' . $text . '</b></a>';

        self::assertSame(['b' => $text], (new XmlExtended())->fromString($xml));

        $this->expectException(\RuntimeException::class);
        (new XmlExtended(allowHugeDocuments: false))->fromString($xml);
    }
}
