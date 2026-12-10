<?php

/**
 * E2e test: the Past Encounters list links each billed encounter to the Billing Manager.
 *
 * Finding one encounter in the Billing Manager meant opening it from the
 * menu, clearing its opening criteria (today's date of service, unbilled),
 * choosing Encounter and typing the number. A billed encounter in the Past
 * Encounters list now has a Billing Manager link that opens the Billing
 * Manager tab with that encounter as its only criterion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use OpenEMR\Tests\E2e\Xpaths\XpathsConstants;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\PantherTestCase;

class PastEncountersBillingManagerLinkTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    /**
     * Marks the fixture rows (patient pubpid, encounter reason), so cleanup
     * removes only what this test created.
     */
    private const FIXTURE_MARKER = 'e2e-test-past-enc-billing-manager';
    private const BILLING_MANAGER_IFRAME = "//*[@id='framesDisplay']//iframe[@name='bil0']";

    private int $pid = 0;
    private int $billedEncounter = 0;
    private int $uncodedEncounter = 0;

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testLinkOpensTheBillingManagerOnThatEncounterAlone(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $this->openPastEncounters();

            // Both encounters are listed; the link is on the one that has charges.
            $rows = $this->client->executeScript(
                'return Array.from(document.querySelectorAll("tr.encrow")).map(function (tr) { return tr.id.split("~")[0]; });'
            );
            $this->assertEqualsCanonicalizing([(string) $this->billedEncounter, (string) $this->uncodedEncounter], $rows);
            $links = $this->client->executeScript(
                'return Array.from(document.querySelectorAll("a.billing-manager-link")).map(function (a) { return a.closest("tr").id.split("~")[0]; });'
            );
            $this->assertSame([(string) $this->billedEncounter], $links, 'Only an encounter with charges should have a Billing Manager link');

            $this->client->findElement(WebDriverBy::cssSelector('a.billing-manager-link'))->click();

            $this->client->switchTo()->defaultContent();
            $this->client->waitFor(self::BILLING_MANAGER_IFRAME, 30);
            $this->assertSame(
                'bil0',
                $this->client->executeScript('return app_view_model.application_data.tabs.tabsList().filter(function (t) { return t.visible(); }).map(function (t) { return t.name(); }).join(",");'),
                'The Billing Manager tab should be the one showing'
            );
            $this->switchToIFrame(self::BILLING_MANAGER_IFRAME);
            $this->client->waitFor('#final_this_page_criteria', 30);

            // The encounter is from 2020 and already billed, so the Billing
            // Manager's opening criteria (today, unbilled) would both hide it.
            $this->assertSame(
                ['Encounter = ' . $this->billedEncounter],
                $this->client->executeScript('return Array.from(document.querySelectorAll("#final_this_page_criteria option")).map(function (o) { return o.textContent.trim(); });'),
                'The encounter should be the only search criterion'
            );
            $this->assertSame(
                (string) $this->billedEncounter,
                $this->client->executeScript('return document.getElementById("text_master_form_encounter_encounter").value;')
            );
            $listed = $this->client->executeScript('return document.body.textContent;');
            $this->assertIsString($listed);
            $this->assertStringContainsString('Billmanagertest', $listed, 'The encounter\'s patient should be listed');
            $this->assertStringContainsString('99213', $listed, 'The encounter\'s charge should be listed');
        } finally {
            try {
                if (isset($this->client)) {
                    $this->client->quit();
                }
            } finally {
                $this->cleanUpFixtureData();
            }
        }
    }

    /**
     * Selects the fixture patient in the app shell, then opens the Past
     * Encounters list in the encounter tab, as the patient menu does.
     */
    private function openPastEncounters(): void
    {
        $this->client->executeScript(
            <<<'JS'
            const params = new URLSearchParams({set_pid: arguments[0], csrf_token_form: csrf_token_js});
            navigateTab(webroot_url + '/interface/patient_file/summary/demographics.php?' + params, 'pat');
            JS,
            [$this->pid]
        );
        $this->client->wait(30)->until(
            fn(): bool => $this->client->executeScript('var p = app_view_model.application_data[attendant_type](); return p ? String(p.pid()) : "";') === (string) $this->pid,
            'The patient was not selected in the app shell'
        );
        $this->client->executeScript(
            "navigateTab(webroot_url + '/interface/patient_file/history/encounters.php', 'enc', function () { activateTabByName('enc', true); });"
        );
        $this->client->waitFor(XpathsConstants::ENCOUNTER_IFRAME, 30);
        $this->switchToIFrame(XpathsConstants::ENCOUNTER_IFRAME);
        $this->client->waitFor('a.billing-manager-link', 30);
    }

    private function insertFixtureData(): void
    {
        $this->cleanUpFixtureData();

        $this->pid = $this->toInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS pid FROM patient_data', 'pid'));
        QueryUtils::sqlInsert(
            'INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, date) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$this->pid, self::FIXTURE_MARKER, 'Past', 'Billmanagertest', '1970-01-01', 'Female']
        );
        $this->billedEncounter = $this->insertEncounter('2020-03-02 09:00:00');
        $this->uncodedEncounter = $this->insertEncounter('2020-03-09 09:00:00');
        QueryUtils::sqlInsert(
            'INSERT INTO billing (date, code_type, code, pid, provider_id, user, groupname, authorized, encounter, code_text, billed, activity, bill_date, units, fee)'
            . ' VALUES (?, ?, ?, ?, 1, 1, ?, 1, ?, ?, 1, 1, ?, 1, ?)',
            ['2020-03-02 09:00:00', 'CPT4', '99213', $this->pid, 'Default', $this->billedEncounter, 'Office visit', '2020-03-03 09:00:00', '75.00']
        );
    }

    /**
     * An encounter with its New Patient Encounter form row, which the Past
     * Encounters list joins on.
     */
    private function insertEncounter(string $date): int
    {
        $encounter = $this->toInt(QueryUtils::generateId());
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO form_encounter (date, reason, pid, encounter, provider_id) VALUES (?, ?, ?, ?, 1)',
            [$date, self::FIXTURE_MARKER, $this->pid, $encounter]
        );
        QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0, ?)',
            [$date, $encounter, 'New Patient Encounter', $formId, $this->pid, 'admin', 'Default', 'newpatient']
        );
        return $encounter;
    }

    private function cleanUpFixtureData(): void
    {
        $fixturePid = 'SELECT pid FROM patient_data WHERE pubpid = ?';
        foreach (['billing', 'forms'] as $table) {
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . $table . ' WHERE pid IN (' . $fixturePid . ')', [self::FIXTURE_MARKER]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE reason = ?', [self::FIXTURE_MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pubpid = ?', [self::FIXTURE_MARKER]);
    }

    private function toInt(mixed $value): int
    {
        if (!is_numeric($value)) {
            $this->fail('Expected a number from the database, got ' . get_debug_type($value));
        }
        return (int) $value;
    }
}
