<?php

/**
 * The id of a patient_flag_definition row, kept apart from option ids so the two can't be swapped.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class FlagDefinitionId
{
    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw new \DomainException('Flag definition id must be positive');
        }
    }
}
