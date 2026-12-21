<?php

/**
 * Invoice selections for the Collections report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    amp42 <73375425+amp42@users.noreply.github.com>
 * @copyright Copyright (c) 2026 amp42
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

    public function testLegacyCheckboxesStillWorkAndWriteActionsIgnoreTheCsvList(): void
    {
        $legacy = ['5.6' => 'on'];
        $post = ['form_csvexport' => 'true', 'form_cb' => $legacy];
        self::assertSame($legacy, CollectionsReportSelection::fromPost($post));

        $post['form_csv_invoices'] = '["1.2"]';
        foreach (['form_export', 'form_clear_ins_debt'] as $action) {
            self::assertSame($legacy, CollectionsReportSelection::fromPost($post + [$action => 'true']));
            self::assertSame($legacy, CollectionsReportSelection::fromPost($post + [$action => '0']));
        }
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
