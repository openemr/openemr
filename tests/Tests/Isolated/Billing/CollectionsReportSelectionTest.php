<?php

/**
 * Invoice selections for the Collections report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    amp42 <73375425+amp42@users.noreply.github.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 amp42
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\CollectionsReportSelection;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\TestCase;

final class CollectionsReportSelectionTest extends TestCase
{
    public function testCsvRestoresAllCheckedInvoicesInOrder(): void
    {
        $invoices = [];
        for ($i = 1; $i <= 2980; $i++) {
            $invoices[] = "17.$i";
        }
        $selection = CollectionsReportSelection::fromPost([
            'form_csvexport' => 'true',
            'form_csv_invoices' => Json::encode($invoices),
        ]);

        self::assertSame($invoices, array_keys($selection));
        self::assertSame('on', $selection['17.2980']);
    }

    public function testLegacyCheckboxesStillWork(): void
    {
        $legacy = ['5.6' => 'on'];
        foreach ([['form_csvexport' => 'true'], ['form_export' => 'true'], ['form_csvexport' => 'true', 'form_clear_ins_debt' => 'true']] as $action) {
            self::assertSame($legacy, CollectionsReportSelection::fromPost($action + ['form_cb' => $legacy]));
        }
    }

    public function testExportAndClearInsuranceDebtReadTheList(): void
    {
        $post = ['form_cb' => ['5.6' => 'on'], 'form_csv_invoices' => '["1.2","1.3"]'];
        $expected = ['1.2' => 'on', '1.3' => 'on'];

        // Export Selected to Collections clears form_csvexport; Clear Insurance Debt sets it.
        self::assertSame($expected, CollectionsReportSelection::fromPost($post + ['form_export' => 'true', 'form_csvexport' => '']));
        self::assertSame($expected, CollectionsReportSelection::fromPost($post + ['form_clear_ins_debt' => 'true', 'form_csvexport' => 'true']));
    }

    public function testARefreshIgnoresTheList(): void
    {
        $legacy = ['5.6' => 'on'];
        self::assertSame($legacy, CollectionsReportSelection::fromPost([
            'form_refresh' => 'true',
            'form_cb' => $legacy,
            'form_csv_invoices' => '["1.2"]',
        ]));
    }

    public function testEmptyOrInvalidListNeverSelectsAPartialSet(): void
    {
        foreach (['[]', '["1.2",', '["1.2","bad"]', '["1.2",3]', '{}', ['1.2']] as $invalid) {
            self::assertSame([], CollectionsReportSelection::fromPost([
                'form_csvexport' => 'true',
                'form_csv_invoices' => $invalid,
            ]));
        }
    }
}
