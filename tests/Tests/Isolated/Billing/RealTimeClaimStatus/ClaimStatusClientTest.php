<?php

/**
 * Isolated tests for ClaimStatusClient: the token request, the claim status
 * request it authorizes, and the failures reported to the user
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\RealTimeClaimStatus;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusClient;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusException;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusInquiry;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusPartner;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusPerson;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Tests\Isolated\Common\Http\RequestRecorder;
use PHPUnit\Framework\TestCase;

final class ClaimStatusClientTest extends TestCase
{
    private MockHandler $responses;
    private RequestRecorder $recorder;
    private ClaimStatusClient $client;

    protected function setUp(): void
    {
        $this->responses = new MockHandler();
        $this->recorder = new RequestRecorder();
        $stack = HandlerStack::create($this->responses);
        $stack->push($this->recorder);
        $this->client = new ClaimStatusClient(new Client(['handler' => $stack]));
    }

    private static function partner(): ClaimStatusPartner
    {
        return new ClaimStatusPartner(
            'https://api.example.com/apip/auth/v2/token',
            'https://api.example.com/medicalnetwork/claimstatus/v2',
            'the-client',
            'the-secret',
        );
    }

    private static function inquiry(): ClaimStatusInquiry
    {
        return new ClaimStatusInquiry(
            controlNumber: '000000101',
            tradingPartnerServiceId: 'BCVTC',
            providerOrganizationName: 'Example Clinic',
            providerTaxId: '123456789',
            providerNpi: '1234567893',
            memberId: 'W123456789',
            groupNumber: null,
            subscriber: new ClaimStatusPerson('Jane', 'Doe', new \DateTimeImmutable('1960-02-29'), 'F'),
            dependent: null,
            dateOfService: new \DateTimeImmutable('2026-11-03'),
            trackingNumber: '000000102',
        );
    }

    private function queueToken(): void
    {
        $this->responses->append(new Response(200, [], Json::encode(['access_token' => 'tok-1', 'expires_in' => 3600])));
    }

    public function testTokenAuthorizesTheClaimStatusRequest(): void
    {
        $this->queueToken();
        $this->responses->append(new Response(200, [], Json::encode(['claims' => []])));

        $response = $this->client->check(self::partner(), self::inquiry());

        self::assertSame(200, $response->httpStatus);
        self::assertSame(['claims' => []], $response->body);
        self::assertCount(2, $this->recorder->sent);

        $token = $this->recorder->sent[0]['request'];
        self::assertSame('POST', $token->getMethod());
        self::assertSame('https://api.example.com/apip/auth/v2/token', (string) $token->getUri());
        parse_str((string) $token->getBody(), $form);
        self::assertSame(
            ['grant_type' => 'client_credentials', 'client_id' => 'the-client', 'client_secret' => 'the-secret'],
            $form,
        );

        $status = $this->recorder->sent[1]['request'];
        self::assertSame('https://api.example.com/medicalnetwork/claimstatus/v2', (string) $status->getUri());
        self::assertSame('Bearer tok-1', $status->getHeaderLine('Authorization'));
        self::assertSame(self::inquiry()->toRequestBody(), Json::decode((string) $status->getBody()));
    }

    public function testPayerErrorStatusIsReturnedWithItsBody(): void
    {
        $this->queueToken();
        $this->responses->append(new Response(400, [], Json::encode(['errors' => [['code' => '33']]])));

        $response = $this->client->check(self::partner(), self::inquiry());

        self::assertSame(400, $response->httpStatus);
        self::assertSame(['33'], $response->errors());
    }

    public function testRefusedTokenNamesTheCredentials(): void
    {
        $this->responses->append(new Response(401, [], '{"error":"invalid_client"}'));

        $this->expectException(ClaimStatusException::class);
        $this->expectExceptionMessage('The token endpoint returned HTTP 401; check the Client ID and Client Secret');

        $this->client->check(self::partner(), self::inquiry());
    }

    public function testRedirectIsNotFollowed(): void
    {
        $this->responses->append(new Response(307, ['Location' => 'http://api.example.com/token']));

        try {
            $this->client->check(self::partner(), self::inquiry());
            self::fail('A redirect from the token endpoint should be refused');
        } catch (ClaimStatusException $e) {
            self::assertSame('The token endpoint returned HTTP 307; check the Client ID and Client Secret', $e->getMessage());
        }
        self::assertCount(1, $this->recorder->sent);
    }

    public function testTokenResponseWithoutATokenIsRefused(): void
    {
        $this->responses->append(new Response(200, [], '{"token_type":"bearer"}'));

        $this->expectExceptionMessage('The token endpoint did not return an access token');

        $this->client->check(self::partner(), self::inquiry());
    }

    public function testResponseThatIsNotJsonIsRefused(): void
    {
        $this->queueToken();
        $this->responses->append(new Response(502, [], '<html>Bad gateway</html>'));

        $this->expectExceptionMessage('The claim status endpoint returned HTTP 502 without a JSON body');

        $this->client->check(self::partner(), self::inquiry());
    }

    public function testJsonThatIsNotAnObjectIsRefused(): void
    {
        $this->queueToken();
        $this->responses->append(new Response(200, [], '"ok"'));

        $this->expectExceptionMessage('The claim status endpoint returned unexpected JSON');

        $this->client->check(self::partner(), self::inquiry());
    }

    public function testUnreachableEndpointIsNamed(): void
    {
        $this->responses->append(new ConnectException('refused', new Request('POST', 'https://api.example.com')));

        try {
            $this->client->check(self::partner(), self::inquiry());
            self::fail('No exception was thrown');
        } catch (ClaimStatusException $e) {
            self::assertSame('Could not reach https://api.example.com/apip/auth/v2/token', $e->getMessage());
            self::assertInstanceOf(ConnectException::class, $e->getPrevious());
        }
    }
}
