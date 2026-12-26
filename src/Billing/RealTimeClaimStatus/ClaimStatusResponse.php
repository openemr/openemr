<?php

/**
 * A payer's answer to a real-time claim status request
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

final readonly class ClaimStatusResponse
{
    /**
     * @param array<mixed> $body the decoded JSON response
     */
    public function __construct(
        public int $httpStatus,
        public array $body,
    ) {
    }

    public function isSuccessful(): bool
    {
        return $this->httpStatus >= 200 && $this->httpStatus < 300;
    }

    /**
     * Each claim's status, then the informational statuses under it. None when the
     * request failed (non-2xx), whatever the body holds.
     *
     * @return list<ClaimStatusLine>
     */
    public function statuses(): array
    {
        if (!$this->isSuccessful()) {
            return [];
        }
        $claims = $this->body['claims'] ?? [];
        if (!is_array($claims)) {
            return [];
        }

        $lines = [];
        foreach ($claims as $claim) {
            if (!is_array($claim) || !is_array($claim['claimStatus'] ?? null)) {
                continue;
            }
            $claimStatus = $claim['claimStatus'];
            if (isset($claimStatus['statusCategoryCode'])) {
                $lines[] = self::line($claimStatus, $claimStatus);
            }
            $information = $claimStatus['informationClaimStatuses'] ?? [];
            if (!is_array($information)) {
                continue;
            }
            foreach ($information as $status) {
                if (is_array($status)) {
                    $lines[] = self::line($status, $claimStatus);
                }
            }
        }
        return $lines;
    }

    /**
     * The errors the payer or clearinghouse returned, one line each.
     *
     * @return list<string>
     */
    public function errors(): array
    {
        $errors = $this->body['errors'] ?? [];
        if (!is_array($errors)) {
            return [];
        }

        $messages = [];
        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }
            $parts = array_filter([
                self::text($error, 'code'),
                self::text($error, 'field'),
                self::text($error, 'location'),
                self::text($error, 'value'),
                self::text($error, 'description'),
                self::text($error, 'followupAction'),
            ], static fn(string $part): bool => $part !== '');
            if ($parts !== []) {
                $messages[] = implode(' - ', $parts);
            }
        }
        return $messages;
    }

    /**
     * @param array<mixed> $status the status codes
     * @param array<mixed> $claimStatus the claim level amounts and dates
     */
    private static function line(array $status, array $claimStatus): ClaimStatusLine
    {
        return new ClaimStatusLine(
            categoryCode: self::text($status, 'statusCategoryCode'),
            category: self::text($status, 'statusCategoryCodeValue'),
            statusCode: self::text($status, 'statusCode'),
            status: self::text($status, 'statusCodeValue'),
            effectiveDate: self::text($status, 'effectiveDate') !== ''
                ? self::text($status, 'effectiveDate')
                : self::text($claimStatus, 'effectiveDate'),
            submittedAmount: self::text($claimStatus, 'submittedAmount'),
            amountPaid: self::text($claimStatus, 'amountPaid'),
            paidDate: self::text($claimStatus, 'paidDate'),
            checkNumber: self::text($claimStatus, 'checkNumber'),
        );
    }

    /**
     * @param array<mixed> $values
     */
    private static function text(array $values, string $key): string
    {
        $value = $values[$key] ?? '';
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return is_string($value) ? $value : '';
    }
}
