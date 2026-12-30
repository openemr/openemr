<?php

/**
 * The invoice identity and lookup state for one ERA claim payment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Pedro P. Camellon <pedropcamellon@gmail.com>
 * @copyright Copyright (c) 2026 Pedro P. Camellon <pedropcamellon@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EraPosting;

final readonly class ClaimIdentity
{
    /**
     * @param array<mixed> $codes
     * @param array<mixed> $encounterRow
     */
    public function __construct(
        public string $invoiceNumber,
        public int $pid,
        public int $encounter,
        public array $codes,
        public array $encounterRow,
        public bool $notFound,
        public bool $ambiguous,
        public bool $lineControlMismatch,
    ) {
    }
}
