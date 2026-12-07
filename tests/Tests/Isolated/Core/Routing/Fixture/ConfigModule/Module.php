<?php

/**
 * A zend module fixture that Composer autoloads, with config in every scope.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing\Fixture\ConfigModule;

final class Module
{
    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return [
            'fixture' => ['source' => 'module', 'list' => ['module']],
            'service_manager' => [
                'services' => ['fixture.precedence' => 'config-key'],
            ],
            'controllers' => [
                'services' => ['fixture.controller' => new \stdClass()],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getServiceConfig(): array
    {
        return [
            'services' => [
                'fixture.precedence' => 'provider',
                'fixture.provider-only' => 'provider',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewHelperConfig(): array
    {
        return ['services' => ['fixtureHelper' => 'provider']];
    }
}
