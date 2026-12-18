<?php

/**
 * Where and how to send a real-time claim status request: an X12 partner's API settings
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

final readonly class ClaimStatusPartner
{
    public function __construct(
        public string $tokenEndpoint,
        public string $claimStatusEndpoint,
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
    ) {
    }

    /**
     * Keeps the secret out of var_dump() and print_r() output.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'tokenEndpoint' => $this->tokenEndpoint,
            'claimStatusEndpoint' => $this->claimStatusEndpoint,
            'clientId' => $this->clientId,
            'clientSecret' => '***',
        ];
    }
}
