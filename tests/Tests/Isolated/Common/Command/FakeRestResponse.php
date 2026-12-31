<?php

/**
 * RestResponse double whose constructor skips the real XML/curl parsing
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Reminder\Maviq\RestResponse;

/**
 * RestResponse double whose constructor skips the real XML/curl parsing
 * and only sets the properties the command consumes.
 */
class FakeRestResponse extends RestResponse
{
    public function __construct(bool $isError, string $errorMessage = '')
    {
        // Deliberately skip parent constructor (which parses XML from curl
        // output). The command reads only IsError and ErrorMessage.
        $this->IsError = $isError;
        $this->ErrorMessage = $errorMessage;
    }
}
