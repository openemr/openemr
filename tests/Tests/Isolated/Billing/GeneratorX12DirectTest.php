<?php

/**
 * Tests for direct X12 batch generation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Shwetank Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Shwetank Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12Direct;
use PHPUnit\Framework\TestCase;

class GeneratorX12DirectTest extends TestCase
{
    public function testInvalidPartnerIsRejectedBeforeLookingUpTheBatch(): void
    {
        $claim = $this->createMock(BillingClaim::class);
        $claim->method('getPartner')->willReturn(null);
        $generator = new class ('validate') extends GeneratorX12Direct {
            public function processClaim(BillingClaim $claim): void
            {
                $this->updateBatchFile($claim);
            }
        };

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Claim has an invalid X12 partner ID');
        $generator->processClaim($claim);
    }
}
