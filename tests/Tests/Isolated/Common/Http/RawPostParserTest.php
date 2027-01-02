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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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

    public function testTheConfiguredPairSeparatorMatchesPhp(): void
    {
        $body = 'a=1;b=2&c=3';

        // Native $_POST splits on '&' only, even when arg_separator.input includes ';'.
        $this->assertSame(['a' => '1;b=2', 'c' => '3'], $this->parse($body));
    }

    public function testANulEndsTheFieldName(): void
    {
        $body = 'a%00x=1&b=2&%00a=1&ab%5Bc%00d%5D=1&a%00%5Bb%5D=1';

        $this->assertSame(['a' => '1', 'b' => '2', 'ab_c' => '1'], $this->parse($body));
    }

    public function testASpaceOnlyIndexAppends(): void
    {
        $this->assertSame(['a' => ['1', '2']], $this->parse('a[%20]=1&a[%20]=2'));
        $this->assertSame(['a' => ['1', '2']], $this->parse('a[%09]=1&a[%09]=2'));
        $this->assertSame(['a' => ['  ' => '2']], $this->parse('a[%20%20]=1&a[%20%20]=2'));
        $this->assertSame(['a' => [['x' => '1']]], $this->parse('a[%20][x]=1'));
    }

    public function testNestingPastTheLimitDropsThatField(): void
    {
        $configured = ini_get('max_input_nesting_level');
        $this->assertIsString($configured);
        $depth = (int) $configured;
        $kept = 'a' . str_repeat('[b]', $depth) . '=1&c=2';
        $dropped = 'a' . str_repeat('[b]', $depth + 1) . '=1&c=2';
        $expected = '1';
        for ($i = 0; $i < $depth; $i++) {
            $expected = ['b' => $expected];
        }

        $this->assertSame(['a' => $expected, 'c' => '2'], $this->parse($kept));
        $this->assertSame(['c' => '2'], $this->parse($dropped));
        $this->assertArrayNotHasKey('a', $this->parse($dropped));
        $this->assertSame('2', $this->parse($dropped)['c']);
    }

    public function testABracketInsideAnIndexIsNotAnotherLevel(): void
    {
        $body = 'a[' . str_repeat('[', 64) . ']=1';

        $this->assertSame(['a' => [str_repeat('[', 64) => '1']], $this->parse($body));
    }

    public function testAnUnclosedBracketIsStillAName(): void
    {
        $body = 'a' . str_repeat('[', 65) . '=1';

        $this->assertSame(['a' . str_repeat('_', 65) => '1'], $this->parse($body));
    }

    public function testTextBetweenBracketsEndsTheChain(): void
    {
        $body = 'a[b]x' . str_repeat('[c]', 64) . '=1';

        $this->assertSame(['a' => ['b' => '1']], $this->parse($body));
    }

    public function testADeepNameDoesNotEraseAnEarlierField(): void
    {
        $configured = ini_get('max_input_nesting_level');
        $this->assertIsString($configured);
        $body = 'a[x]=0&a' . str_repeat('[b]', ((int) $configured) + 1) . '=1&c=2';

        $this->assertSame(['a' => ['x' => '0'], 'c' => '2'], $this->parse($body));
    }

    public function testAnUnclosedBracketAfterTheLimitDropsThatField(): void
    {
        $configured = ini_get('max_input_nesting_level');
        $this->assertIsString($configured);
        $depth = (int) $configured;
        $kept = 'a' . str_repeat('[b]', $depth - 1) . '[c=1&d=2';
        $dropped = 'a' . str_repeat('[b]', $depth) . '[c=1&d=2';
        $expected = '1';
        for ($i = 0; $i < $depth - 1; $i++) {
            $expected = ['b' => $expected];
        }

        $keptName = $depth === 1 ? 'a_c' : 'a';
        $this->assertSame([$keptName => $expected, 'd' => '2'], $this->parse($kept));
        $this->assertSame(['d' => '2'], $this->parse($dropped));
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

    public function testALongIndexAtTheNestingLimitIsKept(): void
    {
        $index = str_repeat('z', 200_000);
        $configured = ini_get('max_input_nesting_level');
        $this->assertIsString($configured);
        $depth = (int) $configured;
        $name = 'a' . str_repeat('[b]', $depth - 1) . '[' . $index . ']';
        $parsed = $this->parse($name . '=1');

        $node = $parsed['a'] ?? null;
        for ($level = 0; $level < $depth - 1; $level++) {
            $this->assertIsArray($node);
            $node = $node['b'] ?? null;
        }
        $this->assertIsArray($node);
        $this->assertSame('1', $node[$index] ?? null);
    }

    public function testTooManySeparatorsAreRefused(): void
    {
        $body = str_repeat('a=1&', 200000) . 'b=2';
        $this->expectException(RawPostParserException::class);
        RawPostParser::parseBodyWithSeparators($body, '&');
    }

    public function testTooManySemicolonSeparatorsAreRefused(): void
    {
        $body = str_repeat('a=1;', 200000) . 'b=2';
        $this->expectException(RawPostParserException::class);
        RawPostParser::parseBodyWithSeparators($body, ';');
    }

    public function testTooManyNestedArraysAreRefused(): void
    {
        $configured = ini_get('max_input_nesting_level');
        $limit = ctype_digit((string) $configured) ? (int) $configured : 64;
        // Stay within the configured nesting limit so the fields are parsed
        // and the array budget, not the nesting skip, decides the result.
        $depth = max(1, min(20, $limit));
        $parts = [];
        // Each accepted field creates one array per bracket level, up to the
        // nesting limit. Size the body from the array budget so a low nesting
        // limit or a large memory limit still exceeds that budget.
        $rawLimit = ini_get('memory_limit');
        $bytes = 256 * 1024 * 1024;
        if ($rawLimit !== '' && $rawLimit !== '-1') {
            $bytes = max(self::memoryLimitBytes($rawLimit), 1);
        }
        $arrayBudget = max(1000, intdiv(min(256 * 1024 * 1024, $bytes), 4096));
        $fields = intdiv($arrayBudget, $depth) + 2;
        for ($i = 0; $i < $fields; $i++) {
            $parts[] = 'a' . $i . str_repeat('[b]', $depth) . '=1';
        }
        $body = implode('&', $parts);
        $this->expectException(RawPostParserException::class);
        $this->expectExceptionMessage('Raw POST body nests too many arrays.');
        RawPostParser::parseBodyWithSeparators($body, '&');
    }

    public function testAnOversizedFieldAfterAnotherFieldIsRefused(): void
    {
        $fieldBytes = 1100 * 1024;
        $limitRaw = ini_get('memory_limit');
        if ($limitRaw !== '' && $limitRaw !== '-1') {
            $room = self::memoryLimitBytes($limitRaw) - memory_get_usage(true);
            if ($room < $fieldBytes * 3) {
                $this->markTestSkipped('Not enough memory left to build the oversized field.');
            }
        }
        $body = http_build_query(['csrf_token_form' => 'tok', 'note' => str_repeat('x', $fieldBytes)]);
        $previous = ini_get('memory_limit');
        $used = memory_get_usage(true);
        $target = (int) ceil(($used + 2 * 1024 * 1024) / (1024 * 1024));
        $changed = false;
        if (in_array($previous, ['', '-1'], true) || self::memoryLimitBytes($previous) > $used + 2 * 1024 * 1024) {
            $changed = ini_set('memory_limit', $target . 'M') !== false;
        }
        try {
            $this->expectException(RawPostParserException::class);
            $this->expectExceptionMessage('Raw POST field is too large for the available memory.');
            RawPostParser::parseBodyWithSeparators($body, '&');
        } finally {
            unset($body);
            if ($changed) {
                ini_set('memory_limit', $previous);
            }
        }
    }

    private static function memoryLimitBytes(string $raw): int
    {
        return ini_parse_quantity($raw);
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMemoryLimitWithTrailingSpaceOrHexQuantityStillAllowsLargeForm(): void
    {
        $pairs = [];
        for ($i = 0; $i < 1500; $i++) {
            $pairs[] = "f{$i}={$i}";
        }
        $body = implode('&', $pairs);

        $previous = ini_get('memory_limit');
        try {
            foreach (['256M ', '0x10000000'] as $setting) {
                if (ini_set('memory_limit', $setting) === false) {
                    $this->fail("Could not set memory_limit to {$setting}");
                }
                $parsed = $this->parse($body);
                $this->assertCount(1500, $parsed);
                $this->assertSame('1499', $parsed['f1499']);
            }
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    public function testPreservesMbstringEncodingTranslationWhenEnabled(): void
    {
        if (!extension_loaded('mbstring')) {
            $this->markTestSkipped('mbstring extension is not loaded');
        }
        $autoload = __DIR__ . '/../../../../../vendor/autoload.php';
        $script = 'require ' . var_export($autoload, true) . '; '
            . ('$p = ' . \OpenEMR\Common\Http\RawPostParser::class . '::parseBodyWithSeparators("form_lname=Andr%E9&cl%E9=val%E9"); ')
            . 'echo bin2hex((string) $p["form_lname"]) . "|" . bin2hex((string) ($p["cl\xC3\xA9"] ?? ""));';

        $process = new Process([
            PHP_BINARY,
            '-d', 'display_errors=0',
            '-d', 'mbstring.encoding_translation=1',
            '-d', 'mbstring.http_input=',
            '-d', 'input_encoding=ISO-8859-1',
            '-d', 'internal_encoding=UTF-8',
            '-r', $script,
        ]);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('416e6472c3a9|76616cc3a9', trim($process->getOutput()));
    }
}
