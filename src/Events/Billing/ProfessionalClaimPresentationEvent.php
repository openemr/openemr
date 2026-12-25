<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use Symfony\Contracts\EventDispatcher\Event;

/** Collect side-effect-free presentation choices before validating or billing a professional claim. */
final class ProfessionalClaimPresentationEvent extends Event
{
    public const EVENT_NAME = 'billing.837p.presentation';

    private bool $cliaNumberRequested = false;
    /** @var array<string,string> */
    private array $patientText = [];
    /** @var array<int,array<string,SubscriberTextOverride>> */
    private array $subscriberText = [];

    public function __construct(
        public readonly int $pid,
        public readonly int $encounter,
        public readonly ?int $payerId,
    ) {
    }

    public function setPatientText(PatientPresentationField $field, string $value): void
    {
        $this->patientText[$field->name] = $value;
    }

    public function patientText(PatientPresentationField $field): ?string
    {
        return $this->patientText[$field->name] ?? null;
    }

    public function setSubscriberText(int $policyId, SubscriberPresentationField $field, SubscriberTextOverride $override): void
    {
        if ($policyId <= 0) {
            throw new \InvalidArgumentException('Expected a positive subscriber policy ID.');
        }
        $this->subscriberText[$policyId][$field->name] = $override;
    }

    public function subscriberText(int $policyId, SubscriberPresentationField $field): ?SubscriberTextOverride
    {
        return $this->subscriberText[$policyId][$field->name] ?? null;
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
