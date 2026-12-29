<?php

/**
 * One invoice (visit) on a patient statement, and what the statement shows due on it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

final readonly class StatementVisit
{
    /**
     * @param int $invoiceId form_encounter.id
     * @param int $encounter form_encounter.encounter
     * @param string $amount the balance the visit's lines add to the statement, as "0.00"
     */
    public function __construct(
        public int $invoiceId,
        public int $encounter,
        public string $amount,
    ) {
    }
}
