<?php

/**
 * The Patient Reminders card, when clinical decision rules and patient reminders are on.
 * Its list loads after the page, from patient_reminders_fragment.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

final readonly class PatientRemindersCard implements PatientCard
{
    public const ID = 'patient_reminders';

    public const ELEMENT_ID = 'patient_reminders_ps_expand';

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if (
            !$context->allows('patients', 'reminder')
            || !$context->globals->getBoolean('enable_cdr')
            || !$context->globals->getBoolean('enable_cdr_prw')
        ) {
            return null;
        }
        $injections = $context->injections('reminder');
        if ($context->hides('card_patientreminders')) {
            return null;
        }

        return new CardView('patient/card/loader.html.twig', [
            'title' => xl('Patient Reminders'),
            'id' => self::ELEMENT_ID,
            'initiallyCollapsed' => $context->collapsed(self::ELEMENT_ID),
            'btnLabel' => 'Edit',
            'btnLink' => '../reminder/patient_reminders.php?mode=simple&patient_id=' . urlencode((string) $context->pid),
            'linkMethod' => 'html',
            'bodyClass' => 'notab collapse show',
            'auth' => $context->allows('patients', 'reminder', 'write'),
            ...$injections,
        ]);
    }
}
