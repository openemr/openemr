<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\Billing\Payments;

use OpenEMR\Events\Billing\Payments\CashPaymentBillingStatusEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class CashPaymentBillingStatusEventTest extends TestCase
{
    public function testBillingStatusIsPreservedOnlyWhenAListenerRequestsIt(): void
    {
        $dispatcher = new EventDispatcher();
        $event = new CashPaymentBillingStatusEvent();
        $dispatcher->dispatch($event, CashPaymentBillingStatusEvent::EVENT_NAME);
        self::assertFalse($event->shouldPreserveBillingStatus());

        $dispatcher->addListener(
            CashPaymentBillingStatusEvent::EVENT_NAME,
            static function (CashPaymentBillingStatusEvent $event): void {
                $event->preserveBillingStatus();
            }
        );
        $dispatcher->dispatch($event, CashPaymentBillingStatusEvent::EVENT_NAME);
        self::assertTrue($event->shouldPreserveBillingStatus());
        self::assertFalse((new CashPaymentBillingStatusEvent())->shouldPreserveBillingStatus());
    }
}
