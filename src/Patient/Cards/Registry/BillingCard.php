<?php

/**
 * The Billing card, unless the site hides it (hide_billing_widget).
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
use OpenEMR\Patient\Cards\BillingViewCard;

final readonly class BillingCard implements PatientCard
{
    public const ID = 'billing';

    public function __construct(private DemographicsRecords $records)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if ($context->globals->getBoolean('hide_billing_widget')) {
            return null;
        }
        $records = $this->records;
        $card = new BillingViewCard(
            $context->pid,
            $records->insuranceCompany,
            $records->patient['billing_note'] ?? '',
            $records->primaryInsurance,
            ['dispatcher' => $context->dispatcher],
        );

        return $context->sectionCardView($card, SectionEvent::PRIMARY);
    }
}
