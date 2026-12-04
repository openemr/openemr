<?php

/**
 * The Disclosures card. Its list loads after the page, from disc_fragment.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

final readonly class DisclosuresCard implements PatientCard
{
    public const ID = 'disclosures';

    public const ELEMENT_ID = 'disclosures_ps_expand';

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if (!$context->allows('patients', 'disclosure')) {
            return null;
        }
        $injections = $context->injections('disclosure');
        if ($context->hides('card_disclosure')) {
            return null;
        }

        return new CardView('patient/card/loader.html.twig', [
            'title' => xl('Disclosures'),
            'id' => self::ELEMENT_ID,
            'initiallyCollapsed' => $context->collapsed(self::ELEMENT_ID),
            'btnLabel' => 'Edit',
            'btnLink' => 'disclosure_full.php',
            'linkMethod' => 'html',
            'bodyClass' => 'notab collapse show',
            'auth' => $context->allows('patients', 'disclosure', 'write') || $context->allows('patients', 'disclosure', 'addonly'),
            ...$injections,
        ]);
    }
}
