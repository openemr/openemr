<?php

/**
 * Testable version that doesn't make HTTP requests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    stephen waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025 stephen waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\USPS;

use OpenEMR\USPS\USPSAddressVerifyV3;

/**
 * Testable version that doesn't make HTTP requests
 */
class TestableUSPSAddressVerifyV3 extends USPSAddressVerifyV3
{
    private array $mockResponse = [];
    private array $lastQuery = [];

    public function __construct(private string $testClientId, private string $testClientSecret)
    {
        // Don't call parent constructor to avoid CryptoGen dependency
    }

    public function isConfigured(): bool
    {
        return !empty($this->testClientId) && !empty($this->testClientSecret);
    }

    public function setCredentials(string $clientId, string $clientSecret): void
    {
        $this->testClientId = $clientId;
        $this->testClientSecret = $clientSecret;
    }

    public function setMockResponse(array $response): void
    {
        $this->mockResponse = $response;
    }

    public function getLastQuery(): array
    {
        return $this->lastQuery;
    }

    protected function doRequest(array $query): array
    {
        $this->lastQuery = $query;
        return $this->mockResponse;
    }

    protected function getToken(): string
    {
        return 'mock_token';
    }
}
