<?php

/**
 * Tests for LenientBase64
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\LenientBase64;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LenientBase64Test extends TestCase
{
    #[DataProvider('inputs')]
    public function testDecodesLikeNonStrictBase64Decode(string $encoded, string $expected): void
    {
        self::assertSame($expected, LenientBase64::decode($encoded));
    }

    public function testNullDecodesToEmptyString(): void
    {
        self::assertSame('', LenientBase64::decode(null));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function inputs(): array
    {
        return [
            'empty' => ['', ''],
            'canonical' => ['YWJj', 'abc'],
            'padded' => ['YQ==', 'a'],
            'unpadded' => ['YQ', 'a'],
            'line-wrapped' => ["YWJj\r\nZGVm", 'abcdef'],
            'surrounding whitespace' => [" YWJj\n", 'abc'],
            'characters outside the alphabet are dropped' => ['YW!j', "\x61\x68"],
            'url-safe characters are dropped' => ['ab-_', "\x69"],
            'one pad of two' => ['YQ=', 'a'],
            'padding mid-string decodes through' => ['YQ==YWJj', "\x61\x06\x16\x26"],
            'a trailing partial quantum is dropped' => ['YWJjZ', 'abc'],
            'a lone character decodes to nothing' => ['Y', ''],
        ];
    }
}
