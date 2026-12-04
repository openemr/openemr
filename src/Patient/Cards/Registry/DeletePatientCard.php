<?php

/**
 * The Delete Patient button. The template shows it only to a superuser, when the site
 * allows deleting patients.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

final readonly class DeletePatientCard implements PatientCard
{
    public const ID = 'delete_patient';

    public function __construct(private string $csrfToken)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): CardView
    {
        return new CardView('patient/partials/delete.html.twig', [
            'isAdmin' => $context->allows('admin', 'super'),
            'allowPatientDelete' => $context->globals->getBoolean('allow_pat_delete'),
            'csrf' => $this->csrfToken,
            'pid' => $context->pid,
        ]);
    }
}
