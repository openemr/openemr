<?php

/**
 * The Patient Portal / API Access card, when the portal or an API is turned on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Patient\Cards\PortalCard;

final readonly class PatientPortalCard implements PatientCard
{
    public const ID = 'patient_portal';

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        $globals = $context->globals;
        $externalAccess = $globals->getBoolean('portal_onsite_two_enable')
            || $globals->getBoolean('rest_fhir_api')
            || $globals->getBoolean('rest_api')
            || $globals->getBoolean('rest_portal_api');
        if (!$externalAccess) {
            return null;
        }

        // Drawn as a card of the Dashboard's narrow column, where it has always been, so its
        // element id stays patient_portal_expand.
        return $context->sectionCardView(new PortalCard($context->pid, $context->dispatcher, $globals), SectionEvent::SECONDARY);
    }
}
