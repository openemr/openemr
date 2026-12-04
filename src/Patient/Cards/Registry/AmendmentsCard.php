<?php

/**
 * The Amendments card, when amendments are turned on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

use OpenEMR\Common\Database\QueryUtils;

final readonly class AmendmentsCard implements PatientCard
{
    public const ID = 'amendments';

    public const ELEMENT_ID = 'amendments_ps_expand';

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if (!$context->globals->getBoolean('amendments') || !$context->allows('patients', 'amendment')) {
            return null;
        }
        $injections = $context->injections('amendment');
        if ($context->hides('card_amendments')) {
            return null;
        }

        return new CardView('patient/card/amendments.html.twig', [
            'title' => xl('Amendments'),
            'id' => self::ELEMENT_ID,
            'initiallyCollapsed' => $context->collapsed(self::ELEMENT_ID),
            'btnLabel' => 'Edit',
            'btnLink' => $context->globals->getWebRoot() . '/interface/patient_file/summary/list_amendments.php?id=' . urlencode((string) $context->pid),
            'btnCLass' => '',
            'linkMethod' => 'html',
            'bodyClass' => 'notab collapse show',
            'auth' => $context->allows('patients', 'amendment', ['write', 'addonly']),
            'amendments' => QueryUtils::fetchRecords(
                'SELECT * FROM amendments WHERE pid = ? ORDER BY amendment_date DESC',
                [$context->pid]
            ),
            ...$injections,
        ]);
    }
}
