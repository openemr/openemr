<?php

/**
 * One encounter's claim status request, in the shape of the Optum (Change Healthcare) claim status API
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

final readonly class ClaimStatusInquiry
{
    /**
     * @param ?ClaimStatusPerson $dependent the patient, when the patient is not the subscriber
     */
    public function __construct(
        public string $controlNumber,
        public string $tradingPartnerServiceId,
        public string $providerOrganizationName,
        public string $providerTaxId,
        public string $providerNpi,
        public string $memberId,
        public ?string $groupNumber,
        public ClaimStatusPerson $subscriber,
        public ?ClaimStatusPerson $dependent,
        public \DateTimeImmutable $dateOfService,
        public string $trackingNumber,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toRequestBody(): array
    {
        $subscriber = ['memberId' => $this->memberId] + $this->subscriber->toArray();
        if ($this->groupNumber !== null) {
            $subscriber['groupNumber'] = $this->groupNumber;
        }

        $body = [
            'controlNumber' => $this->controlNumber,
            'tradingPartnerServiceId' => $this->tradingPartnerServiceId,
            'providers' => [[
                'organizationName' => $this->providerOrganizationName,
                'taxId' => $this->providerTaxId,
                'npi' => $this->providerNpi,
                'providerType' => 'BillingProvider',
            ]],
            'subscriber' => $subscriber,
        ];
        if ($this->dependent !== null) {
            $body['dependent'] = $this->dependent->toArray();
        }
        $body['encounter'] = [
            'beginningDateOfService' => $this->dateOfService->format('Ymd'),
            'endDateOfService' => $this->dateOfService->format('Ymd'),
            'trackingNumber' => $this->trackingNumber,
        ];

        return $body;
    }
}
