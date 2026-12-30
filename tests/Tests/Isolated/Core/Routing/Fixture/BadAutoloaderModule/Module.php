<?php

/**
 * A zend module fixture whose autoloader config names no autoloader class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing\Fixture\BadAutoloaderModule;

final class Module
{
    /**
     * @return array<string, array<never, never>>
     */
    public function getAutoloaderConfig(): array
    {
        return [__NAMESPACE__ . '\\NoSuchAutoloader' => []];
    }
}
