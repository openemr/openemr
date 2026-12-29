<?php

/**
 * Exposes the BillingProcessor internals that ClaimHoldTest checks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaim;

interface PreparedClaimProbe
{
    /**
     * @return array<BillingClaim>
     */
    public function prepared(?string $action): array;

    /**
     * @param array<BillingClaim> $claims
     */
    public function runProcess(\OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface $task, array $claims): void;

    /**
     * @return list<string>
     */
    public function screen(): array;

    public function log(): string;
}
