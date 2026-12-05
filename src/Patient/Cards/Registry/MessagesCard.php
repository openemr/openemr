<?php

/**
 * The Messages card (patient notes). Its list loads after the page, from pnotes_fragment.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

final readonly class MessagesCard implements PatientCard
{
    public const ID = 'messages';

    public const ELEMENT_ID = 'pnotes_ps_expand';

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if (!$context->allows('patients', 'notes')) {
            return null;
        }

        return new CardView('patient/card/loader.html.twig', [
            'title' => xl('Messages'),
            'id' => self::ELEMENT_ID,
            'btnLabel' => 'Edit',
            'btnLink' => 'pnotes_full.php?form_active=1',
            'initiallyCollapsed' => $context->collapsed(self::ELEMENT_ID),
            'linkMethod' => 'html',
            'bodyClass' => 'notab',
            'auth' => $context->allows('patients', 'notes', 'write'),
            ...$context->injections('note'),
        ]);
    }
}
