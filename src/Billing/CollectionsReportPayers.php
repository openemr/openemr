<?php

/**
 * An invoice's insurance plans on the Collections Report, and who it is due from.
 *
 * The invoice is due from insurance while a plan on file for the date of
 * service is still open, whatever its statement count: an invoice moved back
 * to insurance after the patient had a statement (to rebill after a denial,
 * say) is due from that plan again. This is the statement list's rule,
 * SLEOB::dunningCount().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class CollectionsReportPayers
{
    /**
     * @param list<int> $payerIds insurance companies on file for the date of service, primary first
     * @param int $lastLevelClosed form_encounter.last_level_closed; below zero counts as zero
     * @param int $statementCount form_encounter.stmt_count
     */
    public function __construct(
        private array $payerIds,
        private int $lastLevelClosed,
        private int $statementCount,
    ) {
    }

    /**
     * Minus the insurance levels still open, or the statements the patient
     * has been sent when none is.
     */
    public function dunningCount(): int
    {
        return SLEOB::dunningCount($this->statementCount, $this->lastLevelClosed, count($this->payerIds));
    }

    /**
     * The level payment is awaited from: 1 primary, 2 secondary, 3 tertiary,
     * or 0 when the invoice is not due from insurance.
     */
    public function duePosition(): int
    {
        $closed = max(0, $this->lastLevelClosed);
        if ($this->dunningCount() >= 0 || !isset($this->payerIds[$closed])) {
            return 0;
        }
        return $closed + 1;
    }

    /**
     * The insurance company payment is awaited from, or 0 when the invoice
     * is not due from insurance.
     */
    public function duePayerId(): int
    {
        $position = $this->duePosition();
        return $position > 0 ? $this->payerIds[$position - 1] : 0;
    }

    /**
     * The level (1 primary, 2 secondary, 3 tertiary) at which an insurance
     * company is on the invoice for the Payer filter, or 0 when it is not.
     * With $dueOnly (Due Ins and Ins Summary), only the plan payment is
     * awaited from counts; otherwise any plan on file for the date of service.
     */
    public function levelOf(int $payerId, bool $dueOnly): int
    {
        if ($payerId <= 0) {
            return 0;
        }
        if ($dueOnly) {
            return $this->duePayerId() === $payerId ? $this->duePosition() : 0;
        }
        $index = array_search($payerId, $this->payerIds, true);
        return $index === false ? 0 : $index + 1;
    }

    /**
     * The primary insurance company, or 0 for a self-pay invoice.
     */
    public function primaryPayerId(): int
    {
        return $this->payerIds[0] ?? 0;
    }
}
