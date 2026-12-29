<?php

/**
 * The insurance level an invoice is done with, as the invoice page saves it.
 *
 * Only the level is saved. The statement count belongs to the statement runs,
 * which add to it; the page shows it but doesn't write it back, so a page
 * opened before a run and saved after it can't put the old count back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Invoice;

use OpenEMR\Common\Database\QueryUtils;

final class InvoiceLevelClosed
{
    /**
     * @param int $level the last insurance level done with: 0 none, 1 primary, 2 secondary, 3 tertiary
     */
    public static function save(int $patientId, int $encounterId, int $level): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_encounter SET last_level_closed = ? WHERE pid = ? AND encounter = ?',
            [$level, $patientId, $encounterId]
        );
    }
}
