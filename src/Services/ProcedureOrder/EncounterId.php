<?php

/**
 * A form_encounter.encounter id, typed so it can't be mixed up with a patient or order id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class EncounterId
{
    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw new \DomainException('Encounter id must be positive');
        }
    }
}
