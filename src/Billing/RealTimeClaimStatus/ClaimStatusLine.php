<?php

/**
 * One status a payer reported for a claim
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

final readonly class ClaimStatusLine
{
    public function __construct(
        public string $categoryCode,
        public string $category,
        public string $statusCode,
        public string $status,
        public string $effectiveDate,
        public string $submittedAmount,
        public string $amountPaid,
        public string $paidDate,
        public string $checkNumber,
    ) {
    }
}
