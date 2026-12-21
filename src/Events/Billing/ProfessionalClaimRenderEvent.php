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
    /** @var array<int,array<string,array{expected:string,value:string}>> */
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

    public function setSubscriberText(int $policyId, string $field, string $expected, string $value): void
    {
        if ($policyId <= 0 || !in_array($field, ['subscriber_fname', 'subscriber_mname', 'subscriber_lname',
            'subscriber_street', 'subscriber_city', 'subscriber_employer'], true)) {
            throw new \InvalidArgumentException('Expected a policy ID and subscriber presentation field.');
        }
        $this->subscriberText[$policyId][$field] = ['expected' => $expected, 'value' => $value];
    }

    /** Apply prepared text only to the corresponding native record. */
    public function applyTo(Claim $claim): bool
    {
        if (is_array($claim->patient_data)) {
            $claim->patient_data = array_replace($claim->patient_data, $this->patientText);
        }
        $employerChanged = false;
        if (!is_array($claim->payers)) {
            return false;
        }
        foreach ($claim->payers as &$payer) {
            if (!is_array($payer) || !is_array($payer['data'] ?? null)) {
                continue;
            }
            $policy = $payer['data']['id'] ?? null;
            if ((is_int($policy) || is_string($policy)) && isset($this->subscriberText[$policy])) {
                $fields = $this->subscriberText[$policy];
                foreach ($fields as $field => $change) {
                    $source = $payer['data'][$field] ?? '';
                    if (!is_scalar($source) || (string) $source !== $change['expected']) {
                        continue 2;
                    }
                }
                foreach ($fields as $field => $change) {
                    $payer['data'][$field] = $change['value'];
                }
                $employerChanged = $employerChanged || isset($fields['subscriber_employer']);
            }
        }
        unset($payer);
        return $employerChanged;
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
