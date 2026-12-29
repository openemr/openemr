<?php

/**
 * Stub class to avoid file system and database dependencies
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaimBatch;

/**
 * Stub class to avoid file system and database dependencies
 */
class BillingClaimBatchStub extends BillingClaimBatch
{
    public function __construct(string $ext = '.txt', array $context = [])
    {
        // Set basic properties manually to avoid calling parent and GLOBALS dependencies
        $this->ext = $ext;
        $this->bat_content = '';
        $this->bat_gscount = 0;
        $this->bat_stcount = 0;
        $this->claims = [];

        $this->bat_time = time();
        $this->bat_hhmm = date('Hi', $this->bat_time);
        $this->bat_yymmdd = date('ymd', $this->bat_time);
        $this->bat_yyyymmdd = date('Ymd', $this->bat_time);

        // Mock control numbers based on context
        $hasValidateAction = false;
        if (!empty($context['claims']) && isset($context['claims'][0]->action)) {
            $hasValidateAction = str_contains($context['claims'][0]->action, 'validate');
        }

        if ($hasValidateAction) {
            $this->bat_icn = '000000001';
            $this->bat_gs06 = '2';
        } else {
            $this->bat_icn = str_pad('12345', 9, '0', STR_PAD_LEFT);
            $this->bat_gs06 = '12345';
        }

        $this->bat_filename = date("Y-m-d-His", $this->bat_time) . "-batch-" . bin2hex(random_bytes(4)) . $ext;
        $this->bat_filedir = '';
    }

    // Expose protected method for testing
    public function extractUniqueX12PartnersPublic($claims)
    {
        return $this->extractUniqueX12PartnersFromClaims($claims);
    }
}
