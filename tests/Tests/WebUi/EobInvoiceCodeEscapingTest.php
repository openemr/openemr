<?php

/**
 * A billing code is text in the payment field script of the EOB invoice page, whatever it contains.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class EobInvoiceCodeEscapingTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const CODE = "x',alert(1),'y";

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    #[Test]
    public function aBillingCodeStaysInsideItsScriptString(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $admin->get($this->baseUrl . '/interface/patient_file/encounter/diagnosis.php', ['query' => [
            'mode' => 'add',
            'type' => 'CPT4',
            'code' => self::CODE,
            'text' => 'Fixture charge',
            'modifier' => '',
            'units' => '1',
            'fee' => '10.00',
            'payment_method' => '',
            'insurance_company' => '',
            'csrf_token_form' => $token,
        ]]);

        $invoice = $admin->get($this->baseUrl . '/interface/billing/sl_eob_invoice.php', ['query' => [
            'id' => $this->encounterFormId($admin, $token, $pid, $encounter),
        ]]);

        $field = (new Crawler((string)$invoice->getBody()))
            ->filterXPath(sprintf('//input[@name="form_line[%s][pay]"]', self::CODE));
        $this->assertCount(1, $field, 'the invoice shows the charge');
        $script = (string)$field->attr('onkeyup');
        foreach (['pay', 'adj', 'bal'] as $column) {
            $this->assertStringContainsString('"form_line[' . self::CODE . '][' . $column . ']"', $script);
        }
    }
}
