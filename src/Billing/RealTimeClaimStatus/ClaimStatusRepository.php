<?php

/**
 * Reads what a claim status request needs for one encounter: the payer at the
 * level being billed, its X12 partner, the subscriber and the billing facility
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

use OpenEMR\Billing\BillingProcessor\BillingClaimBatchControlNumber;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;

readonly class ClaimStatusRepository
{
    private const LEVELS = [1 => 'primary', 2 => 'secondary', 3 => 'tertiary'];

    public function __construct(private CryptoInterface $crypto)
    {
    }

    /**
     * Whether any X12 partner is set up for claim status, so a page can leave out a check
     * that could not be made.
     */
    public function hasClaimStatusPartner(): bool
    {
        return self::row(
            <<<'SQL'
            SELECT `id`
            FROM `x12_partners`
            WHERE
                `x12_claim_status_endpoint` > ''
                AND `x12_token_endpoint` > ''
            LIMIT 1
            SQL,
        ) !== null;
    }

    /**
     * @param ?int $payerLevel 1-3, or null for the level after the last one closed
     * @param ?int $pid the patient the encounter must belong to, or null for any patient
     * @throws ClaimStatusException when the encounter, its payer or the partner setup is missing
     */
    public function forEncounter(int $encounterId, ?int $payerLevel = null, ?int $pid = null): ClaimStatusTarget
    {
        $encounter = self::row(
            'SELECT `pid`, `date`, `billing_facility`, `last_level_closed` FROM `form_encounter` WHERE `encounter` = ?',
            [$encounterId],
        );
        if ($encounter === null || ($pid !== null && self::int($encounter, 'pid') !== $pid)) {
            throw new ClaimStatusException('Encounter ' . $encounterId . ' was not found');
        }

        $level = $payerLevel ?? self::int($encounter, 'last_level_closed') + 1;
        if ($level < 1 || $level > 3) {
            throw new ClaimStatusException('Every insurance level of this encounter is closed; choose a payer to check');
        }

        $pid = self::int($encounter, 'pid');
        $dateOfService = substr(is_string($encounter['date'] ?? null) ? $encounter['date'] : '', 0, 10);

        $insurance = self::row(
            <<<'SQL'
            SELECT
                `provider`,
                `policy_number`,
                `group_number`,
                `subscriber_relationship`,
                `subscriber_fname`,
                `subscriber_lname`,
                `subscriber_DOB`,
                `subscriber_sex`
            FROM `insurance_data`
            WHERE
                `pid` = ?
                AND `type` = ?
                AND (`date` <= ? OR `date` IS NULL)
                AND (`date_end` >= ? OR `date_end` IS NULL)
            ORDER BY `date` DESC
            LIMIT 1
            SQL,
            [$pid, self::LEVELS[$level], $dateOfService, $dateOfService],
        ) ?? throw new ClaimStatusException('The patient has no ' . self::LEVELS[$level] . ' insurance on the date of service');

        $payer = self::row(
            <<<'SQL'
            SELECT
                `name`,
                `eligibility_id`,
                `cms_id`,
                `x12_default_partner_id`,
                `x12_default_eligibility_id`
            FROM `insurance_companies`
            WHERE `id` = ?
            SQL,
            [self::int($insurance, 'provider')],
        ) ?? throw new ClaimStatusException('The ' . self::LEVELS[$level] . ' insurance company was not found');

        // Real-time requests go through the payer's eligibility partner when it has one.
        $partnerId = self::int($payer, 'x12_default_eligibility_id');
        if ($partnerId === 0) {
            $partnerId = self::int($payer, 'x12_default_partner_id');
        }
        $partner = self::row(
            <<<'SQL'
            SELECT
                `x12_token_endpoint`,
                `x12_claim_status_endpoint`,
                `x12_client_id`,
                `x12_client_secret`
            FROM `x12_partners`
            WHERE `id` = ?
            SQL,
            [$partnerId],
        ) ?? throw new ClaimStatusException('The insurance company has no X12 partner');

        $patient = self::row(
            'SELECT `fname`, `lname`, `DOB`, `sex` FROM `patient_data` WHERE `pid` = ?',
            [$pid],
        ) ?? throw new ClaimStatusException('The patient was not found');

        $facility = self::row(
            'SELECT `name`, `federal_ein`, `facility_npi` FROM `facility` WHERE `id` = ?',
            [self::int($encounter, 'billing_facility')],
        ) ?? self::row(
            <<<'SQL'
            SELECT
                `name`,
                `federal_ein`,
                `facility_npi`
            FROM `facility`
            WHERE `billing_location` = 1
            ORDER BY `id` DESC
            LIMIT 1
            SQL,
        ) ?? throw new ClaimStatusException('No billing facility was found');

        return new ClaimStatusTarget(
            partner: ClaimStatusInquiryFactory::partner($partner, $this->crypto),
            inquiry: ClaimStatusInquiryFactory::inquiry(
                $encounter,
                $insurance,
                $patient,
                $facility,
                $payer,
                BillingClaimBatchControlNumber::getIsa13(),
                BillingClaimBatchControlNumber::getIsa13(),
            ),
            payerName: is_string($payer['name'] ?? null) ? $payer['name'] : '',
            payerLevel: $level,
        );
    }

    /**
     * @param list<int|string> $binds
     * @return ?array<mixed>
     */
    private static function row(string $sql, array $binds = []): ?array
    {
        $row = QueryUtils::querySingleRow($sql, $binds);
        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * @param array<mixed> $row
     */
    private static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && is_numeric($value) ? (int) $value : 0;
    }
}
