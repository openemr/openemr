<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use OpenEMR\Billing\Claim;
use Symfony\Contracts\EventDispatcher\Event;

/** Collect optional presentation values before the selected claims are marked billed. */
final class ProfessionalClaimRenderEvent extends Event
{
    public const EVENT_NAME = 'billing.837p.before_render';

    private bool $cliaNumberRequested = false;
    /** @var array<string,string> */
    private array $patientText = [];
    /** @var array<int,array<string,string>> */
    private array $subscriberText = [];

    public function __construct(
        public readonly string $pid,
        public readonly string $encounter,
        public readonly ?string $payerId,
    ) {
    }

    public function setPatientText(string $field, string $value): void
    {
        if (!in_array($field, ['fname', 'mname', 'lname', 'street', 'city'], true)) {
            throw new \InvalidArgumentException('Expected a patient name or address field.');
        }
        $this->patientText[$field] = $value;
    }

    public function setSubscriberText(int $policyId, string $field, string $value): void
    {
        if ($policyId <= 0 || !in_array($field, ['subscriber_fname', 'subscriber_mname', 'subscriber_lname',
            'subscriber_street', 'subscriber_city', 'subscriber_employer'], true)) {
            throw new \InvalidArgumentException('Expected a policy ID and subscriber presentation field.');
        }
        $this->subscriberText[$policyId][$field] = $value;
    }

    /** Apply prepared text only to the corresponding native record. */
    public function applyTo(Claim $claim): void
    {
        if (is_array($claim->patient_data)) {
            $claim->patient_data = array_replace($claim->patient_data, $this->patientText);
        }
        foreach ($claim->payers as &$payer) {
            $policy = $payer['data']['id'] ?? null;
            if ($policy !== null && isset($this->subscriberText[$policy])) {
                $payer['data'] = array_replace($payer['data'], $this->subscriberText[$policy]);
            }
        }
        unset($payer);
    }

    public function requestCliaNumber(): void
    {
        $this->cliaNumberRequested = true;
    }

    public function isCliaNumberRequested(): bool
    {
        return $this->cliaNumberRequested;
    }
}
