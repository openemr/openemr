<?php

/**
 * A claim status request ready to send, with the partner to send it to
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

final readonly class ClaimStatusTarget
{
    /**
     * @param int<1, 3> $payerLevel
     */
    public function __construct(
        public ClaimStatusPartner $partner,
        public ClaimStatusInquiry $inquiry,
        public string $payerName,
        public int $payerLevel,
    ) {
    }
}
