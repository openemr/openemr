<?php

/**
 * Simple mock for PSR-7-like response used by OeHttpResponse tests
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
 * Simple mock for PSR-7-like response used by OeHttpResponse tests
 */
class MockResponse
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        private readonly string $body = '',
        private readonly int $statusCode = 200,
        private readonly array $headers = [],
    ) {
    }

    public function getBody(): MockBody
    {
        return new MockBody($this->body);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** @return list<string> */
    public function getHeader(string $name): array
    {
        return $this->headers[$name] ?? [];
    }

    /** @return array<string, list<string>> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function customMethod(string $arg): string
    {
        return "custom:$arg";
    }
}
