<?php

/**
 * Builds a claim status request from an encounter's database rows
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

use OpenEMR\Common\Crypto\CryptoInterface;

final class ClaimStatusInquiryFactory
{
    /** Group numbers that mean "no group". */
    private const NO_GROUP = ['NA', 'N/A', 'NONE'];

    /**
     * @param array<mixed> $encounter form_encounter: date
     * @param array<mixed> $insurance insurance_data: policy_number, group_number, subscriber_*
     * @param array<mixed> $patient patient_data: fname, lname, DOB, sex
     * @param array<mixed> $facility facility: name, federal_ein, facility_npi
     * @param array<mixed> $payer insurance_companies: eligibility_id, cms_id
     * @throws ClaimStatusException when a required value is missing
     */
    public static function inquiry(
        array $encounter,
        array $insurance,
        array $patient,
        array $facility,
        array $payer,
        string $controlNumber,
        string $trackingNumber,
    ): ClaimStatusInquiry {
        $subscriber = self::person(
            self::required($insurance, 'subscriber_fname', 'subscriber first name'),
            self::required($insurance, 'subscriber_lname', 'subscriber last name'),
            self::required($insurance, 'subscriber_DOB', 'subscriber date of birth'),
            self::text($insurance, 'subscriber_sex'),
        );

        $dependent = null;
        $relationship = strtolower(self::text($insurance, 'subscriber_relationship'));
        if ($relationship !== '' && $relationship !== 'self') {
            $dependent = self::person(
                self::required($patient, 'fname', 'patient first name'),
                self::required($patient, 'lname', 'patient last name'),
                self::required($patient, 'DOB', 'patient date of birth'),
                self::text($patient, 'sex'),
            );
        }

        $groupNumber = self::text($insurance, 'group_number');
        if ($groupNumber === '' || in_array(strtoupper($groupNumber), self::NO_GROUP, true)) {
            $groupNumber = null;
        }

        $serviceId = self::text($payer, 'eligibility_id');
        if ($serviceId === '') {
            $serviceId = self::required($payer, 'cms_id', 'payer ID');
        }

        return new ClaimStatusInquiry(
            controlNumber: $controlNumber,
            tradingPartnerServiceId: $serviceId,
            providerOrganizationName: self::required($facility, 'name', 'billing facility name'),
            providerTaxId: str_replace('-', '', self::required($facility, 'federal_ein', 'billing facility tax ID')),
            providerNpi: self::required($facility, 'facility_npi', 'billing facility NPI'),
            memberId: self::required($insurance, 'policy_number', 'policy number'),
            groupNumber: $groupNumber,
            subscriber: $subscriber,
            dependent: $dependent,
            dateOfService: self::date(self::required($encounter, 'date', 'date of service'), 'date of service'),
            trackingNumber: $trackingNumber,
        );
    }

    /**
     * @param array<mixed> $partner x12_partners: x12_token_endpoint, x12_claim_status_endpoint, x12_client_id, x12_client_secret
     * @throws ClaimStatusException when the partner is not set up for claim status
     */
    public static function partner(array $partner, CryptoInterface $crypto): ClaimStatusPartner
    {
        return new ClaimStatusPartner(
            tokenEndpoint: self::required($partner, 'x12_token_endpoint', 'X12 partner Token Endpoint'),
            claimStatusEndpoint: self::required($partner, 'x12_claim_status_endpoint', 'X12 partner Claim Status Endpoint'),
            clientId: self::required($partner, 'x12_client_id', 'X12 partner Client ID'),
            clientSecret: $crypto->decryptFromDatabase(
                self::required($partner, 'x12_client_secret', 'X12 partner Client Secret')
            ),
        );
    }

    /**
     * @throws ClaimStatusException
     */
    private static function person(string $firstName, string $lastName, string $dateOfBirth, string $sex): ClaimStatusPerson
    {
        $gender = match (strtoupper(substr($sex, 0, 1))) {
            'M' => 'M',
            'F' => 'F',
            default => null,
        };
        return new ClaimStatusPerson($firstName, $lastName, self::date($dateOfBirth, 'date of birth'), $gender);
    }

    /**
     * @throws ClaimStatusException
     */
    private static function date(string $value, string $label): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
        if ($date === false || str_starts_with($value, '0000')) {
            throw new ClaimStatusException('The ' . $label . ' is not a valid date');
        }
        return $date;
    }

    /**
     * @param array<mixed> $row
     * @throws ClaimStatusException
     */
    private static function required(array $row, string $key, string $label): string
    {
        $value = self::text($row, $key);
        if ($value === '') {
            throw new ClaimStatusException('The ' . $label . ' is missing');
        }
        return $value;
    }

    /**
     * @param array<mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) ? trim($value) : '';
    }
}
