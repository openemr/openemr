<?php

/**
 * Stripe identifies OpenEMR from the app-info headers on each request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve-Wiig <322563348+Steve-Wiig@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Steve-Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use Omnipay\Common\Http\ClientInterface;
use OpenEMR\Billing\StripeAppInfoClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class StripeAppInfoClientTest extends TestCase
{
    private const VERSION = '8.7.0-dev';
    private const AGENT = 'OpenEMR/8.7.0-dev (https://www.open-emr.org)';

    /** @var array<mixed> */
    private array $captured = [];

    #[Test]
    public function addsBothIdentificationHeaders(): void
    {
        $client = new StripeAppInfoClient($this->recordingClient(), self::VERSION);
        $client->request('POST', 'https://api.stripe.com/v1/charges', ['Stripe-Version' => '2020-08-27'], 'amount=100');

        $this->assertSame(self::AGENT, $this->captured['User-Agent']);
        $this->assertSame('2020-08-27', $this->captured['Stripe-Version']);
        $clientUa = $this->captured['X-Stripe-Client-User-Agent'];
        $this->assertIsString($clientUa);
        $decoded = json_decode($clientUa, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame([
            'name' => 'OpenEMR',
            'version' => self::VERSION,
            'url' => 'https://www.open-emr.org',
        ], $decoded['application']);
    }

    #[Test]
    public function appendsToAnExistingUserAgentRegardlessOfCase(): void
    {
        $client = new StripeAppInfoClient($this->recordingClient(), self::VERSION);
        $client->request('POST', 'https://api.stripe.com/v1/charges', ['user-agent' => 'Omnipay/3.0']);

        $this->assertSame('Omnipay/3.0 ' . self::AGENT, $this->captured['User-Agent']);
        $this->assertArrayNotHasKey('user-agent', $this->captured);
    }

    private function recordingClient(): ClientInterface
    {
        $inner = $this->createMock(ClientInterface::class);
        $inner->expects($this->once())
            ->method('request')
            ->willReturnCallback(function ($method, $uri, array $headers = [], $body = null, $protocolVersion = '1.1'): ResponseInterface {
                $this->captured = $headers;
                return $this->createMock(ResponseInterface::class);
            });
        return $inner;
    }
}
