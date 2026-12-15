<?php

/**
 * Isolated tests for ClaimStatusInquiryFactory: an encounter's rows become a
 * claim status request body, and an X12 partner's row its API settings
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\RealTimeClaimStatus;

use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusException;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusInquiry;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusInquiryFactory;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClaimStatusInquiryFactoryTest extends TestCase
{
    /**
     * @param array<string, array<string, int|string|null>> $overrides rows to change, by row name
     */
    private static function inquiry(array $overrides = []): ClaimStatusInquiry
    {
        $defaults = [
            'encounter' => ['date' => '2026-11-03 00:00:00'],
            'insurance' => [
                'policy_number' => 'W123456789',
                'group_number' => '0012345',
                'subscriber_relationship' => 'self',
                'subscriber_fname' => 'Jane',
                'subscriber_lname' => 'Doe',
                'subscriber_DOB' => '1960-02-29',
                'subscriber_sex' => 'Female',
            ],
            'patient' => ['fname' => 'Jane', 'lname' => 'Doe', 'DOB' => '1960-02-29', 'sex' => 'Female'],
            'facility' => ['name' => 'Example Clinic', 'federal_ein' => '12-3456789', 'facility_npi' => '1234567893'],
            'payer' => ['eligibility_id' => 'BCVTC', 'cms_id' => '03000'],
        ];
        $row = static fn(string $name): array => ($overrides[$name] ?? []) + $defaults[$name];

        return ClaimStatusInquiryFactory::inquiry(
            $row('encounter'),
            $row('insurance'),
            $row('patient'),
            $row('facility'),
            $row('payer'),
            '000000101',
            '000000102',
        );
    }

    public function testSubscriberIsThePatient(): void
    {
        self::assertSame([
            'controlNumber' => '000000101',
            'tradingPartnerServiceId' => 'BCVTC',
            'providers' => [[
                'organizationName' => 'Example Clinic',
                'taxId' => '123456789',
                'npi' => '1234567893',
                'providerType' => 'BillingProvider',
            ]],
            'subscriber' => [
                'memberId' => 'W123456789',
                'firstName' => 'Jane',
                'lastName' => 'Doe',
                'dateOfBirth' => '19600229',
                'gender' => 'F',
                'groupNumber' => '0012345',
            ],
            'encounter' => [
                'beginningDateOfService' => '20261103',
                'endDateOfService' => '20261103',
                'trackingNumber' => '000000102',
            ],
        ], self::inquiry()->toRequestBody());
    }

    public function testPatientWhoIsNotTheSubscriberIsSentAsTheDependent(): void
    {
        $body = self::inquiry([
            'insurance' => ['subscriber_relationship' => 'child', 'subscriber_fname' => 'John', 'subscriber_sex' => 'Male'],
            'patient' => ['fname' => 'Jill', 'DOB' => '2015-06-01', 'sex' => ''],
        ])->toRequestBody();

        self::assertSame('John', self::subscriber($body)['firstName']);
        self::assertSame('M', self::subscriber($body)['gender']);
        self::assertSame(
            ['firstName' => 'Jill', 'lastName' => 'Doe', 'dateOfBirth' => '20150601'],
            $body['dependent'] ?? null,
        );
    }

    /**
     * @param array<mixed> $body
     * @return array<mixed>
     */
    private static function subscriber(array $body): array
    {
        self::assertIsArray($body['subscriber']);
        return $body['subscriber'];
    }

    #[DataProvider('noGroupProvider')]
    public function testGroupNumberThatMeansNoGroupIsLeftOut(?string $groupNumber): void
    {
        $body = self::inquiry(['insurance' => ['group_number' => $groupNumber]])->toRequestBody();

        self::assertArrayNotHasKey('groupNumber', self::subscriber($body));
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noGroupProvider(): array
    {
        return [
            'empty' => [''],
            'null' => [null],
            'NA' => ['na'],
            'N/A' => ['N/A'],
            'NONE' => ['None'],
        ];
    }

    public function testPayerIdIsUsedWithoutAnEligibilityId(): void
    {
        self::assertSame('03000', self::inquiry(['payer' => ['eligibility_id' => '']])->tradingPartnerServiceId);
    }

    #[DataProvider('missingValueProvider')]
    public function testMissingValueIsNamed(string $row, string $key, string $message): void
    {
        $this->expectException(ClaimStatusException::class);
        $this->expectExceptionMessage($message);

        self::inquiry([$row => [$key => '']]);
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingValueProvider(): array
    {
        return [
            'policy number' => ['insurance', 'policy_number', 'The policy number is missing'],
            'subscriber birth date' => ['insurance', 'subscriber_DOB', 'The subscriber date of birth is missing'],
            'facility NPI' => ['facility', 'facility_npi', 'The billing facility NPI is missing'],
            'facility tax ID' => ['facility', 'federal_ein', 'The billing facility tax ID is missing'],
            'date of service' => ['encounter', 'date', 'The date of service is missing'],
        ];
    }

    public function testPayerWithNoIdIsRefused(): void
    {
        $this->expectExceptionMessage('The payer ID is missing');

        self::inquiry(['payer' => ['eligibility_id' => null, 'cms_id' => null]]);
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDateIsRefused(string $date): void
    {
        $this->expectException(ClaimStatusException::class);
        $this->expectExceptionMessage('The date of birth is not a valid date');

        self::inquiry(['insurance' => ['subscriber_DOB' => $date]]);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidDates(): array
    {
        return [
            'zero date' => ['0000-00-00'],
            'zero day, would become 1959-11-30' => ['1960-00-00'],
            'no such day' => ['1961-02-29'],
        ];
    }

    public function testPartnerSecretIsDecrypted(): void
    {
        $crypto = $this->createMock(CryptoInterface::class);
        $crypto->expects(self::once())->method('decryptFromDatabase')->with('006encrypted')->willReturn('the-secret');

        $partner = ClaimStatusInquiryFactory::partner([
            'x12_token_endpoint' => 'https://api.example.com/token',
            'x12_claim_status_endpoint' => 'https://api.example.com/claimstatus',
            'x12_client_id' => 'client',
            'x12_client_secret' => '006encrypted',
        ], $crypto);

        self::assertSame('https://api.example.com/token', $partner->tokenEndpoint);
        self::assertSame('https://api.example.com/claimstatus', $partner->claimStatusEndpoint);
        self::assertSame('client', $partner->clientId);
        self::assertSame('the-secret', $partner->clientSecret);
        self::assertStringNotContainsString('the-secret', print_r($partner, true));
    }

    #[DataProvider('endpoints')]
    public function testEndpointMustUseHttpsExceptOnThisMachine(string $url, bool $allowed): void
    {
        if (!$allowed) {
            $this->expectException(ClaimStatusException::class);
            $this->expectExceptionMessage('The X12 partner Claim Status Endpoint must be an https URL');
        }

        $partner = ClaimStatusInquiryFactory::partner(self::partnerRow(['x12_claim_status_endpoint' => $url]), $this->createStub(CryptoInterface::class));

        self::assertSame($url, $partner->claimStatusEndpoint);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endpoints(): array
    {
        return [
            'https' => ['HTTPS://api.example.com/claimstatus', true],
            'http to a payer' => ['http://api.example.com/claimstatus', false],
            'http to localhost' => ['http://localhost:8099/claimstatus', true],
            'http to 127.0.0.1' => ['http://127.0.0.1:8099/claimstatus', true],
            'http to ::1' => ['http://[::1]:8099/claimstatus', true],
            'http to a host named like localhost' => ['http://localhost.example.com/claimstatus', false],
            'no scheme' => ['api.example.com/claimstatus', false],
        ];
    }

    public function testSecretThatCannotBeDecryptedIsReported(): void
    {
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('decryptFromDatabase')->willThrowException(new CryptoGenException('Decryption failed'));

        $this->expectException(ClaimStatusException::class);
        $this->expectExceptionMessage('The X12 partner Client Secret could not be decrypted; save it again');

        ClaimStatusInquiryFactory::partner(self::partnerRow([]), $crypto);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private static function partnerRow(array $overrides): array
    {
        return $overrides + [
            'x12_token_endpoint' => 'https://api.example.com/token',
            'x12_claim_status_endpoint' => 'https://api.example.com/claimstatus',
            'x12_client_id' => 'client',
            'x12_client_secret' => 'secret',
        ];
    }

    public function testPartnerWithoutATokenEndpointIsRefused(): void
    {
        $this->expectExceptionMessage('The X12 partner Token Endpoint is missing');

        ClaimStatusInquiryFactory::partner([
            'x12_token_endpoint' => null,
            'x12_claim_status_endpoint' => 'https://api.example.com/claimstatus',
            'x12_client_id' => 'client',
            'x12_client_secret' => 'secret',
        ], $this->createStub(CryptoInterface::class));
    }
}
