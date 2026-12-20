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

use Facebook\WebDriver\Exception\TimeoutException;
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
    /**
     * The globals these tests set, with the values they had before, to put back after.
     *
     * @var array<string, ?string>
     */
    private array $savedGlobals = [];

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
    public function testAHomeBadgeShowsItsPageWithNoPatientBarOrTabRow(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first] = $this->pids;

            $this->openPatient($first);
            $this->client->executeScript('activeChartFrame().oeE2eMark = "kept";');
            $firstTab = $this->client->executeScript('return activePatientTab().id;');
            $this->assertIsString($firstTab);

            $this->client->executeScript('document.querySelector(".patient-badges [data-home-view=fin]").click();');
            $this->client->wait(10)->until(
                fn(): bool => $this->client->executeScript('return app_view_model.application_data.homeViewShown() === "fin" && activePatientTab() === null;') === true
            );
            $this->assertSame(0, $this->sessionPid() ?? 0, 'The Finder should show no patient');
            $this->assertSame(
                [false, false, true],
                $this->client->executeScript(
                    'const shown = (id) => document.getElementById(id).offsetParent !== null;'
                    . ' return [shown("attendantData"), shown("tabs_div"), document.querySelector("iframe[name=fin]").offsetParent !== null];'
                ),
                'The Finder should be shown without the patient bar or the tab row'
            );
            $this->assertSame(
                [],
                $this->client->executeScript('return app_view_model.application_data.tabs.sharedTabs().map((t) => t.name()).filter((n) => ["cal", "fin", "flb", "rcb", "msg", "tsk"].includes(n));'),
                'The home views should never be in the tab row'
            );
            $this->assertSame(
                409,
                $this->sessionKeyStatusFrom('app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === "pat" && t.owner() === ' . json_encode($firstTab) . ').window'),
                "A request from the hidden patient's page should be refused while no patient is shown"
            );

            $this->client->executeScript('patientTabClicked(findPatientTab(arguments[0]));', [$firstTab]);
            $this->waitForShownPatient($first);
            $this->assertSame('kept', $this->client->executeScript('return activeChartFrame().oeE2eMark || null;'), "The patient's page should still be loaded after the Finder");
            $this->assertTrue(
                $this->client->executeScript('return document.getElementById("attendantData").offsetParent !== null && document.getElementById("tabs_div").offsetParent !== null;'),
                'The patient bar and the tab row should come back with the patient'
            );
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

            // New/Search opens the form in the shown patient's chart tab: at the max the limit dialog
            // shows first, so nothing gets typed into a form that closing a patient would close.
            // (The dialog is still open from above; its open and close animations make re-opening it here racy.)
            $this->assertTrue(
                $this->client->executeScript('return patientTabsStopNewPatientForm(webroot_url + "/interface/new/new.php");'),
                'New/Search should be stopped at the max'
            );
            $this->client->executeScript('navigateTab(webroot_url + "/interface/new/new.php", "pat", function () {});');
            sleep(2);
            $this->assertStringEndsWith('/demographics.php', $this->toStringValue($this->client->executeScript('return activeChartFrame().location.pathname;')), 'The New Patient form should not open at the max');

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

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testADialogLeftOpenAcrossASwitchCannotSaveToTheNewPatient(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;

            $this->openPatient($first);
            $this->client->executeScript(
                'activeChartFrame().dlgopen(webroot_url + "/interface/patient_file/summary/demographics_full.php", "e2eDialog", "modal-lg", 500, "", "Dialog", {type: "iframe"});'
            );
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const f = document.querySelector("iframe[name=e2eDialog]"); return !!f && f.contentWindow.location.pathname.endsWith("/demographics_full.php")'
                . ' && f.contentWindow.document.readyState === "complete" && !(f.contentWindow.jQuery && f.contentWindow.jQuery.active > 0);'
            ) === true);
            $this->assertSame(200, $this->sessionKeyStatusFrom('document.querySelector("iframe[name=e2eDialog]").contentWindow'), 'The dialog should save while its patient is shown');

            $this->openPatient($second);

            $this->assertSame(409, $this->sessionKeyStatusFrom('document.querySelector("iframe[name=e2eDialog]").contentWindow'), "The first patient's dialog should be refused once the second patient is shown");
            $this->assertSame($second, $this->sessionPid());
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAFormPostedFromAHiddenPatientsPageIsNotSaved(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;

            $this->openPatient($first);
            $firstTab = $this->client->executeScript('return activePatientTab().id;');
            $this->openPatient($second);

            $this->client->executeScript(
                <<<'JS'
                const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === 'pat' && t.owner() === arguments[0]);
                const doc = tab.window.document;
                const form = doc.createElement('form');
                form.method = 'post';
                form.action = webroot_url + '/interface/patient_file/summary/demographics.php';
                const token = doc.createElement('input');
                token.type = 'hidden';
                token.name = 'csrf_token_form';
                token.value = csrf_token_js;
                form.appendChild(token);
                doc.body.appendChild(form);
                form.submit();
                JS,
                [$firstTab]
            );
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'return findPatientTab(arguments[0]).notSaved();',
                [$firstTab]
            ) === true);
            $this->assertSame($second, $this->sessionPid(), 'The refused form post should not change the session patient');

            $this->client->executeScript('patientTabClicked(findPatientTab(arguments[0]));', [$firstTab]);
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript('const s = activePatientTab(); return !!s && s.pid() === arguments[0];', [$first]) === true);
            $this->assertStringContainsString(
                'Not saved',
                $this->toStringValue($this->client->executeScript('return activeChartFrame().document.body.innerText;')),
                "The first patient's page should say the form was not saved"
            );
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAPatientLinkInsideAPageAtTheMaxShowsTheLimitAndStepsBack(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second, $third] = $this->pids;

            $this->openPatient($first);
            $this->openPatient($second);

            // A page that links to another patient's dashboard, as about 20 core pages do.
            $this->client->executeScript(
                <<<'JS'
                const doc = activeChartFrame().document;
                const link = doc.createElement('a');
                link.href = webroot_url + '/interface/patient_file/summary/demographics.php?' + new URLSearchParams({set_pid: arguments[0], csrf_token_form: csrf_token_js});
                doc.body.appendChild(link);
                link.click();
                JS,
                [$third]
            );
            $this->client->wait(30)->until(
                fn(): bool => $this->client->executeScript('return !!document.querySelector("#patient-tab-limit.show");') === true
            );
            $this->waitForShownPatient($second);
            // The frame steps back to the dashboard it showed: the limit page, whose address is
            // also demographics.php, is gone.
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                <<<'JS'
                const frame = activeChartFrame();
                return !!frame && frame.document.readyState === 'complete' && !!frame.document.body
                    && !frame.document.body.hasAttribute('data-patient-tab-refusal')
                    && new URLSearchParams(frame.location.search).get('set_pid') !== String(arguments[0]);
                JS,
                [$third]
            ) === true);
            $this->assertSame([$first, $second], $this->openPids(), 'No patient should open over the max');
            $this->assertSame($second, $this->sessionPid(), 'The session patient should not change');
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testALinkBackToAnOpenPatientRestoresTheirEncounter(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;
            $encounter = $this->toInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(encounter), 0) + 1 AS encounter FROM form_encounter', 'encounter'));
            QueryUtils::sqlInsert('INSERT INTO form_encounter (pid, encounter, date) VALUES (?, ?, NOW())', [$first, $encounter]);

            // The first patient, on their encounter.
            $this->openPatient($first);
            $this->client->executeScript(
                'activeChartFrame().location.href = webroot_url + "/interface/patient_file/summary/demographics.php?" + new URLSearchParams({set_pid: arguments[0], set_encounterid: arguments[1], csrf_token_form: csrf_token_js});',
                [$first, $encounter]
            );
            $this->client->wait(30)->until(fn(): bool => $this->sessionValue('encounter') === $encounter);

            $this->openPatient($second);
            $this->assertSame(0, $this->sessionValue('encounter'), 'The second patient starts with no encounter');

            // A page of the second patient links back to the first (about 20 core pages do).
            $this->client->executeScript(
                'activeChartFrame().location.href = webroot_url + "/interface/patient_file/summary/demographics.php?" + new URLSearchParams({set_pid: arguments[0], csrf_token_form: csrf_token_js});',
                [$first]
            );
            $this->client->wait(30)->until(fn(): bool => $this->sessionPid() === $first);

            $this->assertSame($encounter, $this->sessionValue('encounter'), "The first patient's encounter should be back, so their open encounter pages still save");
            // The tab row and the patient bar follow the server to the first patient.
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const s = activePatientTab(); const p = app_view_model.application_data.patient(); return !!s && s.pid() === arguments[0] && !!p && p.pid() === arguments[0];',
                [$first]
            ) === true);
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAPageBuiltForAnotherPatientIsCoveredInThisPatientsFrame(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;
            $this->openPatient($first);
            $firstTab = $this->toStringValue($this->client->executeScript('return activePatientTab().id;'));
            $this->openPatient($second);
            $secondTab = $this->toStringValue($this->client->executeScript('return activePatientTab().id;'));

            $this->client->executeScript('patientTabClicked(findPatientTab(arguments[0]));', [$firstTab]);
            $this->client->wait(30)->until(fn(): bool => $this->sessionPid() === $first);

            // A page that loads in the first patient's frame just as the server moves on to the
            // second patient (here the server alone is switched, so the browser does not hold
            // the page load): the server builds it from the second patient's data, and stamps it so.
            $this->switchServerTo($secondTab);
            $frame = 'app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === "pat" && t.owner() === ' . json_encode($firstTab) . ').window';
            $this->client->executeScript($frame . '.location.href = webroot_url + "/interface/patient_file/summary/demographics_full.php";');
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const w = ' . $frame . '; return w.location.pathname.endsWith("/demographics_full.php") && w.document.readyState === "complete";'
            ) === true);
            $stamp = $this->toStringValue($this->client->executeScript('const m = ' . $frame . '.document.querySelector("meta[name=oe-patient-page]"); return m ? m.content : "";'));
            $this->assertStringStartsWith($secondTab . '.' . $second . '.', $stamp, 'The page is stamped with the patient it was built for');

            // The first patient's frame covers it: it holds the second patient's data.
            $cover = $frame . '.document.getElementById("oe-patient-page-cover")';
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript('return ' . $cover . ' !== null;') === true);
            $this->switchServerTo($firstTab);

            // Its frame's tag is the shown tab, but a save from it is still refused.
            $this->assertSame(409, $this->sessionKeyStatusFrom($frame), "A page built for the second patient must not save under the first");
            $this->assertSame($first, $this->sessionPid());

            // Reloading builds it for the first patient, uncovered.
            $this->client->executeScript($cover . '.querySelector("button").click();');
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const w = ' . $frame . '; const m = w.document.querySelector("meta[name=oe-patient-page]");'
                . ' return w.document.readyState === "complete" && m !== null && m.content.startsWith(arguments[0]);',
                [$firstTab . '.' . $first . '.']
            ) === true);
            $this->client->wait(5)->until(fn(): bool => $this->client->executeScript('return ' . $cover . ' === null;') === true);
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAHiddenPatientsPageWaitsToChangePagesUntilItsPatientIsShown(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;
            $this->openPatient($first);
            $firstTab = $this->toStringValue($this->client->executeScript('return activePatientTab().id;'));
            $this->openPatient($second);

            // A script in the first patient's hidden page goes to another page (a refresh, or
            // the next page after a save): it does not go while the second patient is shown.
            $frame = 'app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === "pat" && t.owner() === ' . json_encode($firstTab) . ').window';
            $this->client->executeScript($frame . '.location.href = webroot_url + "/interface/patient_file/summary/demographics_full.php";');
            $this->assertSame(1, $this->client->executeScript('return heldNavigations.size;'), 'The main window should hold the page load');
            $this->assertTrue($this->client->executeScript('return ' . $frame . '.location.pathname.endsWith("/demographics.php");'), 'The hidden page should stay as it is');
            $this->assertSame($second, $this->sessionPid());

            // Back on the first patient, it goes, and the page is built for the first patient.
            $this->client->executeScript('patientTabClicked(findPatientTab(arguments[0]));', [$firstTab]);
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const w = ' . $frame . '; const m = w.document.querySelector("meta[name=oe-patient-page]");'
                . ' return w.location.pathname.endsWith("/demographics_full.php") && w.document.readyState === "complete" && m !== null && m.content.startsWith(arguments[0]);',
                [$firstTab . '.' . $first . '.']
            ) === true);
            $this->assertSame($first, $this->sessionPid());
            $this->assertFalse($this->client->executeScript('return ' . $frame . '.document.getElementById("oe-patient-page-cover") !== null;'), 'A page built for its own patient is not covered');
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAFormThatSavesEveryPostedFieldStillSaves(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first] = $this->pids;
            $encounter = $this->insertEncounter($first);
            $this->client->executeScript('openPatientTab(arguments[0], arguments[1]);', [$first, $encounter]);
            $this->waitForShownPatient($first);

            // Dictation's save, like GAD-7's and others, hands formSubmit() the whole post, one
            // column per field: the fields request-tagging.js adds to a form post must not reach it.
            $this->client->executeScript('navigateTab(webroot_url + "/interface/forms/dictation/new.php", "enc"); activateTabByName("enc", true);');
            $frame = 'app_view_model.application_data.tabs.tabsList().find((t) => t.name() === "enc").window';
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const w = ' . $frame . '; return w.location.pathname.endsWith("/dictation/new.php") && w.document.readyState === "complete" && w.document.forms.my_form !== undefined;'
            ) === true);
            $this->client->executeScript(
                'const w = ' . $frame . '; const form = w.document.forms.my_form;'
                . ' form.elements.dictation.value = "Saved from a patient tab";'
                . ' form.querySelector("button[type=submit]").click();'
            );
            $this->client->wait(30)->until(fn(): bool => $this->dictationRows($first) > 0);
            $this->assertSame(1, $this->dictationRows($first));
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testTheMiscBillingFormSavesToItsOwnPatientAndEncounter(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;
            $firstEncounter = $this->insertEncounter($first);
            $secondEncounter = $this->insertEncounter($second);

            // Every patient switch goes through the tab row, so the server never changes
            // patient behind the page's back (the page would then follow it, at its own pace).
            // The billing report opens the form for the second patient's claim, and it is
            // left without saving.
            $this->openPatient($second);
            $form = $this->fetchText('/interface/forms/misc_billing_options/new.php', ['isBilling' => 1, 'pid' => $second, 'enc' => $secondEncounter]);
            $this->assertStringContainsString('save.php?id=0&amp;bill_pid=' . $second . '&amp;bill_encounter=' . $secondEncounter . "'", $form, "The form carries its claim's patient and encounter");

            // The user goes back to the first patient, on their encounter.
            $this->openPatient($first);
            $this->fetchStatus('/interface/patient_file/summary/demographics.php', ['set_pid' => $first, 'set_encounterid' => $firstEncounter]);
            $this->assertSame($first, $this->sessionPid());
            $this->assertSame($firstEncounter, $this->sessionValue('encounter'));

            // The first patient's own form saves to the first patient's encounter.
            $this->assertSame(200, $this->postStatus('/interface/forms/misc_billing_options/save.php', ['comments' => 'e2e first']));
            $this->assertSame([[$first, $firstEncounter]], $this->miscBillingRows('e2e first'), "A form left open from the billing report must not take the first patient's save");

            // The billing report's form saves to its claim, whichever patient is shown.
            $this->assertSame(200, $this->postStatus('/interface/forms/misc_billing_options/save.php?' . http_build_query(['bill_pid' => $second, 'bill_encounter' => $secondEncounter]), ['comments' => 'e2e second']));
            $this->assertSame([[$second, $secondEncounter]], $this->miscBillingRows('e2e second'));
            $this->assertSame($first, $this->sessionPid(), 'Saving the claim does not change the shown patient');

            // A claim pair that does not belong together is refused.
            $this->assertSame(403, $this->postStatus('/interface/forms/misc_billing_options/save.php?' . http_build_query(['bill_pid' => $first, 'bill_encounter' => $secondEncounter]), ['comments' => 'e2e mixed']));
            $this->assertSame([], $this->miscBillingRows('e2e mixed'));
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testTheBillingManagersInsuranceLinkOpensItsPatientWithoutClosingTheOneShown(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            [$first, $second] = $this->pids;
            $this->openPatient($first);

            // The Billing Manager's insurance link for a claim of the second patient.
            $this->client->executeScript('navigateTab(webroot_url + "/interface/billing/billing_report.php", "bil1", function () { activateTabByName("bil1", true); });');
            $frame = 'app_view_model.application_data.tabs.tabsList().find((t) => t.name() === "bil1").window';
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const w = ' . $frame . '; return !!w && w.location.pathname.endsWith("/billing_report.php") && w.document.readyState === "complete" && typeof w.toInsurance === "function";'
            ) === true);
            $this->client->executeScript('const w = ' . $frame . '; w.toInsurance("ins", String(arguments[0]), "", "Bea Tabsecond", 0, "", "", [], [], []);', [$second]);

            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                <<<'JS'
                const shown = activePatientTab();
                const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === 'pat' && !t.parked());
                return !!shown && shown.pid() === arguments[0] && !!tab && !!tab.window
                    && tab.window.location.pathname.endsWith('/insurance_edit.php') && tab.window.document.readyState === 'complete';
                JS,
                [$second]
            ) === true);
            $this->assertSame([$first, $second], $this->openPids(), 'The patient shown before stays open');
            $this->assertSame($second, $this->sessionPid());

            // Back and forth: the insurance page is still there, not replaced by a dashboard.
            $this->client->executeScript('patientTabClicked(findPatientTab(app_view_model.application_data.patientTabs()[0].id));');
            $this->waitForShownPatient($first);
            $this->client->executeScript('patientTabClicked(app_view_model.application_data.patientTabs().find((t) => t.pid() === arguments[0]));', [$second]);
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript(
                'const shown = activePatientTab(); return !!shown && shown.pid() === arguments[0] && !shown.patient.placeholder;',
                [$second]
            ) === true);
            $this->assertTrue($this->client->executeScript(
                <<<'JS'
                const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.homeName === 'pat' && !t.parked());
                return tab.window.location.pathname.endsWith('/insurance_edit.php');
                JS
            ), 'The insurance page stays after switching away and back');
        } finally {
            $this->tearDownSession();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testOnlyTheWindowClaimItselfGetsThroughFromAnotherWindow(): void
    {
        try {
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $this->client->wait(30)->until(fn(): bool => $this->client->executeScript('return window.oeWindowState === "active";') === true);

            // The claim's header and fields, from a window not in use, sent to another page.
            $this->assertSame(409, $this->claimStatus('/interface/main/finder/dynamic_finder.php'));
            // The claim itself: the other window takes over.
            $this->assertSame(200, $this->claimStatus('/library/ajax/set_pt.php'));
        } finally {
            $this->tearDownSession();
        }
    }

    /**
     * POST the window claim (window-lock.js) for another window to $path. Sent from a blank
     * frame, whose fetch request-tagging.js does not wrap, so it names only that window.
     */
    private function claimStatus(string $path): int
    {
        $status = $this->client->executeAsyncScript(
            <<<'JS_WRAP'
            const done = arguments[arguments.length - 1];
            const frame = document.createElement('iframe');
            document.body.appendChild(frame);
            // As window-lock.js sends it: the CSRF token in the address.
            const body = new URLSearchParams({mode: 'patient_tabs', action: 'claim_window', window: 'e2e-other-window'});
            frame.contentWindow.fetch(webroot_url + arguments[0] + '?' + new URLSearchParams({csrf_token_form: csrf_token_js}), {
                method: 'POST',
                headers: {'X-OpenEMR-Window': 'e2e-other-window', 'X-OpenEMR-Window-Claim': '1', 'X-Requested-With': 'XMLHttpRequest'},
                body: body,
            }).then((r) => { frame.remove(); done(r.status); }, (e) => done(String(e)));
            JS_WRAP,
            [$path]
        );
        return $this->toInt($status);
    }

    private function dictationRows(int $pid): int
    {
        return $this->toInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM form_dictation WHERE pid = ?', 'n', [$pid]));
    }

    private function insertEncounter(int $pid): int
    {
        $encounter = $this->toInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(encounter), 0) + 1 AS encounter FROM form_encounter', 'encounter'));
        QueryUtils::sqlInsert('INSERT INTO form_encounter (pid, encounter, date) VALUES (?, ?, NOW())', [$pid, $encounter]);
        return $encounter;
    }

    /**
     * The status of a GET from the main window (no patient tab), with the CSRF token a link carries.
     *
     * @param array<string, int|string> $query
     */
    private function fetchStatus(string $path, array $query): int
    {
        $status = $this->client->executeAsyncScript(
            <<<'JS_WRAP'
            const done = arguments[arguments.length - 1];
            const query = new URLSearchParams(arguments[1]);
            query.set('csrf_token_form', csrf_token_js);
            fetch(webroot_url + arguments[0] + '?' + query).then((r) => done(r.status), (e) => done(String(e)));
            JS_WRAP,
            [$path, $query]
        );
        return $this->toInt($status);
    }

    /**
     * The page a GET from the main window (no patient tab) returns, with the CSRF token a link carries.
     *
     * @param array<string, int|string> $query
     */
    private function fetchText(string $path, array $query): string
    {
        $text = $this->client->executeAsyncScript(
            <<<'JS_WRAP'
            const done = arguments[arguments.length - 1];
            const query = new URLSearchParams(arguments[1]);
            query.set('csrf_token_form', csrf_token_js);
            fetch(webroot_url + arguments[0] + '?' + query).then((r) => r.text()).then(done, (e) => done(String(e)));
            JS_WRAP,
            [$path, $query]
        );
        return $this->toStringValue($text);
    }

    /**
     * The status of a form post from the main window (no patient tab).
     *
     * @param array<string, int|string> $fields
     */
    private function postStatus(string $path, array $fields): int
    {
        $status = $this->client->executeAsyncScript(
            <<<'JS_WRAP'
            const done = arguments[arguments.length - 1];
            const body = new URLSearchParams(arguments[1]);
            body.set('csrf_token_form', csrf_token_js);
            fetch(webroot_url + arguments[0], {method: 'POST', body: body}).then((r) => done(r.status), (e) => done(String(e)));
            JS_WRAP,
            [$path, $fields]
        );
        return $this->toInt($status);
    }

    /**
     * @return list<array{int, int}> pid and encounter of each misc billing form with $comments
     */
    private function miscBillingRows(string $comments): array
    {
        $rows = QueryUtils::fetchRecords('SELECT pid, encounter FROM form_misc_billing_options WHERE comments = ? ORDER BY id', [$comments]);
        return array_map(fn(array $row): array => [$this->toInt($row['pid'] ?? null), $this->toInt($row['encounter'] ?? null)], $rows);
    }

    /**
     * A session value the rest of OpenEMR acts on: 'pid' or 'encounter' (0 when none).
     */
    private function sessionValue(string $key): int
    {
        $value = $this->client->executeAsyncScript(
            <<<'JS_WRAP'
            const done = arguments[arguments.length - 1];
            const body = new URLSearchParams({mode: 'session_key', key: arguments[0]});
            fetch(webroot_url + '/library/ajax/set_pt.php?csrf_token_form=' + encodeURIComponent(csrf_token_js), {method: 'POST', body: body})
                .then((r) => r.text())
                .then((text) => done(text === '' ? 0 : JSON.parse(text)), (e) => done(String(e)));
            JS_WRAP,
            [$key]
        );
        return $this->toInt($value);
    }

    /**
     * The status of a request that reads the session's pid, sent from the window $frameExpression names.
     */
    /**
     * Make $tab the active patient tab on the server only, as another request that lands
     * first would; the browser is not told.
     */
    private function switchServerTo(string $tab): void
    {
        $status = $this->client->executeAsyncScript(
            'const done = arguments[arguments.length - 1];'
            . ' patientTabsRequest("activate", {tab: arguments[0]}).then((a) => done(a.status), (e) => done(String(e)));',
            [$tab]
        );
        $this->assertSame(200, $this->toInt($status), 'The server should switch patient tabs');
    }

    private function sessionKeyStatusFrom(string $frameExpression): int
    {
        $status = $this->client->executeAsyncScript(
            'const done = arguments[arguments.length - 1]; const win = ' . $frameExpression . ';'
            . ' const body = new URLSearchParams({mode: "session_key", key: "pid", csrf_token_form: csrf_token_js});'
            . ' win.fetch(webroot_url + "/library/ajax/set_pt.php?csrf_token_form=" + encodeURIComponent(csrf_token_js), {method: "POST", body: body})'
            . '.then((r) => done(r.status), (e) => done(String(e)));'
        );
        return $this->toInt($status);
    }

    private function toStringValue(mixed $value): string
    {
        if (!is_string($value)) {
            $this->fail('Expected a string, got ' . get_debug_type($value));
        }
        return $value;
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
     * The session's pid: what the rest of OpenEMR acts on, not the tab list.
     */
    private function sessionPid(): ?int
    {
        $pid = $this->sessionValue('pid');
        return $pid === 0 ? null : $pid;
    }

    private function insertFixtureData(): void
    {
        $this->cleanUpFixtureData();

        // Multiple Patient Tabs is off by default (UI/UX Enhancements).
        foreach (['gbl_multi_patient_tabs' => '1', 'gbl_pt_max_open' => (string) self::MAX_OPEN] as $name => $setting) {
            $value = QueryUtils::fetchSingleValue('SELECT gl_value FROM globals WHERE gl_name = ? AND gl_index = 0', 'gl_value', [$name]);
            $this->savedGlobals[$name] = is_string($value) ? $value : null;
            QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', [$name, $setting]);
        }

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
                try {
                    $this->waitForPageLoadsToFinish();
                } finally {
                    $this->client->quit();
                }
            }
        } finally {
            $this->cleanUpFixtureData();
        }
    }

    /**
     * Wait until the main window and every frame in it have finished loading, with no jQuery
     * request pending, and stay that way for a moment: a dashboard starts loading its cards
     * just after its page has loaded, and a frame refused at the max steps back and loads
     * again. A dashboard still loading its cards when the fixture patients are deleted finds
     * no patient (the clinical reminders card then fails on an empty birth date). Gives up
     * after 30 seconds and cleans up anyway.
     */
    private function waitForPageLoadsToFinish(): void
    {
        $settledSince = null;
        try {
            $this->client->switchTo()->defaultContent();
            $this->client->wait(30, 250)->until(function () use (&$settledSince): bool {
                $settled = $this->client->executeScript(
                    <<<'JS'
                    function settled(win) {
                        if (win.document.readyState !== 'complete' || (win.jQuery && win.jQuery.active > 0)) {
                            return false;
                        }
                        for (let i = 0; i < win.frames.length; i++) {
                            if (!settled(win.frames[i])) {
                                return false;
                            }
                        }
                        return true;
                    }
                    return settled(window);
                    JS
                ) === true;
                if (!$settled) {
                    $settledSince = null;
                    return false;
                }
                $settledSince ??= microtime(true);
                return microtime(true) - $settledSince >= 1.5;
            });
        } catch (TimeoutException) {
            // Clean up anyway; a test that left pages loading has already said what failed.
        }
    }

    private function cleanUpFixtureData(): void
    {
        foreach ($this->savedGlobals as $name => $saved) {
            if ($saved === null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM globals WHERE gl_name = ? AND gl_index = 0', [$name]);
            } else {
                QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', [$name, $saved]);
            }
        }
        $this->savedGlobals = [];
        QueryUtils::sqlStatementThrowException('DELETE FROM form_misc_billing_options WHERE pid IN (SELECT pid FROM patient_data WHERE pubpid = ?)', [self::FIXTURE_MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_dictation WHERE pid IN (SELECT pid FROM patient_data WHERE pubpid = ?)', [self::FIXTURE_MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid IN (SELECT pid FROM patient_data WHERE pubpid = ?)', [self::FIXTURE_MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid IN (SELECT pid FROM patient_data WHERE pubpid = ?)', [self::FIXTURE_MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pubpid = ?', [self::FIXTURE_MARKER]);
    }

    private function toInt(mixed $value): int
    {
        if (!is_numeric($value)) {
            $this->fail('Expected a number, got ' . get_debug_type($value) . (is_string($value) ? ': ' . $value : ''));
        }
        return (int) $value;
    }
}
