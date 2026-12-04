<?php

/**
 * The eRx (Ensora) links, when eRx is turned on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

final readonly class ErxCard implements PatientCard
{
    public const ID = 'erx';

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        if (!$context->globals->getBoolean('erx_enable')) {
            return null;
        }

        return new CardView('patient/partials/erx.html.twig', $context->injections(self::ID));
    }
}
