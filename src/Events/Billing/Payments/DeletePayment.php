<?php

/*
 * @package openemr
 * @link https://www.open-emr.org
 * @author Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2023
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing\Payments;

use Symfony\Contracts\EventDispatcher\Event;

class DeletePayment extends Event
{
    const ACTION_DELETE_PAYMENT = 'billing.payment.action.delete.payment';
    public function __construct(private readonly int $paymentId)
    {
    }
    public function getPaymentId(): int
    {
        return $this->paymentId;
    }
}
