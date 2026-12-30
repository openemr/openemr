<?php

/**
 * Abstract class for mocking ADODB result set in tests
 *
 * @category  Test
 * @package   OpenEMR\Tests\Unit\Common\Logging
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 * @link      https://www.open-emr.org
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Common\Logging;

/**
 * Abstract class for mocking ADODB result set in tests
 */
abstract class MockAdodbResultSet
{
    public bool $EOF = true;

    abstract public function FetchRow(): array|false;
}
