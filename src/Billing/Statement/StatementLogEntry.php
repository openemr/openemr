<?php

/**
 * One statement a visit was on, as the statement log recorded it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

final readonly class StatementLogEntry
{
    /**
     * @param string $statementDate Y-m-d
     * @param string $method patient_statements.method: mail, email, portal or other
     * @param string $amount the visit's balance on the statement, as stored (2 decimals)
     * @param ?int $documentId the saved statement; null for the portal
     */
    public function __construct(
        public string $statementDate,
        public string $method,
        public string $amount,
        public ?int $documentId,
    ) {
    }
}
