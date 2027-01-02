<?php

/**
 * Interface for mocking ADODB connection in tests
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
 * Interface for mocking ADODB connection in tests
 */
interface MockAdodbConnection
{
    public function qstr(string $value): string;
    public function Insert_ID(): int;
    public function Execute(string $sql, array|false $inputarr = false, bool $ignored = false): mixed;
    public function ExecuteNoLog(string $sql, array|false $inputarr = false): mixed;
    public function Affected_Rows(): int;
}
