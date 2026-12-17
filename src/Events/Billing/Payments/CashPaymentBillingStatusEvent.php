<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing\Payments;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched once for a validated Front Payment cash posting, before its allocations.
 * A listener can leave coding and insurance billing open while recording the payment.
 */
final class CashPaymentBillingStatusEvent extends Event
{
    public const EVENT_NAME = 'billing.front_payment.cash_billing_status';

    private bool $preserveBillingStatus = false;

    public function preserveBillingStatus(): void
    {
        $this->preserveBillingStatus = true;
    }

    public function shouldPreserveBillingStatus(): bool
    {
        return $this->preserveBillingStatus;
    }
}
