<?php

/**
 * Subclass of SingletonB for the singleton trait tests
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 *
 * @author    Igor Mukhin <igor.mukhin@gmail.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Traits;

class SingletonC extends SingletonB
{
    protected function __construct(public readonly string $argument)
    {
    }

    protected static function createInstance(): static
    {
        return new self('argument');
    }
}
