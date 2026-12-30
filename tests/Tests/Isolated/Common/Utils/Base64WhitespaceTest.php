<?php

/**
 * Isolated tests for Base64Whitespace
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\Base64Whitespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Base64WhitespaceTest extends TestCase
{
    #[DataProvider('inputs')]
    public function testStripsOnlyTheWhitespaceStrictBase64DecodeSkipped(string $encoded, string $expected): void
    {
        self::assertSame($expected, Base64Whitespace::strip($encoded));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function inputs(): array
    {
        return [
            'canonical' => ['YWJj', 'YWJj'],
            'space and tab' => [' YW' . chr(9) . 'Jj ', 'YWJj'],
            'CRLF line breaks' => ['YWJj' . chr(13) . chr(10) . 'ZGVm' . chr(13) . chr(10), 'YWJjZGVm'],
            'other bytes are kept' => ['YW!j' . chr(11) . chr(12), 'YW!j' . chr(11) . chr(12)],
        ];
    }
}
