<?php

/**
 * The insurance companies a remittance file is posted for, worked out as unattended posting does.
 *
 * A person posting the file by hand is offered this company, or each check's own when there are
 * several, so that both ways of posting a file look for its earlier postings under the same one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EraAutoPost;

final readonly class RemittancePayer
{
    public function __construct(
        private RemittanceReader $reader,
        private CheckPoster $poster,
    ) {
    }

    /**
     * @return list<int> the insurance_companies.id the file's checks lead to, each once; empty when
     *                   the file cannot be read, has no check, or a check leads to no company
     */
    public function forFile(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $remittance = $this->reader->read($path);
        if ($remittance->error !== '' || $remittance->checks === []) {
            return [];
        }
        $payers = [];
        foreach ($remittance->checks as $check) {
            $payer = $this->poster->payerFor($check);
            if (!ctype_digit($payer) || (int) $payer === 0) {
                return [];
            }
            $payers[(int) $payer] = true;
        }
        return array_keys($payers);
    }
}
