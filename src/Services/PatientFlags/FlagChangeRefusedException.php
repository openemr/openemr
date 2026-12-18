<?php

/**
 * Thrown when a change to a flag definition or answer breaks a rule. Carries the reason as a
 * FlagChangeRefusal, which callers turn into a message; the exception text is for logs only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final class FlagChangeRefusedException extends \DomainException
{
    public function __construct(public readonly FlagChangeRefusal $refusal)
    {
        parent::__construct('Patient flag change refused: ' . $refusal->name);
    }
}
