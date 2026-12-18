<?php

/**
 * Isolated tests for the columns of the Collections Report CSV export.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\CollectionsReportCsvColumn as Column;
use OpenEMR\Billing\CollectionsReportCsvColumns;
use PHPUnit\Framework\TestCase;

final class CollectionsReportCsvColumnsTest extends TestCase
{
    private const BASE = [
        Column::Insurance,
        Column::Name,
        Column::Invoice,
        Column::Dos,
        Column::Referrer,
        Column::Provider,
        Column::Charge,
        Column::Adjust,
        Column::Paid,
        Column::Balance,
    ];

    public function testDueInsShowsThePlanAwaitedNotThePrimary(): void
    {
        // Medicare (primary) has paid and closed; Medex (secondary) is owed.
        $columns = $this->columns(isDueIns: true);

        $this->assertSame('Medex', $columns->insurance('Medex', 'Medicare'));
    }

    public function testOtherCategoriesKeepThePrimaryInTheInsuranceColumn(): void
    {
        $columns = $this->columns(isDueIns: false);

        $this->assertSame('Medicare', $columns->insurance('', 'Medicare'));
    }

    public function testOtherCategoriesShowThePlanTheFilterMatched(): void
    {
        // Payer filter on Medex, which is the secondary on this invoice.
        $columns = $this->columns(isDueIns: false);

        $this->assertSame('Medex (Secondary)', $columns->insurance('', 'Medicare', 'Medex (Secondary)'));
    }

    public function testDueInsKeepsThePlanDueWhenAPayerIsChosen(): void
    {
        $columns = $this->columns(isDueIns: true);

        $this->assertSame('Medex', $columns->insurance('Medex', 'Medicare', 'Medex (Secondary)'));
    }

    public function testDueInsAddsAPrimaryColumnWhenAskedFor(): void
    {
        $columns = $this->columns(isDueIns: true, primaryInsurance: true)->columns();

        $this->assertSame(Column::Insurance, $columns[0]);
        $this->assertContains(Column::PrimaryInsurance, $columns);
    }

    public function testOtherCategoriesAddAPrimaryColumnWhenAskedForAsOnScreen(): void
    {
        $columns = $this->columns(isDueIns: false, primaryInsurance: true)->columns();

        $this->assertSame(Column::Insurance, $columns[0]);
        $this->assertContains(Column::PrimaryInsurance, $columns);
    }

    public function testNoPrimaryColumnUnlessAskedFor(): void
    {
        $columns = $this->columns(isDueIns: false)->columns();

        $this->assertNotContains(Column::PrimaryInsurance, $columns);
    }

    public function testNoOptionsGivesTheFixedColumnsOnly(): void
    {
        // Aging Days used to be written on every line while only the header
        // honored the box, shifting the columns after Balance.
        $this->assertSame(self::BASE, $this->columns(isDueIns: true)->columns());
    }

    public function testEveryOptionInReportOrder(): void
    {
        $columns = new CollectionsReportCsvColumns(
            isDueIns: true,
            ssn: true,
            dob: true,
            pubpid: true,
            policy: true,
            groupNumber: true,
            phone: true,
            city: true,
            primaryInsurance: true,
            agingDays: true,
            error: true,
        );

        $this->assertSame(Column::cases(), $columns->columns());
    }

    private function columns(bool $isDueIns, bool $primaryInsurance = false): CollectionsReportCsvColumns
    {
        return new CollectionsReportCsvColumns(
            isDueIns: $isDueIns,
            ssn: false,
            dob: false,
            pubpid: false,
            policy: false,
            groupNumber: false,
            phone: false,
            city: false,
            primaryInsurance: $primaryInsurance,
            agingDays: false,
            error: false,
        );
    }
}
