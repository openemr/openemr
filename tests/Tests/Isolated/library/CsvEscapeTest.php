<?php

/**
 * CsvEscapeTest
 *
 * Tests the csvEscape() function for CSV formula injection prevention.
 * Verifies that dangerous formula prefixes (=, +, -, @, \t, \r) are
 * properly neutralized in CSV cell values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 *
 * AI-Generated Code Notice: This file contains code generated with
 * assistance from Claude Code (Anthropic). The code has been reviewed
 * and tested by the contributor.
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvEscapeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $path = realpath(__DIR__ . '/../../../../library/htmlspecialchars.inc.php');
        if ($path === false) {
            self::markTestSkipped('htmlspecialchars.inc.php not found');
        }
        if (!function_exists('csvEscape')) {
            require_once $path;
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function safeValueProvider(): array
    {
        return [
            'plain text' => ['Hello World', '"Hello World"'],
            'numeric value' => ['12345', '"12345"'],
            'date with hyphen' => ['2024-01-15', '"2024-01-15"'],
            'email in middle' => ['user@example.com', '"user@example.com"'], // @ preserved when not leading
            'empty string' => ['', '""'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function formulaInjectionProvider(): array
    {
        return [
            'equals sign removed' => ['=CMD("calc")', '"CMD("calc")"'],
            'plus sign removed' => ['+CMD("calc")', '"CMD("calc")"'],
            'leading minus stripped' => ['-1+1', '"11"'], // - and + both removed
            'leading at stripped' => ['@SUM(A1:A10)', '"SUM(A1:A10)"'],
            'pipe removed' => ['|echo "test"', '"echo "test""'],
            'tab prefix stripped' => ["\t=1+1", '"11"'], // tab and = both removed
            'cr prefix stripped' => ["\r=1+1", '"11"'], // cr and = both removed
            'double quote removed' => ['"=1+1', '"11"'], // " and = both removed
        ];
    }

    #[DataProvider('safeValueProvider')]
    public function testSafeValues(string $input, string $expected): void
    {
        $this->assertSame($expected, csvEscape($input));
    }

    #[DataProvider('formulaInjectionProvider')]
    public function testFormulaInjectionPrevention(string $input, string $expected): void
    {
        $result = csvEscape($input);
        // Verify the result is quoted
        $this->assertStringStartsWith('"', $result);
        $this->assertStringEndsWith('"', $result);

        // Verify no dangerous prefixes remain after unquoting
        $unquoted = substr($result, 1, -1);
        if ($unquoted !== '') {
            $firstChar = $unquoted[0];
            $this->assertNotContains(
                $firstChar,
                ['=', '+', '-', '@', "\t", "\r"],
                "csvEscape() must neutralize leading formula injection characters, found: " . ord($firstChar)
            );
        }
    }

    public function testNullInputReturnsEmptyQuoted(): void
    {
        // csvEscape uses null coalescing on the input; intentionally testing null handling
        /** @phpstan-ignore argument.type */
        $this->assertSame('""', csvEscape(null));
    }

    /**
     * Verify that the tab character (\t) is handled as a formula injection vector.
     * This was a gap in the original implementation.
     */
    public function testTabPrefixIsStripped(): void
    {
        $result = csvEscape("\tmalicious");
        $unquoted = substr($result, 1, -1);
        $this->assertStringNotContainsString("\t", $unquoted[0] ?? '');
    }

    /**
     * Verify that the carriage return (\r) is handled as a formula injection vector.
     * This was a gap in the original implementation.
     */
    public function testCarriageReturnPrefixIsStripped(): void
    {
        $result = csvEscape("\rmalicious");
        $unquoted = substr($result, 1, -1);
        $this->assertFalse(str_starts_with($unquoted, "\r"));
    }

    /**
     * @return array<string, array{string, string}>
     * @codeCoverageIgnore Data providers run before coverage instrumentation.
     */
    public static function negativeNumberProvider(): array
    {
        return [
            'negative decimal' => ['-25.40', '"-25.40"'],
            'negative comma thousands' => ['-1,730.20', '"-1,730.20"'],
            'negative small' => ['-0.12', '"-0.12"'],
            'negative integer string' => ['-5', '"-5"'],
            'negative space thousands' => ['-1 730.20', '"-1 730.20"'],
            'negative space thousands comma decimal' => ['-1 730,20', '"-1 730,20"'],
            'negative large space groups' => ['-12 345 678.90', '"-12 345 678.90"'],
        ];
    }

    #[DataProvider('negativeNumberProvider')]
    public function testNegativeNumbersKeepSign(string $input, string $expected): void
    {
        $this->assertSame($expected, csvEscape($input));
    }

    /**
     * @return array<string, array{string}>
     * @codeCoverageIgnore Data providers run before coverage instrumentation.
     */
    public static function nonNumericMinusProvider(): array
    {
        return [
            'formula payload' => ["-2+3+cmd|' /C calc'!A0"],
            'double minus' => ['--5'],
            'minus then letter' => ['-5A'],
            'bare minus' => ['-'],
            'minus then dot' => ['-.5'],
            'trailing space' => ['-5 '],
            'trailing newline' => ["-5\n"],
            'scientific notation' => ['-1e5'],
            'minus then at' => ['-@5'],
            'invalid space group' => ['-5 5'],
            'two spaces' => ['-1  730'],
            'space after minus' => ['- 5'],
            'trailing space group' => ['-1 730 '],
            'tab in group' => ["-1\t730"],
            'no-break space group' => ["-1\u{00a0}730"],
            'narrow no-break space group' => ["-1\u{202f}730"],
            'four-digit first group' => ['-1234 567'],
        ];
    }

    #[DataProvider('nonNumericMinusProvider')]
    public function testNonNumericMinusStillStripped(string $input): void
    {
        $result = csvEscape($input);
        $this->assertStringStartsWith('"', $result);
        $this->assertStringEndsWith('"', $result);
        $unquoted = substr($result, 1, -1);
        if ($unquoted !== '') {
            $this->assertNotContains(
                $unquoted[0],
                ['=', '+', '-', '@', "\t", "\r"],
                'a non-numeric leading minus must still be stripped'
            );
        }
    }
}
