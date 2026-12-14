<?php

/**
 * A zend module fixture named by its own class rather than a Module class in its namespace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing\Fixture;

final class ClassNamedModule
{
    /**
     * @return array<string, bool>
     */
    public function getConfig(): array
    {
        return ['class_named' => true];
    }
}
