<?php

/**
 * Main-screen token check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Session;

use OpenEMR\Common\Session\MainScreenToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MainScreenTokenTest extends TestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyz012345';

    /**
     * @return array<string, array{?string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function matchProvider(): array
    {
        return [
            'missing expected token' => [null, self::TOKEN, false],
            'empty expected token' => ['', '', false],
            'empty presented token' => [self::TOKEN, '', false],
            'different token of the same length' => [self::TOKEN, substr(self::TOKEN, 0, -1) . '0', false],
            'different length is not compared as a match' => [self::TOKEN, 'short', false],
            'same token' => [self::TOKEN, self::TOKEN, true],
        ];
    }

    #[DataProvider('matchProvider')]
    public function testMatches(?string $expected, string $presented, bool $matches): void
    {
        $this->assertSame($matches, MainScreenToken::matches($expected, $presented));
    }
}
