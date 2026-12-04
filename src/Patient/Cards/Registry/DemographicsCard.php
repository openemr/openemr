<?php

/**
 * The Demographics card.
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
use OpenEMR\Patient\Cards\DemographicsViewCard;

final readonly class DemographicsCard implements PatientCard
{
    public const ID = 'demographics';

    public function __construct(private DemographicsRecords $records)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        $card = new DemographicsViewCard($this->records->patient, $this->records->employer, ['dispatcher' => $context->dispatcher]);

        return $context->sectionCardView($card, SectionEvent::PRIMARY);
    }
}
