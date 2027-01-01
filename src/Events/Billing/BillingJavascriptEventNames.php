<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use Symfony\Contracts\EventDispatcher\Event;

final class BillingJavascriptEventNames extends Event
{
    /** Cancelable submit on the manual check selector. The event detail identifies the reviewed upload. */
    public const ERA_CHECKS_SELECTED_EVENT = 'openemr:billing:era:checks-selected';
}
