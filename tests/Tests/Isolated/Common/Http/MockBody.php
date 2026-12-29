<?php

/**
 * Simple mock for PSR-7-like response body
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

/**
 * Simple mock for PSR-7-like response body
 */
class MockBody implements \Stringable
{
    public function __construct(private readonly string $body)
    {
    }

    public function __toString(): string
    {
        return $this->body;
    }
}
