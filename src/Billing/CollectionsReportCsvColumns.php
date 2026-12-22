<?php

/**
 * The columns of the Collections Report CSV export.
 *
 * The header line and every detail line are written from the same list, so a
 * column can't appear in one and not the other. When the report is run for
 * Due Ins, the Insurance column holds the plan payment is awaited from (as on
 * screen). As on screen, the primary plan gets its own column when asked for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class CollectionsReportCsvColumns
{
    public function __construct(
        private bool $isDueIns,
        private bool $ssn,
        private bool $dob,
        private bool $pubpid,
        private bool $policy,
        private bool $groupNumber,
        private bool $phone,
        private bool $city,
        private bool $primaryInsurance,
        private bool $agingDays,
        private bool $error,
    ) {
    }

    /**
     * @return list<CollectionsReportCsvColumn>
     */
    public function columns(): array
    {
        $wanted = [
            [CollectionsReportCsvColumn::Insurance, true],
            [CollectionsReportCsvColumn::Name, true],
            [CollectionsReportCsvColumn::Ssn, $this->ssn],
            [CollectionsReportCsvColumn::Dob, $this->dob],
            [CollectionsReportCsvColumn::Pubpid, $this->pubpid],
            [CollectionsReportCsvColumn::Policy, $this->policy],
            [CollectionsReportCsvColumn::GroupNumber, $this->groupNumber],
            [CollectionsReportCsvColumn::Phone, $this->phone],
            [CollectionsReportCsvColumn::City, $this->city],
            // As on screen, in every category; outside Due Ins it repeats Insurance.
            [CollectionsReportCsvColumn::PrimaryInsurance, $this->primaryInsurance],
            [CollectionsReportCsvColumn::Invoice, true],
            [CollectionsReportCsvColumn::Dos, true],
            [CollectionsReportCsvColumn::Referrer, true],
            [CollectionsReportCsvColumn::Provider, true],
            [CollectionsReportCsvColumn::Charge, true],
            [CollectionsReportCsvColumn::Adjust, true],
            [CollectionsReportCsvColumn::Paid, true],
            [CollectionsReportCsvColumn::Balance, true],
            [CollectionsReportCsvColumn::AgingDays, $this->agingDays],
            [CollectionsReportCsvColumn::Error, $this->error],
        ];
        $columns = [];
        foreach ($wanted as [$column, $include]) {
            if ($include) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /**
     * The Insurance column: for Due Ins, the plan payment is awaited from;
     * otherwise the plan the Payer filter matched when a payer is chosen, as
     * on screen, and the primary plan when none is.
     */
    public function insurance(string $dueInsurance, string $primaryInsurance, string $matchedInsurance = ''): string
    {
        if ($this->isDueIns) {
            return $dueInsurance;
        }
        return $matchedInsurance !== '' ? $matchedInsurance : $primaryInsurance;
    }
}
