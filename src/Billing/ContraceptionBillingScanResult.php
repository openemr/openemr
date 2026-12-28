<?php

/**
 * The contraceptive method a visit's initial-consult service selected, if any.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class ContraceptionBillingScanResult
{
    /**
     * @param string $methodCode the IPPFCM code with the highest CYP, '' when none was found
     * @param float $cyp that method's CYP factor, -1 when none was found
     * @param int $providerId the provider of the selecting service, else the encounter's default provider
     */
    public function __construct(
        public string $methodCode,
        public float $cyp,
        public int $providerId,
    ) {
    }

    public function found(): bool
    {
        return $this->methodCode !== '';
    }
}
