<?php

/**
 * Isolated tests for PendingUpgrades.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Utils;

use OpenEMR\Services\SoftwareVersion;
use OpenEMR\Services\Utils\PendingUpgrades;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PendingUpgradesTest extends TestCase
{
    /**
     * @param array{v_database: int, v_acl: int, v_realpatch: int} $installed
     */
    #[DataProvider('versionProvider')]
    public function testCompare(array $installed, bool $database, bool $acl, bool $patch): void
    {
        $software = new SoftwareVersion(
            major: 8,
            minor: 7,
            patch: 0,
            tag: '',
            realpatch: 2,
            database: 594,
            acl: 15,
        );

        $pending = PendingUpgrades::compare($software, $installed);

        $this->assertSame([$database, $acl, $patch], [$pending->database, $pending->acl, $pending->patch]);
        $this->assertSame($database || $acl || $patch, $pending->any());
    }

    /**
     * @return array<string, array{array{v_database: int, v_acl: int, v_realpatch: int}, bool, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function versionProvider(): array
    {
        return [
            'matches this release' => [['v_database' => 594, 'v_acl' => 15, 'v_realpatch' => 2], false, false, false],
            'older schema' => [['v_database' => 590, 'v_acl' => 15, 'v_realpatch' => 2], true, false, false],
            'newer schema' => [['v_database' => 600, 'v_acl' => 15, 'v_realpatch' => 2], true, false, false],
            'older access controls' => [['v_database' => 594, 'v_acl' => 14, 'v_realpatch' => 2], false, true, false],
            'newer access controls' => [['v_database' => 594, 'v_acl' => 16, 'v_realpatch' => 2], false, false, false],
            'patch not applied' => [['v_database' => 594, 'v_acl' => 15, 'v_realpatch' => 0], false, false, true],
            'newer patch recorded' => [['v_database' => 594, 'v_acl' => 15, 'v_realpatch' => 5], false, false, false],
            'everything behind' => [['v_database' => 500, 'v_acl' => 10, 'v_realpatch' => 0], true, true, true],
        ];
    }
}
