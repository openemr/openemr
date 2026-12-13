<?php

/**
 * E2e test: several patients open as patient tabs in one window.
 *
 * Switching patients keeps each patient's pages loaded, so work is not lost;
 * a request from a hidden patient's page is refused, and its patient tab
 * shows it was not saved; and opening one patient more than the max shows the
 * limit dialog and changes nothing. See docs/multi-patient-tabs.md.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\PantherTestCase;

class PatientTabsTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    /** Marks the fixture patients (pubpid), so cleanup removes only what this test created. */
    private const FIXTURE_MARKER = 'e2e-test-patient-tabs';
    private const MAX_OPEN = 2;

    /** @var list<int> */
    private array $pids = [];
    private ?string $savedMaxOpen = null;
    private bool $maxOpenSaved = false;

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testSwitchingPatientsKeepsTheirPagesAndRefusesAHiddenPatientsSave(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;

            $this->openPatient($first);
            // Something only this page load has: a reload would lose it.
            $this->client->executeScript('activeChartFrame().oeE2eMark = "kept";');
            $firstTab = $this->client->executeScript('return activePatientTab().id;');
            $this->assertIsString($firstTab);

            $this->openPatient($second);
            $this->assertSame([$first, $second], $this->openPids(), 'Both patients should be open, in the order opened');
            $this->assertSame($second, $this->sessionPid(), 'The session patient should be the shown one');

            $refusal = $this->client->executeAsyncScript(
                <<<'JS'
                const done = arguments[arguments.length - 1];
                const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === 'pat' && t.owner() === arguments[0]);
                const body = new URLSearchParams({mode: 'session_key', key: 'pid', csrf_token_form: csrf_token_js});
                tab.window.fetch(webroot_url + '/library/ajax/set_pt.php?csrf_token_form=' + encodeURIComponent(csrf_token_js), {method: 'POST', body: body})
                    .then((r) => done([r.status, r.headers.get('X-OpenEMR-Patient-Tab-Refused')]), (e) => done(String(e)));
                JS,
                [$firstTab]
            );
            $this->assertSame([409, $firstTab], $refusal, "A request from the hidden patient's page should be refused and name its patient tab");
            $this->assertTrue(
                $this->client->executeScript('return findPatientTab(arguments[0]).notSaved();', [$firstTab]),
                "The hidden patient's tab should show it was not saved"
            );
            $this->assertSame($second, $this->sessionPid(), 'The refused request should not change the session patient');

            $this->client->executeScript('patientTabClicked(findPatientTab(arguments[0]));', [$firstTab]);
            $this->waitForShownPatient($first);
            $this->assertSame('kept', $this->client->executeScript('return activeChartFrame().oeE2eMark || null;'), "The first patient's page should still be loaded after switching back");
            $this->assertFalse(
                $this->client->executeScript('return findPatientTab(arguments[0]).notSaved();', [$firstTab]),
                'The not-saved mark should clear on switching back'
            );
            $this->assertSame($first, $this->sessionPid(), 'The session patient should follow the switch');
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testOpeningOnePatientMoreThanTheMaxShowsTheLimitDialogAndChangesNothing(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second, $third] = $this->pids;

            $this->openPatient($first);
            $this->openPatient($second);
            $this->client->executeScript('openPatientTab(arguments[0]);', [$third]);
            $this->client->wait(30)->until(
                fn(): bool => $this->client->executeScript('return !!document.querySelector("#patient-tab-limit.show");') === true
            );
            $this->assertSame([$first, $second], $this->openPids(), 'No patient should open over the max');
            $this->assertSame($second, $this->sessionPid(), 'The session patient should not change');

            $this->client->executeScript('document.querySelector("#patient-tab-limit .patient-tab-limit-list button").click();');
            $this->client->wait(30)->until(fn(): bool => $this->openPids() === [$second]);
            $this->assertNotSame(
                '',
                $this->client->executeScript('return document.querySelector("#patient-tab-limit .patient-tab-limit-message").textContent;'),
                'The dialog should say a patient can be opened now'
            );
        } finally {
            $this->tearDownSession();
        }
    }

    private function openPatient(int $pid): void
    {
        $this->client->executeScript('openPatientTab(arguments[0]);', [$pid]);
        $this->waitForShownPatient($pid);
    }

    /**
     * Wait until $pid is the shown patient and its dashboard has loaded.
     */
    private function waitForShownPatient(int $pid): void
    {
        $this->client->executeScript(
            <<<'JS'
            window.activeChartFrame = function () {
                const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === 'pat' && !t.parked());
                return tab ? tab.window : null;
            };
            JS
        );
        $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
            <<<'JS'
            const shown = activePatientTab();
            const frame = activeChartFrame();
            return !!shown && shown.pid() === arguments[0] && !!frame && frame.document.readyState === 'complete'
                && frame.location.pathname.endsWith('/demographics.php');
            JS,
            [$pid]
        ) === true);
    }

    /**
     * @return list<int>
     */
    private function openPids(): array
    {
        $pids = $this->client->executeScript('return app_view_model.application_data.patientTabs().map((t) => t.pid());');
        $this->assertIsArray($pids);
        return array_values(array_map($this->toInt(...), $pids));
    }

    /**
     * The shown patient as the server has it.
     */
    private function sessionPid(): ?int
    {
        $pid = $this->client->executeAsyncScript(
            <<<'JS'
            const done = arguments[arguments.length - 1];
            const body = new URLSearchParams({action: 'list', csrf_token_form: csrf_token_js});
            fetch(webroot_url + '/library/ajax/patient_tabs.php', {method: 'POST', body: body})
                .then((r) => r.json())
                .then((b) => done((b.tabs.find((t) => t.id === b.active) || {pid: null}).pid), (e) => done(String(e)));
            JS
        );
        return $pid === null ? null : $this->toInt($pid);
    }

    private function insertFixtureData(): void
    {
        $this->cleanUpFixtureData();

        $value = QueryUtils::fetchSingleValue('SELECT gl_value FROM globals WHERE gl_name = ? AND gl_index = 0', 'gl_value', ['gbl_pt_max_open']);
        $this->savedMaxOpen = is_string($value) ? $value : null;
        $this->maxOpenSaved = true;
        QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', ['gbl_pt_max_open', (string) self::MAX_OPEN]);

        $this->pids = [];
        foreach ([['Ann', 'Tabfirst'], ['Bea', 'Tabsecond'], ['Cal', 'Tabthird']] as [$fname, $lname]) {
            $pid = $this->toInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS pid FROM patient_data', 'pid'));
            QueryUtils::sqlInsert(
                'INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, date) VALUES (?, ?, ?, ?, ?, ?, NOW())',
                [$pid, self::FIXTURE_MARKER, $fname, $lname, '1970-01-01', 'Female']
            );
            $this->pids[] = $pid;
        }
    }

    private function tearDownSession(): void
    {
        try {
            if (isset($this->client)) {
                $this->client->quit();
            }
        } finally {
            $this->cleanUpFixtureData();
        }
    }

    private function cleanUpFixtureData(): void
    {
        if ($this->maxOpenSaved) {
            if ($this->savedMaxOpen === null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM globals WHERE gl_name = ? AND gl_index = 0', ['gbl_pt_max_open']);
            } else {
                QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', ['gbl_pt_max_open', $this->savedMaxOpen]);
            }
            $this->maxOpenSaved = false;
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pubpid = ?', [self::FIXTURE_MARKER]);
    }

    private function toInt(mixed $value): int
    {
        if (!is_numeric($value)) {
            $this->fail('Expected a number, got ' . get_debug_type($value));
        }
        return (int) $value;
    }
}
