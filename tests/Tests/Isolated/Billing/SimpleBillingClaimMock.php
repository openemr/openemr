<?php

/**
 * Simple mock for BillingClaim used in batch tests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

/**
 * Simple mock for BillingClaim used in batch tests
 * Only implements the methods needed for testing BillingClaimBatch
 */
class SimpleBillingClaimMock
{
    public function __construct(
        private readonly array $partnerAndPayor,
        public string $action
    ) {
    }

    public function getPartner(): string
    {
        return $this->partnerAndPayor['partner'];
    }
}
