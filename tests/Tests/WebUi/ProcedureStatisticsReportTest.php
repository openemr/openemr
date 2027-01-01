<?php

/**
 * The procedure statistics report runs with the stock demographics layout.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class ProcedureStatisticsReportTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    public function testReportRunsWhenTheLayoutHasFieldsThatAreNotPatientColumns(): void
    {
        [$admin] = $this->signIn('admin', 'pass');
        $url = $this->baseUrl . '/interface/orders/procedure_stats.php';
        $form = new Crawler((string)$admin->get($url)->getBody());

        $response = $admin->post($url, ['form_params' => [
            'csrf_token_form' => $form->filterXPath('//input[@name="csrf_token_form"]')->attr('value'),
            'form_from_date' => '2026-01-01',
            'form_to_date' => '2026-12-31',
            'form_by' => '4',
            'form_show' => ['.age'],
            'form_sexes' => '3',
            'form_output' => '1',
            'form_submit' => 'form_submit',
        ]]);

        self::assertSame(200, $response->getStatusCode());
        $report = new Crawler((string)$response->getBody());
        self::assertCount(1, $report->filterXPath('//td[normalize-space(.)="Totals"]'), 'the report runs to its last row');

        $columns = $report->filterXPath('//select[@name="form_show[]"]/option')->extract(['value']);
        self::assertContains('race', $columns, 'patient columns are still offered');
        self::assertNotContains('related_persons', $columns);
        self::assertNotContains('additional_addresses', $columns);
    }
}
