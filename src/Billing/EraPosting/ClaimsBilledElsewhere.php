<?php

/**
 * The claim payments in an ERA for claims another system billed: a payer puts
 * every claim it paid the provider on one remittance, whichever system sent the
 * claim. They are not in the database and nothing can be posted for them, so the
 * posting report lists them in one place instead of among the claims it posts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EraPosting;

use Symfony\Component\HttpFoundation\Request;

final class ClaimsBilledElsewhere
{
    /** @var list<ClaimPayment> */
    private array $claims = [];

    /**
     * The one instance for this request, shared by every call of the claim callback.
     */
    public static function forRequest(Request $request): self
    {
        $kept = $request->attributes->get(self::class);
        if (!$kept instanceof self) {
            $kept = new self();
            $request->attributes->set(self::class, $kept);
        }
        return $kept;
    }

    /**
     * Keeps a claim payment that was not found and whose claim id is not one OpenEMR
     * sends. A claim id of ours that was not found stays in the report: that one is
     * a claim to look for. So does one that fits more than one patient.
     *
     * @return bool true when kept, so the caller leaves its lines out of the report
     */
    public function keep(ClaimPayment $claim, ClaimPostingResult $result): bool
    {
        if (
            !$result->hasIssue(ClaimIssue::ClaimNotFound)
            || $result->hasIssue(ClaimIssue::ClaimIdAmbiguous)
            || $claim->hasOurClaimIdForm()
        ) {
            return false;
        }
        $this->claims[] = $claim;
        return true;
    }

    /**
     * @return list<ClaimPayment> in the order the ERA has them
     */
    public function claims(): array
    {
        return $this->claims;
    }

    public function count(): int
    {
        return count($this->claims);
    }

    /**
     * What the payer paid on the claims kept (CLP04).
     */
    public function totalPaid(): float
    {
        $paid = array_map(static fn(ClaimPayment $claim): float => $claim->paymentAmount, $this->claims);
        return round(array_sum($paid), 2);
    }
}
