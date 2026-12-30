<?php

/**
 * The merged configuration of the enabled zend modules, as the seam loads it
 * without laminas-mvc's ModuleManager.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Routing;

final readonly class ZendModuleConfig
{
    /**
     * @param list<string> $moduleNames enabled modules, in load order
     * @param array<array-key, mixed> $applicationConfig application.config.php as loaded
     * @param array<array-key, mixed> $config every module's getConfig() and config_glob_paths file, merged
     * @param array<value-of<ZendModuleServiceScope>, array<array-key, mixed>> $scopeConfig
     */
    public function __construct(
        public array $moduleNames,
        public array $applicationConfig,
        public array $config,
        private array $scopeConfig,
    ) {
    }

    /**
     * The service configuration for one container: the module providers'
     * output with the merged config key layered over it.
     *
     * @return array<array-key, mixed>
     */
    public function forScope(ZendModuleServiceScope $scope): array
    {
        return $this->scopeConfig[$scope->value] ?? [];
    }
}
