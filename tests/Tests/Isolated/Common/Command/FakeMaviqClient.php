<?php

/**
 * Stand-in for MaviqClient that returns canned RestResponse objects without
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

use OpenEMR\Reminder\Maviq\MaviqClient;
use OpenEMR\Reminder\Maviq\RestResponse;

/**
 * Stand-in for MaviqClient that returns canned RestResponse objects without
 * touching the network. Supports multiple calls via an indexed queue.
 */
class FakeMaviqClient extends MaviqClient
{
    public string $siteId = '';
    public string $token = '';
    public string $endpoint = '';
    public int $calls = 0;

    /**
     * @param list<RestResponse> $responses
     */
    public function __construct(private readonly array $responses)
    {
        // Intentionally skip parent constructor — tests configure properties
        // directly via PhoneNotificationCommandStub::createMaviqClient().
    }

    /**
     * @param mixed $path
     * @param mixed $method
     * @param mixed $vars
     */
    public function sendRequest($path, $method = 'POST', $vars = []): RestResponse
    {
        $index = $this->calls;
        $this->calls++;
        if (!isset($this->responses[$index])) {
            throw new \RuntimeException('FakeMaviqClient ran out of canned responses');
        }
        return $this->responses[$index];
    }
}
