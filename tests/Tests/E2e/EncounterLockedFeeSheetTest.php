<?php

/**
 * E2e test: an e-signed, locked encounter keeps its billing forms.
 *
 * With "Lock e-signed encounters and their forms" on, signing the whole
 * encounter hides the encounter form menu, and the main menu refuses its
 * encounter items ("This encounter is locked"), so no new forms can be added.
 * The fee sheet and Misc Billing Options went with both, although coding and
 * claim details often follow the provider's signature. The encounter's form
 * menu now offers those two and nothing else, the main menu's Fees > Fee Sheet
 * opens the fee sheet, and an existing Misc Billing Options form stays
 * editable unless it was signed and locked on its own.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use OpenEMR\Tests\E2e\Xpaths\XpathsConstants;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\PantherTestCase;

class EncounterLockedFeeSheetTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    /**
     * Marks the fixture rows (patient pubpid, encounter reason), so cleanup
     * removes only what this test created.
     */
    private const FIXTURE_MARKER = 'e2e-test-esign-lock-fee-sheet';
    private const LOCK_GLOBALS = ['esign_all', 'lock_esign_all', 'esign_individual', 'lock_esign_individual'];

    /** @var array<string, string|null> */
    private array $savedGlobals = [];
    private int $pid = 0;
    private int $lockedEncounter = 0;
    private int $unlockedEncounter = 0;
    private string $csrfToken = '';

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testLockedEncounterMenuOffersOnlyTheBillingForms(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::USERNAME, LoginTestData::PASSWORD);
            $this->csrfToken = $this->shellCsrfToken();
            $this->client->request('GET', $this->dashboardUrl($this->pid));

            $this->assertEqualsCanonicalizing(
                ['fee_sheet', 'misc_billing_options'],
                $this->encounterMenuForms($this->lockedEncounter),
                'A locked encounter should offer the fee sheet and Misc Billing Options and no other form'
            );

            $unlocked = $this->encounterMenuForms($this->unlockedEncounter);
            $this->assertContains('fee_sheet', $unlocked);
            $this->assertContains('misc_billing_options', $unlocked);
            $this->assertGreaterThan(1, count($unlocked), 'An unlocked encounter should still offer every form');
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

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testMainMenuOpensTheFeeSheetOnALockedEncounter(): void
    {
        try {
            $this->insertFixtureData();
            $this->base();
            $this->login(LoginTestData::USERNAME, LoginTestData::PASSWORD);

            // Select the patient and the locked encounter in the app shell, as
            // opening them from the dashboard does, so the main menu's
            // encounter items are enabled.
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
            $this->client->executeScript('setEncounter(arguments[0]); goToEncounter(arguments[0]);', [$this->lockedEncounter]);
            $this->client->waitFor(XpathsConstants::ENCOUNTER_IFRAME);

            // The menu refuses with alert(); record alerts instead of showing them.
            $this->client->executeScript('window.e2eAlerts = []; window.alert = function (message) { window.e2eAlerts.push(String(message)); };');
            $this->goToMainMenuLink('Fees||Fee Sheet');
            $this->assertSame(
                [],
                $this->client->executeScript('return window.e2eAlerts;'),
                'Fees > Fee Sheet should open on a locked encounter without the "locked" alert'
            );

            $this->client->switchTo()->defaultContent();
            $this->client->switchTo()->frame($this->client->findElement(WebDriverBy::xpath(XpathsConstants::ENCOUNTER_IFRAME)));
            $this->client->waitFor('//iframe[contains(@src, "formname=fee_sheet")]', 30);
            // Wait for the fee sheet page to finish loading, not just for its
            // iframe. Ending the test while the iframe's request is still in
            // flight lets the cleanup below delete the patient and encounters
            // under it, and that request then dies on the missing rows. The
            // form alone is not enough: PHP can stream it out before the rest
            // of the page has run, so wait for readyState as well.
            $this->client->switchTo()->frame($this->client->findElement(WebDriverBy::xpath('//iframe[contains(@src, "formname=fee_sheet")]')));
            $this->client->waitFor('//form[@id="fee_sheet_form"]', 30);
            $this->client->wait(30)->until(
                fn(): bool => $this->client->executeScript('return document.readyState;') === 'complete',
                'The fee sheet page did not finish loading'
            );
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

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testLockedEncounterKeepsMiscBillingOptionsEditable(): void
    {
        try {
            $this->insertFixtureData();
            $miscBilling = $this->insertEncounterForm($this->lockedEncounter, 'misc_billing_options', 'Misc Billing Options');
            $soap = $this->insertEncounterForm($this->lockedEncounter, 'soap', 'SOAP');
            // A second locked encounter whose Misc Billing Options form is also
            // signed and locked on its own.
            $signedEncounter = $this->insertEncounter(true);
            $signedMiscBilling = $this->insertEncounterForm($signedEncounter, 'misc_billing_options', 'Misc Billing Options');
            $this->insertLockingSignature('forms', $signedMiscBilling);

            $this->base();
            $this->login(LoginTestData::USERNAME, LoginTestData::PASSWORD);
            $this->csrfToken = $this->shellCsrfToken();
            $this->client->request('GET', $this->dashboardUrl($this->pid));

            $this->openFormsList($this->lockedEncounter);
            $this->assertSame('edit', $this->formButtonState('misc_billing_options', $miscBilling), 'Misc Billing Options locked only by the encounter should stay editable');
            $this->assertSame('locked', $this->formButtonState('soap', $soap), 'A clinical form on a locked encounter should stay locked');
            $this->assertContains('misc_billing_options', $this->encounterMenuForms($this->lockedEncounter));

            // The menu opens the encounter's existing Misc Billing Options form,
            // so it must not offer one that is locked on its own.
            $this->openFormsList($signedEncounter);
            $this->assertSame('locked', $this->formButtonState('misc_billing_options', $signedMiscBilling), 'Misc Billing Options signed and locked on its own should stay locked');
            $this->assertSame(['fee_sheet'], $this->encounterMenuForms($signedEncounter), 'The menu should not open a Misc Billing Options form locked on its own');

            // Reviewing another encounter keeps the session encounter, whose
            // Misc Billing Options form the menu would open, so it's left out.
            $this->client->request('GET', $this->encounterTopUrl($this->lockedEncounter));
            $this->client->request('GET', '/interface/patient_file/encounter/forms.php?' . QueryString::build(['review_id' => $this->unlockedEncounter]));
            $this->client->waitFor('#navbarEncounterTitle');
            $reviewed = $this->menuForms();
            $this->assertNotContains('misc_billing_options', $reviewed, "Reviewing another encounter should not offer the session encounter's Misc Billing Options");
            $this->assertContains('fee_sheet', $reviewed);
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
     * URL that opens $encounter. Switching encounters needs the CSRF token
     * read from the app shell after login.
     */
    private function encounterTopUrl(int $encounter): string
    {
        return '/interface/patient_file/encounter/encounter_top.php?' . http_build_query([
            'set_encounter' => $encounter,
            'csrf_token_form' => $this->csrfToken,
        ]);
    }

    private function openFormsList(int $encounter): void
    {
        $this->client->request('GET', $this->encounterTopUrl($encounter));
        $this->client->request('GET', '/interface/patient_file/encounter/forms.php');
        $this->client->waitFor('#partable');
    }

    /**
     * Whether a form in the encounter's forms list shows its Edit button or
     * the Locked label.
     */
    private function formButtonState(string $formdir, int $formsId): string
    {
        $state = $this->client->executeScript(
            'var b = document.getElementById("form-edit-button-" + arguments[0] + "-" + arguments[1]);'
            . ' return b ? (b.classList.contains("form-edit-button-locked") ? "locked" : "edit") : "none";',
            [$formdir, $formsId]
        );
        $this->assertIsString($state);
        return $state;
    }

    /**
     * Adds a form to an encounter: its own table row and the forms row.
     *
     * @return int the forms row id
     */
    private function insertEncounterForm(int $encounter, string $formdir, string $formName): int
    {
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO form_' . $formdir . ' (date, pid, user, groupname, authorized, activity) VALUES (NOW(), ?, ?, ?, 1, 1)',
            [$this->pid, 'admin', 'Default']
        );
        return QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) VALUES (NOW(), ?, ?, ?, ?, ?, ?, 1, 0, ?)',
            [$encounter, $formName, $formId, $this->pid, 'admin', 'Default', $formdir]
        );
    }

    /**
     * The formname of every form link in an encounter's form menu.
     *
     * @return list<string>
     */
    private function encounterMenuForms(int $encounter): array
    {
        $this->client->request('GET', $this->encounterTopUrl($encounter));
        $this->client->request('GET', '/interface/patient_file/encounter/forms.php');
        $this->client->waitFor('#navbarEncounterTitle');
        return $this->menuForms();
    }

    /**
     * The formname of every form link in the form menu on the current page.
     *
     * @return list<string>
     */
    private function menuForms(): array
    {
        $forms = $this->client->executeScript(<<<'JS'
            var forms = [];
            document.querySelectorAll('.dropdown-menu .dropdown-item').forEach(function (item) {
                var match = (item.getAttribute('onclick') || '').match(/load_form\.php\?formname=([A-Za-z0-9_]+)/);
                if (match) {
                    forms.push(match[1]);
                }
            });
            return forms;
        JS);
        $this->assertIsArray($forms);

        $names = [];
        foreach ($forms as $form) {
            $this->assertIsString($form);
            $names[] = $form;
        }
        return $names;
    }

    private function insertFixtureData(): void
    {
        $this->cleanUpFixtureData();

        foreach (self::LOCK_GLOBALS as $name) {
            $value = QueryUtils::fetchSingleValue('SELECT gl_value FROM globals WHERE gl_name = ? AND gl_index = 0', 'gl_value', [$name]);
            $this->savedGlobals[$name] = is_string($value) ? $value : null;
            QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', [$name, '1']);
        }

        $this->pid = $this->toInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS pid FROM patient_data', 'pid'));
        QueryUtils::sqlInsert(
            'INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, date) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$this->pid, self::FIXTURE_MARKER, 'Esign', 'Locktest', '1970-01-01', 'Female']
        );
        $this->lockedEncounter = $this->insertEncounter(true);
        $this->unlockedEncounter = $this->insertEncounter(false);
    }

    private function insertEncounter(bool $locked): int
    {
        $encounter = $this->toInt(QueryUtils::generateId());
        QueryUtils::sqlInsert(
            'INSERT INTO form_encounter (date, reason, pid, encounter, provider_id) VALUES (NOW(), ?, ?, ?, 1)',
            [self::FIXTURE_MARKER, $this->pid, $encounter]
        );
        if ($locked) {
            $this->insertLockingSignature('form_encounter', $encounter);
        }
        return $encounter;
    }

    /**
     * A signature with its lock, as signing the whole encounter (form_encounter)
     * or a single form (forms) writes it.
     */
    private function insertLockingSignature(string $table, int $id): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO esign_signatures (tid, `table`, uid, datetime, is_lock, hash, signature_hash) VALUES (?, ?, 1, NOW(), 1, ?, ?)',
            [$id, $table, 'e2e', 'e2e']
        );
    }

    private function cleanUpFixtureData(): void
    {
        foreach ($this->savedGlobals as $name => $value) {
            if ($value === null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM globals WHERE gl_name = ? AND gl_index = 0', [$name]);
            } else {
                QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', [$name, $value]);
            }
        }
        $this->savedGlobals = [];

        QueryUtils::sqlStatementThrowException(
            'DELETE FROM esign_signatures WHERE `table` = ? AND tid IN (SELECT encounter FROM form_encounter WHERE reason = ?)',
            ['form_encounter', self::FIXTURE_MARKER]
        );
        $fixturePid = 'SELECT pid FROM patient_data WHERE pubpid = ?';
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM esign_signatures WHERE `table` = ? AND tid IN (SELECT id FROM forms WHERE pid IN (' . $fixturePid . '))',
            ['forms', self::FIXTURE_MARKER]
        );
        foreach (['form_misc_billing_options', 'form_soap', 'forms'] as $table) {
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
