<?php

/**
 * The Insurance card, unless the site hides it.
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
use OpenEMR\Patient\Cards\InsuranceViewCard;
use Symfony\Component\HttpFoundation\Request;

final readonly class InsuranceCard implements PatientCard
{
    public const ID = 'insurance';

    public function __construct(private Request $request)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if ($context->hides('card_insurance')) {
            return null;
        }
        $card = new InsuranceViewCard($context->pid, $this->request, ['dispatcher' => $context->dispatcher]);

        return $context->sectionCardView($card, SectionEvent::PRIMARY);
    }
}
