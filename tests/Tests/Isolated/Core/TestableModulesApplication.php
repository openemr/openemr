<?php

/**
 * Loads modules from in-memory rows and records the ones it disables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core;

use OpenEMR\Core\ModulesApplication;

final class TestableModulesApplication extends ModulesApplication
{
    /** @var list<array<string, mixed>> */
    public static array $rows = [];

    /** @var list<mixed> */
    public static array $disabledModuleIds = [];

    public static function reset(): void
    {
        self::$rows = [];
        self::$disabledModuleIds = [];
    }

    protected static function fetchEnabledZendModules(): array
    {
        return self::$rows;
    }

    protected static function forceDisableZendModule(mixed $moduleId): void
    {
        self::$disabledModuleIds[] = $moduleId;
    }
}
