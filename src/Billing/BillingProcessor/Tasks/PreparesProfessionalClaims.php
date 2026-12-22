<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\BillingProcessor\Tasks;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\ProfessionalClaimPresentationEvent;

trait PreparesProfessionalClaims
{
    /** @var array<int,ProfessionalClaimPresentationEvent> */
    private array $presentation = [];

    /** The native generator context can contain entries other than billing claims. */
    private function preparePresentation(mixed $claims): void
    {
        $this->presentation = [];
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        if (!is_array($claims) || !$dispatcher->hasListeners(ProfessionalClaimPresentationEvent::EVENT_NAME)) {
            return;
        }

        $audit = EventAuditLogger::getInstance();
        try {
            foreach ($claims as $claim) {
                if (!$claim instanceof BillingClaim || !ctype_digit($claim->getPid()) || !ctype_digit($claim->getEncounter())) {
                    continue;
                }
                $payer = $claim->getSelectedPayerId();
                if ($payer !== null && !ctype_digit($payer)) {
                    continue;
                }
                $audit->setRequestPatientId((int) $claim->getPid());
                $event = new ProfessionalClaimPresentationEvent((int) $claim->getPid(), (int) $claim->getEncounter(), $payer === null ? null : (int) $payer);
                $dispatcher->dispatch($event, ProfessionalClaimPresentationEvent::EVENT_NAME);
                $this->presentation[spl_object_id($claim)] = $event;
            }
        } finally {
            $audit->setRequestPatientId(null);
        }
    }
}
