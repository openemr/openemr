<?php

/**
 * A large patient form keeps every posted field, including a multiple
 * select whose brackets the browser percent-encodes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\RawPostParser;
use OpenEMR\Common\Http\RawPostParserException;
use OpenEMR\Common\Http\RawRequestBodyReader;
use PHPUnit\Framework\TestCase;

final class RawPostParserTest extends TestCase
{
    public function testEncodedBracketsAppend(): void
    {
        $parsed = $this->parse('a%5B%5D=1&a%5B%5D=2&a%5B%5D=3');

        $this->assertSame(['a' => ['1', '2', '3']], $parsed);
    }

    public function testRawBracketsAppendToo(): void
    {
        $parsed = $this->parse('a[]=1&a[]=2');

        $this->assertSame(['a' => ['1', '2']], $parsed);
    }

    public function testExplicitIndicesStayPut(): void
    {
        $parsed = $this->parse('b%5B0%5D=x&b%5B1%5D=y&c=z');

        $this->assertSame(['b' => ['x', 'y'], 'c' => 'z'], $parsed);
    }

    public function testANestedEmptyBracketAppends(): void
    {
        $parsed = $this->parse('group%5Bitem%5D%5B%5D=1&group%5Bitem%5D%5B%5D=2');

        $this->assertSame(['group' => ['item' => ['1', '2']]], $parsed);
    }

    public function testAnEmptyBracketInTheMiddleStartsANewRow(): void
    {
        $parsed = $this->parse('group%5B%5D%5Bitem%5D=1&group%5B%5D%5Bitem%5D=2');

        $this->assertSame(['group' => [['item' => '1'], ['item' => '2']]], $parsed);
    }

    public function testAnExplicitIndexAndAnEmptyBracketFollowPhp(): void
    {
        $this->assertSame(['a' => [5 => 'x', 6 => 'y']], $this->parse('a%5B5%5D=x&a%5B%5D=y'));
        $this->assertSame(['a' => ['y']], $this->parse('a%5B%5D=x&a%5B0%5D=y'));
        $this->assertSame(['a' => ['y', 'z']], $this->parse('a%5B0%5D=x&a%5B0%5D=y&a%5B%5D=z'));
    }

    public function testAScalarAndAListReplaceEachOther(): void
    {
        $this->assertSame(['a' => ['1']], $this->parse('a=foo&a%5B%5D=1'));
        $this->assertSame(['a' => 'foo'], $this->parse('a%5B%5D=1&a=foo'));
    }

    public function testADotInTheTopLevelNameBecomesAnUnderscore(): void
    {
        $parsed = $this->parse('a.b%5Bc.d%5D%5B%5D=1&a.b%5Bc.d%5D%5B%5D=2');

        $this->assertSame(['a_b' => ['c.d' => ['1', '2']]], $parsed);
    }

    public function testTheLastArrayIndexDoesNotStopTheRest(): void
    {
        $parsed = $this->parse('a%5B9223372036854775807%5D=1&a%5B%5D=2&b=3');

        $this->assertSame('3', $parsed['b']);
        $arm = $parsed['a'] ?? null;
        $this->assertIsArray($arm);
        $this->assertSame('1', $arm[PHP_INT_MAX]);
    }

    public function testALaterIndexDoesNotThrowAfterTheMaximum(): void
    {
        $parsed = $this->parse('a%5B9223372036854775807%5D=1&a%5B0%5D=2&a%5B%5D=3&b=4');

        $this->assertSame('4', $parsed['b']);
        $arm = $parsed['a'] ?? null;
        $this->assertIsArray($arm);
        $this->assertSame('1', $arm[PHP_INT_MAX]);
        $this->assertSame('2', $arm[0]);
        $this->assertArrayNotHasKey(1, $arm);
    }

    public function testAnUnclosedBracketStaysATopLevelName(): void
    {
        $this->assertSame(['foo' => 'old', 'foo_bar' => '1'], $this->parse('foo=old&foo%5Bbar=1'));
        $this->assertSame(['foo_bar' => '1'], $this->parse('foo%5Bbar=1'));
    }

    public function testJunkAfterABracketDoesNotWrapTheValue(): void
    {
        $this->assertSame(['a' => ['opt[2' => '1']], $this->parse('a%5Bopt%5B2%5D%5D=1'));
        $this->assertSame(['a' => ['b' => '1']], $this->parse('a%5Bb%5Dc=1'));
        $this->assertSame(['a' => ['z']], $this->parse('a%5B0%5D%5B1%5D=x&a%5B0%5Dy=z'));
    }

    public function testAnEmptyTopLevelNameIsIgnored(): void
    {
        $this->assertSame([], $this->parse('=1'));
        $this->assertSame([], $this->parse('%20=1'));
        $this->assertSame([], $this->parse('%5Ba%5D=1'));
    }

    public function testAShortBodyIsRefused(): void
    {
        $this->expectException(RawPostParserException::class);
        $this->parse('a=1', 20);
    }

    public function testMultipartIsRefused(): void
    {
        $reader = new RawRequestBodyReader('data://text/plain;base64,' . base64_encode('a=1'));
        $parser = new RawPostParser($reader, 'multipart/form-data; boundary=x');

        $this->expectException(RawPostParserException::class);
        $parser->parse();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parse(string $body, ?int $contentLength = null): array
    {
        $reader = new RawRequestBodyReader('data://text/plain;base64,' . base64_encode($body));

        return (new RawPostParser(
            $reader,
            'application/x-www-form-urlencoded',
            $contentLength,
        ))->parse();
    }
}
