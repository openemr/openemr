<?php

/**
 * A saved value stays inside the attribute that shows it, whatever quotes it contains.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class FieldValueEscapingTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const DOUBLE_QUOTED = 'x" onfocus="alert(1)';
    private const SINGLE_QUOTED = "x' onfocus='alert(1)";

    private Client $admin;
    private string $token = '';
    private string $pid = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$this->admin, $this->token] = $this->signIn('admin', 'pass');
        $this->pid = $this->addPatient($this->admin, $this->token);
        $this->addEncounter($this->admin, $this->token, 'normal');
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $path, array $fields): ResponseInterface
    {
        return $this->admin->post($this->baseUrl . $path, [
            'form_params' => ['csrf_token_form' => $this->token] + $fields,
        ]);
    }

    private function open(string $path): Crawler
    {
        $response = $this->admin->get($this->baseUrl . $path);
        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $path . ': ' . $body);
        return new Crawler($body);
    }

    /**
     * Opens the one form of this kind in the session encounter, as its Edit button does.
     */
    private function openSavedForm(string $directory): Crawler
    {
        $summary = $this->open('/interface/patient_file/encounter/forms.php')->html();
        $pattern = '/openEncounterForm\((?:"|&quot;)' . $directory . '(?:"|&quot;),[^,]*,\s*(?:"|&quot;)?(\d+)/';
        $id = u($summary)->match($pattern)[1] ?? null;
        $this->assertIsString($id, $directory . ' form saved');
        return $this->open("/interface/patient_file/encounter/view_form.php?formname=$directory&id=$id");
    }

    private function assertHolds(string $value, Crawler $field, string $attribute, string $what): void
    {
        $this->assertCount(1, $field, $what . ' shown');
        $this->assertSame($value, $field->attr($attribute), $what);
        $this->assertNull($field->attr('onfocus'), $what . ' adds no event handler');
    }

    /**
     * Adds the Transfer Summary form's table, which a new installation does not have.
     */
    private function installTransferSummary(): void
    {
        $administration = '/interface/forms_admin/forms_admin.php';
        $token = '&csrf_token_form=' . $this->token;
        $this->open($administration . '?method=register&name=transfer_summary' . $token);
        $id = $this->open($administration)
            ->filterXPath('//tr[td[2][normalize-space()="Transfer Summary"]]/td[1]')
            ->text();
        $this->open($administration . '?method=install_db&id=' . trim($id) . $token);
    }

    #[Test]
    public function theTransferSummaryShowsItsDestination(): void
    {
        $this->installTransferSummary();
        $this->post('/interface/forms/transfer_summary/save.php?id=0', [
            'client_name' => 'Fixture',
            'transfer_to' => self::DOUBLE_QUOTED,
            'transfer_date' => '2026-12-01',
            'status_of_admission' => '',
            'diagnosis' => '',
            'intervention_provided' => '',
            'overall_status_of_discharge' => '',
        ]);

        $field = $this->openSavedForm('transfer_summary')->filterXPath('//input[@name="transfer_to"]');

        $this->assertHolds(self::DOUBLE_QUOTED, $field, 'value', 'the destination');
    }

    #[Test]
    public function theFunctionalStatusFormShowsItsCodeAndCodeText(): void
    {
        $this->post('/interface/forms/functional_cognitive_status/save.php?id=0', [
            'code' => [self::DOUBLE_QUOTED],
            'codetext' => ['text ' . self::DOUBLE_QUOTED],
            'code_date' => ['2026-12-01'],
            'description' => ['Fixture'],
            'activity1' => ['0'],
        ]);

        $form = $this->openSavedForm('functional_cognitive_status');

        $this->assertHolds(self::DOUBLE_QUOTED, $form->filterXPath('//input[@id="code_1"]'), 'value', 'the code');
        $codeText = $form->filterXPath('//input[@id="codetext_1"]');
        $this->assertHolds('text ' . self::DOUBLE_QUOTED, $codeText, 'value', 'the code text');
    }

    #[Test]
    public function theFeeSheetShowsItsNoteCodes(): void
    {
        $feeSheet = '/interface/forms/fee_sheet/new.php';
        $this->post($feeSheet, [
            'bn_save_stay' => '1',
            'bill' => [[
                'code_type' => 'CPT4',
                'code' => '99213',
                'units' => '1',
                'price' => '10.00',
                'notecodes' => self::SINGLE_QUOTED,
            ]],
            'prod' => [],
        ]);

        $field = $this->open($feeSheet)->filterXPath('//input[@name="bill[0][notecodes]"]');

        $this->assertHolds(self::SINGLE_QUOTED, $field, 'value', 'the note codes');
    }

    #[Test]
    public function theIssueListShowsTheDiagnosisInItsTooltip(): void
    {
        $title = 'Fixture ' . self::letters();
        $this->post('/interface/patient_file/summary/add_edit_issue.php', [
            'form_save' => '1',
            'issue' => '',
            'thispid' => $this->pid,
            'thisenc' => '0',
            'form_type' => '0',
            'form_title' => $title,
            'form_begin' => '2026-12-01',
            'form_diagnosis' => 'ICD10:' . self::DOUBLE_QUOTED,
        ]);

        $link = $this->open('/interface/patient_file/summary/stats_full.php?active=all')
            ->filterXPath(sprintf('//a[normalize-space()="%s"]', $title));

        $this->assertCount(1, $link, 'the issue is listed');
        $this->assertStringStartsWith('ICD10:' . self::DOUBLE_QUOTED, (string)$link->attr('title'));
        $this->assertNull($link->attr('onfocus'), 'the tooltip adds no event handler');
    }
}
