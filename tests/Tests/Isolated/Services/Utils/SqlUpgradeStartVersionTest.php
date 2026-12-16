<?php

/**
 * Isolated tests for SqlUpgradeStartVersion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Utils;

use OpenEMR\Services\Utils\SqlUpgradeStartVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlUpgradeStartVersionTest extends TestCase
{
    private const AVAILABLE = ['8.2.0', '8.3.0', '8.4.0', '8.4.1', '8.5.0', '8.6.0'];

    /**
     * @param list<string> $expected
     */
    #[DataProvider('installedProvider')]
    public function testChoices(string $installed, array $expected): void
    {
        $this->assertSame($expected, SqlUpgradeStartVersion::choices(self::AVAILABLE, $installed));
    }

    /**
     * @return array<string, array{string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function installedProvider(): array
    {
        return [
            'a release with its own upgrade file' => ['8.4.0', ['8.4.0', '8.3.0']],
            'a patch release' => ['8.4.1', ['8.4.1', '8.4.0']],
            'a development build past the last file' => ['8.7.0', ['8.6.0', '8.5.0']],
            'a development build recorded at the last file' => ['8.6.0', ['8.6.0', '8.5.0']],
            'a version between two files' => ['8.4.5', ['8.4.1', '8.4.0']],
            'the oldest file' => ['8.2.0', ['8.2.0']],
            'older than every file' => ['8.1.0', []],
            'unknown version' => ['', []],
        ];
    }

    public function testSelectComparesVersionsNumerically(): void
    {
        $this->assertSame(['8.10.0', '8.9.0'], SqlUpgradeStartVersion::choices(['8.9.0', '8.10.0', '8.2.0'], '8.10.0'));
    }
}
