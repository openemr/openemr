<?php

/**
 * Pins where strict base64_decode() and ParagonIE Base64::decode($s, true)
 * agree, which StrictBase64DecodeToConstantTimeRector relies on
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StrictBase64DecodeParityTest extends TestCase
{
    /**
     * A subclass makes Base64::decode() skip libsodium and use its pure-PHP path.
     *
     * @return class-string<Base64>
     */
    private static function pureDecoder(): string
    {
        return (new class extends Base64 {
        })::class;
    }

    #[DataProvider('agreeingInputs')]
    public function testDecodesTheSameBytes(string $input, string $expected): void
    {
        self::assertSame($expected, base64_decode($input, true));
        self::assertSame($expected, Base64::decode($input, true));
        self::assertSame($expected, self::pureDecoder()::decode($input, true));
    }

    #[DataProvider('rejectedInputs')]
    public function testThrowsWhereTheBuiltInReturnsFalse(string $input): void
    {
        self::assertFalse(base64_decode($input, true));
        foreach ([Base64::class, self::pureDecoder()] as $decoder) {
            try {
                $decoder::decode($input, true);
                self::fail($decoder . ' accepted ' . var_export($input, true));
            } catch (\RangeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * The rule skips files whose input may hold these, because the built-in
     * decodes them and Base64::decode() throws.
     */
    #[DataProvider('disagreeingInputs')]
    public function testThrowsWhereTheBuiltInDecodes(string $input, string $builtIn): void
    {
        self::assertSame($builtIn, base64_decode($input, true));
        foreach ([Base64::class, self::pureDecoder()] as $decoder) {
            try {
                $decoder::decode($input, true);
                self::fail($decoder . ' accepted ' . var_export($input, true));
            } catch (\RangeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function agreeingInputs(): array
    {
        return [
            'empty' => ['', ''],
            'padded, one byte' => ['YQ==', 'a'],
            'padded, two bytes' => ['YWI=', 'ab'],
            'three bytes' => ['YWJj', 'abc'],
            'unpadded, one byte' => ['YQ', 'a'],
            'unpadded, two bytes' => ['YWI', 'ab'],
            'plus and slash' => ['ab+/', 'i' . chr(0xBF) . chr(0xBF)],
        ];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedInputs(): array
    {
        return [
            'one pad of two' => ['YQ='],
            'three pads' => ['YQ==='],
            'padding mid-string' => ['YQ==YWJj'],
            'one character' => ['Y'],
            'five characters' => ['YWJjZ'],
            'only padding' => ['===='],
            'url-safe alphabet' => ['ab-_'],
            'punctuation' => ['YW!j'],
            'NUL byte' => ['YW' . chr(0) . 'Jj'],
            'non-ASCII byte' => ['YW' . chr(0xC3) . chr(0xA9) . 'Jj'],
            'data URI prefix' => ['data:image/png;base64,iVBORw0KGgo='],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function disagreeingInputs(): array
    {
        return [
            'space inside' => ['YW Jj', 'abc'],
            'leading space' => [' YWJj', 'abc'],
            'trailing space' => ['YWJj ', 'abc'],
            'trailing newline' => ['YWJj' . chr(10), 'abc'],
            'CRLF line break' => ['YWJj' . chr(13) . chr(10) . 'ZGVm', 'abcdef'],
            'tab' => ['YW' . chr(9) . 'Jj', 'abc'],
            'non-zero trailing bits, padded' => ['YR==', 'a'],
            'non-zero trailing bits, unpadded' => ['YR', 'a'],
        ];
    }
}
