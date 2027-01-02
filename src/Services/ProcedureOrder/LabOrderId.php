<?php

/**
 * A procedure_order.procedure_order_id, typed so it can't be mixed up with another kind of id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class LabOrderId
{
    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw new \DomainException('Lab order id must be positive');
        }
    }
}
