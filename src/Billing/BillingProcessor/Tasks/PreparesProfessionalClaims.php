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
use OpenEMR\Events\Billing\ProfessionalClaimRenderEvent;

trait PreparesProfessionalClaims
{
    /** @var array<int,ProfessionalClaimRenderEvent> */
    private array $presentation = [];

    /** @param array<BillingClaim> $claims */
    private function preparePresentation(array $claims): void
    {
        $this->presentation = [];
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        if (!$dispatcher->hasListeners(ProfessionalClaimRenderEvent::EVENT_NAME)) {
            return;
        }

        $audit = EventAuditLogger::getInstance();
        try {
            foreach ($claims as $claim) {
                $audit->setRequestPatientId((int) $claim->getPid());
                $event = new ProfessionalClaimRenderEvent($claim->getPid(), $claim->getEncounter(), $claim->getSelectedPayerId());
                $dispatcher->dispatch($event, ProfessionalClaimRenderEvent::EVENT_NAME);
                $this->presentation[spl_object_id($claim)] = $event;
            }
        } finally {
            $audit->setRequestPatientId(null);
        }
    }
}
