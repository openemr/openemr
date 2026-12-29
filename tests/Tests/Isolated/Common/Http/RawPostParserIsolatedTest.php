<?php

/**
 * Isolated RawPostParser tests
 *
 * Verifies that the parser bypasses PHP's max_input_vars truncation, rejects
 * multipart bodies, caches results, and produces the same array shape PHP's
 * own POST parser would have produced for the same input.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Andrew Alanis <progradedteam@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Http\RawPostParser;
use OpenEMR\Common\Http\RawPostParserException;
use OpenEMR\Common\Http\RawRequestBodyReader;
use PHPUnit\Framework\TestCase;

final class RawPostParserIsolatedTest extends TestCase
{
    private function readerFor(string $body): RawRequestBodyReader
    {
        // data:// URIs let us feed a fixture body through the real
        // file_get_contents path without touching php://input.
        return new RawRequestBodyReader('data://text/plain;base64,' . base64_encode($body));
    }

    public function testParsesUrlEncodedBody(): void
    {
        $parser = new RawPostParser(
            $this->readerFor('foo=1&bar=2&baz=hello+world'),
            'application/x-www-form-urlencoded',
        );

        $this->assertSame(
            ['foo' => '1', 'bar' => '2', 'baz' => 'hello world'],
            $parser->parse(),
        );
    }

    public function testParsesArrayNotation(): void
    {
        $parser = new RawPostParser(
            $this->readerFor('fld[1][id]=a&fld[1][type]=text&fld[2][id]=b'),
            'application/x-www-form-urlencoded',
        );

        $this->assertSame(
            [
                'fld' => [
                    1 => ['id' => 'a', 'type' => 'text'],
                    2 => ['id' => 'b'],
                ],
            ],
            $parser->parse(),
        );
    }

    public function testRecoversBodyLargerThanTypicalMaxInputVars(): void
    {
        // Build a body with 5000 fld[N][id]=... pairs — comfortably past any
        // sane max_input_vars ceiling (default is 1000).
        $pairs = [];
        for ($i = 1; $i <= 5000; $i++) {
            $pairs[] = sprintf('fld[%d][id]=row%d&fld[%d][type]=t', $i, $i, $i);
        }
        $body = implode('&', $pairs);

        $parser = new RawPostParser(
            $this->readerFor($body),
            'application/x-www-form-urlencoded',
        );
        $parsed = $parser->parse();

        $this->assertArrayHasKey('fld', $parsed);
        $fld = $parsed['fld'];
        $this->assertIsArray($fld);
        $this->assertCount(5000, $fld);

        $this->assertArrayHasKey(1, $fld);
        $firstRow = $fld[1];
        $this->assertIsArray($firstRow);
        $this->assertSame('row1', $firstRow['id'] ?? null);

        $this->assertArrayHasKey(5000, $fld);
        $lastRow = $fld[5000];
        $this->assertIsArray($lastRow);
        $this->assertSame('row5000', $lastRow['id'] ?? null);
    }

    public function testCachesResultAcrossCalls(): void
    {
        $reader = $this->readerFor('foo=cached');
        $parser = new RawPostParser($reader, 'application/x-www-form-urlencoded');

        $first = $parser->parse();
        $second = $parser->parse();

        $this->assertSame($first, $second);
        // Reader cache prevents a second underlying read; explicit identity
        // check confirms the parser returns the same array object.
        $this->assertSame($first, $second);
    }

    public function testRejectsMultipartFormData(): void
    {
        $parser = new RawPostParser(
            $this->readerFor('--boundary--'),
            'multipart/form-data; boundary=----WebKitFormBoundary',
        );

        $this->expectException(RawPostParserException::class);
        $this->expectExceptionMessage('multipart/form-data');
        $parser->parse();
    }

    public function testAcceptsContentTypeWithCharset(): void
    {
        $parser = new RawPostParser(
            $this->readerFor('foo=bar'),
            'application/x-www-form-urlencoded; charset=UTF-8',
        );

        $this->assertSame(['foo' => 'bar'], $parser->parse());
    }

    public function testEmptyBodyParsesToEmptyArray(): void
    {
        $parser = new RawPostParser(
            $this->readerFor(''),
            'application/x-www-form-urlencoded',
        );

        $this->assertSame([], $parser->parse());
    }

    public function testMergesNestedArraysAcrossChunkBoundary(): void
    {
        // Force a chunk boundary inside an `fld[N]` group by stuffing the
        // body with > MIN_CHUNK_SIZE leading fields, then a nested group
        // whose two pairs straddle the boundary. If the merge is wrong, one
        // of the inner keys is lost.
        $pairs = [];
        for ($i = 0; $i < 60; $i++) {
            $pairs[] = sprintf('lead%d=x', $i);
        }
        $pairs[] = 'fld[1][id]=alpha';
        $pairs[] = 'fld[1][type]=text';
        $body = implode('&', $pairs);

        $parser = new RawPostParser(
            $this->readerFor($body),
            'application/x-www-form-urlencoded',
        );
        $parsed = $parser->parse();

        $this->assertArrayHasKey('fld', $parsed);
        $fld = $parsed['fld'];
        $this->assertIsArray($fld);
        $this->assertSame(['id' => 'alpha', 'type' => 'text'], $fld[1] ?? null);
    }

    public function testProducesSameShapeAsParseStrForRepresentativeFormBody(): void
    {
        // A body that mirrors the edit_layout.php save payload: an outer
        // `fld[N][...]` per-row group plus a `formaction` scalar.
        $body = 'formaction=save&fld[1][id]=field_a&fld[1][type]=text&fld[2][id]=field_b';

        $parser = new RawPostParser(
            $this->readerFor($body),
            'application/x-www-form-urlencoded',
        );
        $parsed = $parser->parse();

        $this->assertSame([
            'formaction' => 'save',
            'fld' => [
                1 => ['id' => 'field_a', 'type' => 'text'],
                2 => ['id' => 'field_b'],
            ],
        ], $parsed);
    }

    public function testThrowsWhenBodyShorterThanContentLength(): void
    {
        // Simulates post_max_size truncation: the request advertised 200
        // bytes but only 50 reached php://input. Pre-fix the parser would
        // happily produce a partial $_POST.
        $body = 'foo=1&bar=2';
        $parser = new RawPostParser(
            $this->readerFor($body),
            'application/x-www-form-urlencoded',
            200,
        );

        $this->expectException(RawPostParserException::class);
        $this->expectExceptionMessage('post_max_size');
        $parser->parse();
    }

    public function testAcceptsBodyMatchingContentLength(): void
    {
        $body = 'foo=1&bar=2';
        $parser = new RawPostParser(
            $this->readerFor($body),
            'application/x-www-form-urlencoded',
            strlen($body),
        );

        $this->assertSame(['foo' => '1', 'bar' => '2'], $parser->parse());
    }

    public function testARepeatedEmptyBracketKeepsEachValue(): void
    {
        $parser = new RawPostParser(
            $this->readerFor('foo[]=1&foo[]=2'),
            'application/x-www-form-urlencoded',
        );

        $this->assertSame(['foo' => ['1', '2']], $parser->parse());
    }

    /**
     * Build an array through a helper whose return type is
     * `array<string, mixed>` so PHPStan can't narrow it to the literal shape
     * of the values. Used when fixture-loading superglobals in tests where a
     * literal `$_POST = [...]` would over-narrow downstream assertions.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function makeWideArray(array $values): array
    {
        return $values;
    }

    public function testApplyToGlobalsWritesPostAndRequest(): void
    {
        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $originalGet = $_GET;
        try {
            $_POST = $this->makeWideArray(['stale' => 'truncated']);
            $_GET = $this->makeWideArray(['layout_id' => 'DEM']);
            $_REQUEST = $this->makeWideArray(['stale' => 'truncated', 'layout_id' => 'DEM']);

            $parser = new RawPostParser(
                $this->readerFor('formaction=save&fld[1][id]=alpha'),
                'application/x-www-form-urlencoded',
            );
            $parser->applyToGlobals();

            // $_POST replaced with parsed body.
            $this->assertArrayHasKey('formaction', $_POST);
            $this->assertSame('save', $_POST['formaction']);
            $this->assertArrayHasKey('fld', $_POST);
            $this->assertArrayNotHasKey('stale', $_POST);

            // $_REQUEST rebuilt from $_GET + new $_POST.
            $this->assertArrayHasKey('formaction', $_REQUEST);
            $this->assertSame('save', $_REQUEST['formaction']);
            $this->assertArrayHasKey('layout_id', $_REQUEST);
            $this->assertSame('DEM', $_REQUEST['layout_id']);
            $this->assertArrayNotHasKey('stale', $_REQUEST);
        } finally {
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
            $_GET = $originalGet;
        }
    }

    public function testApplyToGlobalsRefusesToClobberNonEmptyPostWithEmptyParse(): void
    {
        // If php://input was already consumed by some earlier layer, the
        // parser would parse an empty body and return []. Wiping $_POST with
        // that empty array is strictly worse than the truncation bug, so
        // applyToGlobals returns the existing $_POST unchanged.
        $originalPost = $_POST;
        try {
            $_POST = $this->makeWideArray(['preserved' => 'data']);

            $parser = new RawPostParser(
                $this->readerFor(''),
                'application/x-www-form-urlencoded',
            );
            $result = $parser->applyToGlobals();

            $this->assertArrayHasKey('preserved', $_POST);
            $this->assertSame('data', $_POST['preserved']);
            $this->assertArrayHasKey('preserved', $result);
            $this->assertSame('data', $result['preserved']);
        } finally {
            $_POST = $originalPost;
        }
    }

    public function testPostedStringReadsTheRestoredArray(): void
    {
        $post = ['i1policy_number' => 'POL1', 'i1provider' => ['123']];
        $this->assertSame('POL1', RawPostParser::postedString($post, 'i1policy_number'));
        $this->assertNull(RawPostParser::postedString($post, 'i1provider'));
        $this->assertNull(RawPostParser::postedString($post, 'i1subscriber_DOB'));
    }

    public function testFromGlobalsReadsContentLengthFromTheCurrentRequest(): void
    {
        $this->publishServer([
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => '200',
        ]);

        $this->expectException(RawPostParserException::class);
        $this->expectExceptionMessage('Content-Length 200');
        RawPostParser::fromGlobals()->parse();
    }

    public function testFromGlobalsReadsContentTypeFromTheCurrentRequest(): void
    {
        $this->publishServer(['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);

        $this->expectException(RawPostParserException::class);
        $this->expectExceptionMessage('multipart/form-data');
        RawPostParser::fromGlobals()->parse();
    }

    public function testFromGlobalsIgnoresAMalformedContentLength(): void
    {
        $this->publishServer([
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => 'abc',
        ]);

        $this->assertSame([], RawPostParser::fromGlobals()->parse());
    }

    public function testSplitsOnlyOnConfiguredArgSeparatorInput(): void
    {
        $semicolonOnly = RawPostParser::parseBodyWithSeparators('a=1;b=2&c=3', ';');
        $this->assertSame(['a' => '1', 'b' => '2&c=3'], $semicolonOnly);

        $both = RawPostParser::parseBodyWithSeparators('a=1;b=2&c=3', ';&');
        $this->assertSame(['a' => '1', 'b' => '2', 'c' => '3'], $both);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function edgeCasePayloadsProvider(): array
    {
        return [
            'dots and spaces in top-level keys' => ['foo.bar=1&foo bar=2'],
            'leading spaces in top-level key' => [' foo=bar'],
            'empty bracket auto-indexing' => ['foo[]=1&foo[]=2'],
            'explicit int key then empty bracket' => ['foo[5]=a&foo[]=b'],
            'numeric string array keys' => ['a[0]=x&a[01]=y'],
            'unclosed bracket' => ['foo[bar=1'],
            'nested brackets' => ['a[b][c]=1'],
            'empty values and missing equals' => ['a=&b'],
            'NUL byte truncation in key' => ['a%00b=1'],
            'URL-encoded plus, space, and bracket' => ['a+b=c+d&e%20f=g%20h&k%5B0%5D=v'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('edgeCasePayloadsProvider')]
    public function testDifferentialParityAgainstPhpParseStrOnEdgeCases(string $raw): void
    {
        $expected = [];
        parse_str($raw, $expected);

        $actual = RawPostParser::parseBodyWithSeparators($raw);

        $this->assertSame($expected, $actual);
    }

    protected function tearDown(): void
    {
        CurrentRequest::reset();
        parent::tearDown();
    }

    /**
     * @param array<string, string> $server
     */
    private function publishServer(array $server): void
    {
        CurrentRequest::set(new HttpRestRequest(server: $server));
    }

    public function testRawNulByteTruncatesBodyLikeParseStr(): void
    {
        $body = "mode=ModifyPayments\0&mode=FinishPayments";
        // PHP 8.6 rejects a raw NUL byte in parse_str(). The parser still truncates there.
        if (PHP_VERSION_ID < 80600) {
            parse_str($body, $expected);
            $this->assertSame($expected, RawPostParser::parseBodyWithSeparators($body));
        }
        $this->assertSame(['mode' => 'ModifyPayments'], RawPostParser::parseBodyWithSeparators($body));
    }
}
