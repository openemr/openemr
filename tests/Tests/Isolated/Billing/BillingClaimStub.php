<?php

/**
 * Stub class to override database method in BillingClaim constructor
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaim;

/**
 * Stub class to override database method in BillingClaim constructor
 */
class BillingClaimStub extends BillingClaim
{
    public function __construct($claimId, $partner_and_payor, $action)
    {
        // Assume this is not the last claim in the "loop" unless explicitly set.
        $this->is_last = false;

        // The encounter and PID are in the claimId separated by '-' so parse them out
        $ta = explode("-", (string) $claimId);
        $this->id = $claimId;
        $this->pid = $ta[0];
        $this->encounter = $ta[1];

        $this->partner = $partner_and_payor['partner'];

        // The payor ID is in the 'payer' part, the first character is the payer type
        $this->payor_id = substr((string) $partner_and_payor['payer'], 1);

        // The payor type comes in on the payor ID part as a single character prefix
        $payor_type_char = substr(strtoupper((string) $partner_and_payor['payer']), 0, 1);
        $this->payor_type = match ($payor_type_char) {
            'P' => self::PRIMARY,
            'S' => self::SECONDARY,
            'T' => self::TERTIARY,
            default => self::UNKNOWN,
        };

        // Mock the database query for target
        $this->target = 'mocked_target';
        $this->action = $action;
    }
}
