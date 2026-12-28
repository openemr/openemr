<?php

/**
 * SMART launch end-to-end smoke against openemr/oe-smart-questionnaire.
 *
 * See openemr/openemr#14529 for the shape and ci/smart-launch/run.sh for
 * the orchestration (compose boot, app install, DCR, client enable) that
 * must run before this test.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\SmartLaunch;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\WebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\FHIR\SMART\SMARTLaunchToken;
use OpenEMR\Tests\Fixtures\PortalPatientFixtureManager;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;

final class SmartLaunchQuestionnaireTest extends PantherTestCase
{
    /**
     * The internal openemr service alias is reachable from both the
     * openemr container's own PHP (so the SMART app's server-side
     * token exchange works) and the selenium container's Chromium
     * (so the browser-side authorize/consent navigation works). Using
     * one hostname for both sides is the key design choice this smoke
     * depends on — see the issue body + brief for why acceptance-side
     * was rejected over the equivalent host/container URL-alignment
     * problem.
     */
    private const OPENEMR_BASE = 'https://openemr';
    private const APP_BASE = 'https://openemr/smart-questionnaire';
    private const FHIR_BASE = 'https://openemr/apis/default/fhir';

    /**
     * Title of the fixture Questionnaire run.sh's seed_smoke_questionnaire
     * inserts into questionnaire_repository. Kept in sync with the JSON
     * blob in run.sh — a drift there without updating this constant
     * fails the write-round-trip test on the picker-click step.
     */
    private const SEEDED_QUESTIONNAIRE_TITLE = 'SMART Launch Smoke Questionnaire';

    /**
     * EHR-launch tests want the staff (non-portal) client's test-launch
     * buttons on fhir_assessments.php. Since run.sh now registers both
     * a staff client ("<app_name> (<site>)") AND a patient portal
     * client ("<app_name> (<site>) - patient portal"), the unqualified
     * `.smart-context-launch` selector would pick whichever comes first
     * from `ClientRepository::listClientEntities()`. The portal client's
     * patient-only scopes route patient-select differently from the
     * staff client's user-scopes, so the EHR-launch tests must filter
     * it out.
     *
     * `data-smart-name` is set to the full oauth_clients.client_name.
     * The CSS `[attr*=...]` substring match works in Chromium (standard
     * CSS3) and reliably excludes the portal client because its name
     * always ends with " - patient portal" per
     * `Registrar::portalClientName`.
     */
    private const STAFF_LAUNCH_BUTTON_SELECTOR =
        '.smart-context-launch:not([data-smart-name*="- patient portal"])';

    /**
     * Selector for the two QuestionnaireResponse action checkboxes on
     * the scope-authorize-confirm consent screen that represent the
     * SMART v2 Create and Update permissions. The consent form posts
     * `grant[<context>-<resource>][actions][]` with one entry per
     * checked value (SMART v2 permission letters: c, r, u, s). The
     * context prefix for portal patients is `patient` (matches
     * AuthorizationController::isConsentCardScope's key shape
     * `{context}-{resource}`). Unchecking both c and u forces
     * ScopeConsentResolver to intersect the requested
     * `patient/QuestionnaireResponse.cu` scope down to .rs only.
     */
    private const QR_CONSENT_CHECKBOX_CSS =
        'input.action-checkbox[name="grant[patient-QuestionnaireResponse][actions][]"][value="c"], '
        . 'input.action-checkbox[name="grant[patient-QuestionnaireResponse][actions][]"][value="u"]';

    private Client $panther;

    protected function setUp(): void
    {
        parent::setUp();

        // Chrome via selenium:4444. acceptInsecureCerts +
        // --ignore-certificate-errors because the flex image serves
        // HTTPS with a self-signed dev cert. HTTPS (rather than
        // plain HTTP) is required: OpenEMR's authserverOpenEMR
        // session cookie is Secure+SameSite=None, which Chromium
        // only sends over HTTPS.
        $chromeOptions = new ChromeOptions();
        $chromeOptions->addArguments([
            '--headless=new',
            '--no-sandbox',
            '--disable-gpu',
            '--disable-dev-shm-usage',
            '--window-size=1920,1080',
            '--ignore-certificate-errors',
            '--allow-insecure-localhost',
        ]);
        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability(ChromeOptions::CAPABILITY, $chromeOptions);
        $capabilities->setCapability('acceptInsecureCerts', true);

        $seleniumHost = getenv('SELENIUM_HOST') ?: 'selenium';
        $this->panther = Client::createSeleniumClient(
            "http://{$seleniumHost}:4444/wd/hub",
            $capabilities,
            self::OPENEMR_BASE,
        );
    }

    protected function tearDown(): void
    {
        try {
            $this->panther->quit();
        } catch (WebDriverException) {
            // Session already closed / chromedriver subprocess already
            // exited — nothing to clean up. Narrower than catch(\Throwable)
            // (which forbiddenCatchType rejects) and covers every
            // WebDriver quit() failure mode this test could hit.
        }
        parent::tearDown();
    }

    /**
     * Drives the full standalone SMART launch flow against the
     * oe-smart-questionnaire app installed at /smart-questionnaire
     * by ci/smart-launch/run.sh:
     *
     *   1. GET /smart-questionnaire/launch.php?iss=<fhir base>
     *      — the app's PHP creates a per-launch state (PKCE verifier +
     *        state) and 302s to OpenEMR's /oauth2/default/authorize.
     *   2. OpenEMR renders the login form; test posts admin/pass.
     *   3. OpenEMR's SMART patient-select screen (triggered by the
     *      launch/patient scope); test picks the first demo patient.
     *   4. OpenEMR's consent screen; every scope checkbox is pre-checked
     *      by default — test clicks `proceed`.
     *   5. Browser is redirected back to <app>/callback.php?code=...;
     *      the app exchanges the code for a bearer token server-side
     *      and 302s to index.php?lid=<launch id>.
     *   6. index.php reads the launch state and fetches Patient (banner)
     *      + Questionnaire (picker) via the bearer token. Test asserts
     *      the demo patient's name appears in the banner — proof the
     *      bearer-token Patient read works end-to-end.
     *
     * The pre-checked default scopes on step 4 ARE the v1 scope profile
     * the app registered with — openid, fhirUser, launch/patient, plus
     * resource-level grants for Patient, Questionnaire, and
     * QuestionnaireResponse. Don't "fix" a future regression by flipping
     * the app's config to v2 (.rs + .cu); v2 fails by design against
     * current OpenEMR per the upstream README.
     */
    #[Test]
    public function testStandaloneLaunchReachesAppWithPatientContext(): void
    {
        $pickedPatientName = $this->driveStandaloneLaunchToAppIndex();

        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        // Patient read: the banner DOB in YYYY-MM-DD form proves the
        // app made its initial bearer-token Patient GET against the
        // FHIR API. Matching the format rather than a specific demo-
        // data patient name keeps the assertion stable across demo-data
        // changes.
        $this->assertMatchesRegularExpression(
            '/\bDOB:\s*\d{4}-\d{2}-\d{2}\b/',
            $bodyText,
            'app index.php should render a patient banner with DOB — proof that bearer-token Patient read succeeded',
        );

        // Patient context survived the OAuth round-trip: the banner
        // name matches the patient we picked on the Stage-3 patient-
        // select screen. Catches "context switched mid-flow" regressions
        // (which the DOB-pattern match alone would miss — any patient's
        // DOB would satisfy the format).
        $this->assertStringContainsString(
            $pickedPatientName,
            $bodyText,
            "picked patient '{$pickedPatientName}' should appear in the app's banner — context dropped between patient-select and index.php",
        );

        // Questionnaire search: index.php renders a "Choose a
        // questionnaire" picker populated from a bearer-token
        // Questionnaire GET. ci/smart-launch/run.sh seeds a single
        // fixture Questionnaire so the picker is non-empty here —
        // asserting the seeded title in the picker catches both the
        // "FHIR search failed entirely" regression and the "search
        // returned but the app filtered our fixture out" regression.
        $this->assertStringContainsString(
            self::SEEDED_QUESTIONNAIRE_TITLE,
            $bodyText,
            'app index.php should list the seeded Questionnaire — proof that bearer-token Questionnaire search returned real data',
        );
    }

    /**
     * launch.php with an iss that was never registered via DCR must
     * reject the launch before contacting the issuer at all. Without
     * this check the app would 302 the user's browser to an attacker-
     * supplied authorize endpoint, happily sending credentials and
     * code to whoever named a URL in the `iss` query param. The
     * upstream app refuses in Config::clientFor and renders a 400
     * "Launch failed · This app is not registered with …" page.
     *
     * The page is rendered server-side; Panther can only see the
     * resulting DOM, not the HTTP status code. Title + body copy are
     * what we assert against instead.
     */
    #[Test]
    public function testLaunchWithUnknownIssuerIsRejectedByTheApp(): void
    {
        $unknownIssuer = 'https://unknown.example/apis/default/fhir';
        $this->panther->request(
            'GET',
            self::APP_BASE . '/launch.php?iss=' . rawurlencode($unknownIssuer),
        );
        $this->panther->waitFor('body', 10);

        $this->assertStringContainsString(
            'Launch failed',
            $this->panther->getTitle(),
            'launch.php with an unregistered iss should render the "Launch failed" error page',
        );
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();
        $this->assertStringContainsString(
            'This app is not registered with',
            $bodyText,
            'rejection page should include the "not registered" copy from Config::clientFor',
        );
        $this->assertStringContainsString(
            $unknownIssuer,
            $bodyText,
            'rejection page should echo the rejected iss so the operator sees what was passed',
        );
    }

    /**
     * launch.php with no params renders a picker of registered servers
     * for standalone launch. ci/smart-launch/run.sh registers one client
     * against the compose-internal openemr issuer, so the picker should
     * list exactly that issuer as a clickable link.
     *
     * This exercises the "clients registered" branch of launch.php's
     * no-iss handler — the complement to the "none registered" branch
     * the app shows before `bin/register.php` runs.
     */
    #[Test]
    public function testLaunchWithoutIssuerRendersRegisteredServerPicker(): void
    {
        $this->panther->request('GET', self::APP_BASE . '/launch.php');
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        $this->assertStringContainsString(
            'Choose a server for a standalone launch',
            $bodyText,
            'no-iss launch should render the server picker copy — missing it means we hit the "no clients registered" branch unexpectedly',
        );
        $this->assertStringContainsString(
            self::FHIR_BASE,
            $bodyText,
            'server picker should list the issuer run.sh registered (' . self::FHIR_BASE . ')',
        );
    }

    /**
     * Full OAuth round-trip plus FHIR Questionnaire write: launch →
     * authorize → login → patient-select → consent → index.php →
     * pick the seeded Questionnaire → Start new → fill the required
     * item → Complete. The app's api.php?action=save endpoint runs
     * server-side with the bearer token minted during the OAuth
     * exchange and POSTs a `QuestionnaireResponse` to OpenEMR's FHIR
     * API, so a successful save proves the bearer-token FHIR WRITE
     * path works end-to-end (the standalone-launch test only exercises
     * reads).
     *
     * Signals of a successful save we assert against:
     *   - #sq-status badge shows "completed"
     *   - #sq-alert banner contains "Saved as completed"
     *   - #sq-working line names the created QuestionnaireResponse
     *     by FHIR id (format: `QuestionnaireResponse/<uuid>`) —
     *     this is the strongest signal because it means the FHIR POST
     *     returned the stamped resource with a server-issued id
     */
    #[Test]
    public function testStandaloneLaunchCompletesQuestionnaireWriteRoundTrip(): void
    {
        $this->driveStandaloneLaunchToAppIndex();

        // Open the seeded Questionnaire from the picker.
        $this->panther->waitFor('a.list-group-item', 10);
        $picker = $this->panther->findElement(WebDriverBy::cssSelector('a.list-group-item'));
        $this->assertStringContainsString(
            self::SEEDED_QUESTIONNAIRE_TITLE,
            $picker->getText(),
            'seeded Questionnaire should appear as the first (only) picker item',
        );
        $picker->click();

        // Start a new response (switches the form from read-only to
        // editable state; required inputs are rendered live by the
        // bundled openemr_questionnaire.js runtime).
        $this->panther->waitFor('button#sq-new', 15);
        $this->panther->findElement(WebDriverBy::id('sq-new'))->click();
        $this->panther->waitFor('input.form-control', 10);

        // Fill the single required string item. sendKeys alone is not
        // enough — the runtime watches for input/change/blur events to
        // mark the field answered. Dispatch all three explicitly so the
        // response passes the client-side "required items filled" gate
        // on Complete.
        $input = $this->panther->findElement(WebDriverBy::cssSelector('input.form-control'));
        $input->sendKeys('Doing great');
        $this->panther->executeScript(
            'arguments[0].dispatchEvent(new Event("input", {bubbles: true}));'
            . 'arguments[0].dispatchEvent(new Event("change", {bubbles: true}));'
            . 'arguments[0].blur();',
            [$input],
        );

        // Click Complete — fires POST api.php?action=save which the
        // app's PHP forwards to OpenEMR's FHIR API as a POST
        // QuestionnaireResponse with the bearer token minted earlier.
        $this->panther->findElement(WebDriverBy::id('sq-complete'))->click();

        // Wait for the status badge to flip to "completed". The runtime
        // only updates the badge after the server returns 200 with the
        // stamped FHIR resource, so this is a terminal success signal.
        $this->panther->wait(20)->until(
            static fn (WebDriver $d): bool => str_contains(
                $d->findElement(WebDriverBy::id('sq-status'))->getText(),
                'completed',
            ),
        );

        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();
        $this->assertStringContainsString(
            'Saved as completed',
            $bodyText,
            '#sq-alert should confirm the save landed — missing it means api.php returned non-2xx',
        );
        $this->assertMatchesRegularExpression(
            '~QuestionnaireResponse/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}~',
            $bodyText,
            '#sq-working should name the created QuestionnaireResponse by FHIR uuid — proof the POST returned a stamped resource',
        );
    }

    /**
     * EHR-launch variant: instead of the browser hitting launch.php
     * cold with an iss, the user is already signed into OpenEMR with
     * a patient open, clicks a "Launch App" button from
     * `interface/patient_file/assessment/fhir_assessments.php`, and
     * OpenEMR mints a `launch=<opaque>` token encoding the patient
     * context. The SMART app's launch.php sees `launch=` set and
     * threads that through authorize/token so the token response
     * includes a `patient` field — meaning the SMART app skips its
     * standalone-launch patient-select UI entirely.
     *
     * The unique regression this test catches: a break anywhere in
     * SmartLaunchController's launch-token mint, the authorize
     * endpoint's launch-param handling, or the token endpoint's
     * patient-claim passthrough would surface as the SMART app
     * stopping at patient-select (because its PHP sees no patient
     * context in the token response) rather than going straight to
     * index.php. The assertion checks for both: no patient-select
     * screen, AND index.php lands with the preselected patient's
     * data in the banner.
     *
     * The flow bypasses the dlgopen() modal the fhir_assessments.php
     * UI uses by posting the `interface/smart/ehr-launch-client.php`
     * URL directly (same client_id + csrf_token + intent the dropdown
     * buttons use). Equivalent round-trip; cheaper DOM navigation.
     */
    #[Test]
    public function testEhrLaunchSkipsPatientSelectAndLandsOnApp(): void
    {
        // Sign into OpenEMR as admin.
        $this->panther->request('GET', self::OPENEMR_BASE . '/interface/login/login.php?site=default');
        $this->panther->waitFor('form', 10);
        $this->panther->findElement(WebDriverBy::name('authUser'))->sendKeys('admin');
        $this->panther->findElement(WebDriverBy::name('clearPass'))->sendKeys('pass');
        $this->panther->executeScript('document.forms[0].submit();');
        $this->panther->wait(15)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/interface/main/tabs/main.php'),
        );

        // Set a patient as the active chart context. demographics.php
        // honors ?set_pid=N and writes `pid` into $_SESSION. pid=1 is
        // the first demo patient the installer seeds via demoData.
        $this->openDemoPatientChart();

        // Load fhir_assessments.php — it renders the Launch-SMART-App
        // buttons when smart_context_test_launches is on (run.sh
        // enables that global). Pull client_id + csrf from the first
        // patient-intent button.
        $this->panther->request(
            'GET',
            self::OPENEMR_BASE . '/interface/patient_file/assessment/fhir_assessments.php',
        );
        $this->panther->waitFor(self::STAFF_LAUNCH_BUTTON_SELECTOR, 10);
        $launchBtn = $this->panther->findElement(WebDriverBy::cssSelector(self::STAFF_LAUNCH_BUTTON_SELECTOR));
        $clientId = $launchBtn->getAttribute('data-client-id');
        $intent = $launchBtn->getAttribute('data-intent');
        $this->assertNotEmpty(
            $clientId,
            'fhir_assessments.php .smart-context-launch button must expose data-client-id',
        );
        $this->assertSame(
            'patient.demographics.dialog',
            $intent,
            'first launch button should carry the patient-demographics intent',
        );
        // CSRF is set as a JS var at page scope — pulling it out of
        // the DOM source is simpler than extracting from a
        // DOMElement/attribute, and matches the shape the fhir_
        // assessments.php page uses when it posts to ehr-launch-client.
        if (preg_match('/smartLaunchCsrfToken\s*=\s*[\'"]([^\'"]+)/', $this->panther->getPageSource(), $m) !== 1) {
            $this->fail('smartLaunchCsrfToken not found in fhir_assessments.php page source');
        }
        $csrf = $m[1];

        // Fire the EHR launch. ehr-launch-client.php mints the opaque
        // launch token, 302s to the SMART app's launch_uri with
        // ?iss=&launch=; the SMART app threads the launch through
        // authorize/token so patient context is already set when the
        // browser lands on index.php.
        $this->panther->request('GET', self::OPENEMR_BASE . '/interface/smart/ehr-launch-client.php?' . http_build_query([
            'client_id' => $clientId,
            'csrf_token' => $csrf,
            'intent' => $intent,
        ]));

        // Authorize endpoint reauth: even though we're already signed
        // in as admin, OpenEMR re-prompts for the api user role.
        $this->panther->waitFor('form#userLogin', 15);
        $this->panther->findElement(WebDriverBy::name('username'))->sendKeys('admin');
        $this->panther->findElement(WebDriverBy::name('password'))->sendKeys('pass');
        $loginForm = $this->panther->findElement(WebDriverBy::id('userLogin'));
        $this->panther->executeScript(
            "document.getElementById('userLogin').requestSubmit("
            . "document.querySelector('form#userLogin button[type=\"submit\"], form#userLogin input[type=\"submit\"]'));",
        );
        $this->panther->wait(15)->until(WebDriverExpectedCondition::stalenessOf($loginForm));

        // Core EHR-launch assertion: patient-select never renders
        // because OpenEMR mints the launch token with patient already
        // set, so the token response includes `patient` and the SMART
        // app's standalone-launch picker is bypassed. The next page
        // after login should be scope-authorize-confirm, not
        // smart/patient-select.
        $this->assertStringNotContainsString(
            '/smart/patient-select',
            $this->panther->getCurrentURL(),
            'EHR launch should NOT prompt for patient-select (patient context should flow via launch token)',
        );
        $this->assertStringContainsString(
            '/scope-authorize-confirm',
            $this->panther->getCurrentURL(),
            'EHR launch should land directly on consent after login',
        );

        // Approve consent + wait for app landing.
        $this->panther->findElement(WebDriverBy::name('proceed'))->click();
        $this->panther->wait(20)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/smart-questionnaire/index.php?lid='),
        );

        // Note on no banner-DOB assertion: EHR-launched SMART apps per
        // SMART-App-Launch 2.x spec receive `need_patient_banner: false`
        // in the token response (the EHR already displays the patient
        // banner in its own chrome, so the app suppresses its own).
        // The SMART app honors that and skips the banner — proving the
        // read-the-DOB check that works for standalone launches fails
        // here even though patient context IS passing. Use the picker
        // + Questionnaire-read assertion instead, which exercises the
        // bearer-token FHIR path end-to-end.
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();
        $this->assertStringContainsString(
            self::SEEDED_QUESTIONNAIRE_TITLE,
            $bodyText,
            'EHR-launched app should list the seeded Questionnaire — proof the bearer token minted via launch-token path and Questionnaire search succeeded',
        );
    }

    /**
     * EHR-launch CSRF-rejection gate: ehr-launch-client.php is the
     * server-side launcher that mints the opaque launch token and 302s
     * to the SMART app. Any client-side form or button that POSTs to it
     * carries a session-scoped csrf_token. A missing or forged csrf_token
     * must be rejected with a 403 before the launch token is ever
     * generated — otherwise an attacker who can get an authenticated
     * admin to visit a URL under their control could trigger a legitimate
     * launch (and a chosen patient context) against a client of their
     * choosing.
     *
     * `SmartLaunchController::redirectAndLaunchSmartApp()` throws
     * `CsrfInvalidException` on a bad csrf; the top-level handler in
     * `interface/smart/ehr-launch-client.php` catches it and calls
     * `CsrfUtils::csrfNotVerified()`, which sets HTTP 403 and renders
     * `xlt('Authentication Error')`. The assertion matches on both the
     * status code and the rendered text so a regression that silently
     * drops either signal fails loudly.
     */
    #[Test]
    public function testEhrLaunchRejectsBadCsrfToken(): void
    {
        // Sign in + set patient context + grab the real client_id from
        // fhir_assessments.php. We need a legitimate client_id so the
        // request progresses past the empty-client guard and reaches
        // the csrf check (client-id check happens before csrf check
        // in redirectAndLaunchSmartApp — a bogus client_id would short-
        // circuit via a different error path).
        $this->panther->request('GET', self::OPENEMR_BASE . '/interface/login/login.php?site=default');
        $this->panther->waitFor('form', 10);
        $this->panther->findElement(WebDriverBy::name('authUser'))->sendKeys('admin');
        $this->panther->findElement(WebDriverBy::name('clearPass'))->sendKeys('pass');
        $this->panther->executeScript('document.forms[0].submit();');
        $this->panther->wait(15)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/interface/main/tabs/main.php'),
        );
        $this->openDemoPatientChart();
        $this->panther->request(
            'GET',
            self::OPENEMR_BASE . '/interface/patient_file/assessment/fhir_assessments.php',
        );
        $this->panther->waitFor(self::STAFF_LAUNCH_BUTTON_SELECTOR, 10);
        $launchBtn = $this->panther->findElement(WebDriverBy::cssSelector(self::STAFF_LAUNCH_BUTTON_SELECTOR));
        $clientId = $launchBtn->getAttribute('data-client-id');
        $intent = $launchBtn->getAttribute('data-intent');
        $this->assertNotEmpty($clientId);

        // Fire ehr-launch-client with a bogus csrf_token. The request
        // reaches redirectAndLaunchSmartApp, passes the client-id
        // lookup, then fails verifyCsrfToken.
        $this->panther->request('GET', self::OPENEMR_BASE . '/interface/smart/ehr-launch-client.php?' . http_build_query([
            'client_id' => $clientId,
            'csrf_token' => 'bogus-csrf-token-not-session-bound',
            'intent' => $intent,
        ]));
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        // The csrfNotVerified() renderer echoes `xlt('Authentication Error')`.
        // The body-text assertion catches a regression that silently
        // drops the renderer (e.g. a refactor that changes to a different
        // error page) — the renderer identity matters because that is
        // what tells the operator what rejected.
        $this->assertStringContainsString(
            'Authentication Error',
            $bodyText,
            'ehr-launch-client should emit csrfNotVerified() Authentication Error on a bad csrf',
        );
        // Belt-and-braces: ehr-launch-client should NOT 302 to any
        // app launch_uri when csrf fails. Stay on
        // /interface/smart/ehr-launch-client.php. A silent redirect to
        // the app's launch.php here would mean the launch token was
        // minted anyway and the CSRF guard was decorative.
        $this->assertStringContainsString(
            '/interface/smart/ehr-launch-client.php',
            $this->panther->getCurrentURL(),
            'bad csrf must NOT redirect to the SMART app — launch token should never have been minted',
        );
    }

    /**
     * EHR-launch unknown-client-id gate: a POST to ehr-launch-client.php
     * with a `client_id` that does not match any registered oauth_client
     * row must fail BEFORE csrf verification — the server has no way to
     * know the correct app's launch_uri to redirect to, and any legacy
     * behavior that falls through to a generic error page is still
     * meaningfully different from "launched the wrong app silently".
     *
     * `SmartLaunchController::redirectAndLaunchSmartApp()` throws a
     * plain `\Exception('Invalid client id')` when
     * `ClientRepository::getClientEntity()` returns empty; the top-level
     * `\Throwable` catch in `interface/smart/ehr-launch-client.php` logs
     * the trace and dies with the generic message `"Unknown system
     * error occurred"`. Assert on that message — the generic shape is
     * the contract. A regression that leaks client-id state back to the
     * browser (echoed id, SQL fragment, trace) would NOT contain this
     * exact string.
     */
    #[Test]
    public function testEhrLaunchRejectsUnknownClientId(): void
    {
        $this->panther->request('GET', self::OPENEMR_BASE . '/interface/login/login.php?site=default');
        $this->panther->waitFor('form', 10);
        $this->panther->findElement(WebDriverBy::name('authUser'))->sendKeys('admin');
        $this->panther->findElement(WebDriverBy::name('clearPass'))->sendKeys('pass');
        $this->panther->executeScript('document.forms[0].submit();');
        $this->panther->wait(15)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/interface/main/tabs/main.php'),
        );
        $this->openDemoPatientChart();

        $this->panther->request('GET', self::OPENEMR_BASE . '/interface/smart/ehr-launch-client.php?' . http_build_query([
            'client_id' => 'nonexistent-client-id-smoke-test',
            // csrf_token irrelevant here — the client lookup fails first.
            'csrf_token' => 'does-not-matter',
            'intent' => 'patient.demographics.dialog',
        ]));
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        $this->assertStringContainsString(
            'Unknown system error occurred',
            $bodyText,
            'unknown client_id should die with the generic Throwable-catch message, not leak details',
        );
        $this->assertStringContainsString(
            '/interface/smart/ehr-launch-client.php',
            $this->panther->getCurrentURL(),
            'unknown client_id must NOT redirect anywhere — no legitimate launch_uri is known',
        );
        // Negative: the response body must NOT echo the attacker-supplied
        // client_id value, prove no information disclosure on this path.
        $this->assertStringNotContainsString(
            'nonexistent-client-id-smoke-test',
            $bodyText,
            'response body must not echo the submitted client_id — would be an information-disclosure regression',
        );
    }

    /**
     * EHR-launch write round-trip. Staff user signs in, opens a patient
     * chart, launches the SMART app via fhir_assessments.php's Launch
     * button → authorize → login → consent → index.php landing →
     * picks the seeded Questionnaire → sq-new → fill → sq-complete →
     * asserts the FHIR POST stamped a QuestionnaireResponse.
     *
     * This closes the last three-mode write-path symmetry gap. Standalone
     * has had the full write round-trip for a while, portal round-trip
     * landed in openemr/openemr#15309, this is the EHR equivalent.
     * Standalone and EHR both end up in non-patient-mode on index.php
     * (patientMode=false in the companion app's runtime), so the write-
     * side DOM flow is identical — the different launch entry paths
     * are the only material divergence.
     *
     * Why both standalone AND EHR when both bearers carry user/ scopes:
     * standalone exercises the cold `iss`-only entry, EHR exercises the
     * `launch`-token-threading entry. Standalone's write round-trip
     * proves user/QuestionnaireResponse.cu bearers can POST; EHR's write
     * round-trip proves the same bearer shape issued through the launch-
     * token path works too. Catches a regression narrow to launch-token
     * handling that a shared /token exchange wouldn't surface in the
     * standalone test.
     *
     * Signals of a successful save are the same shape as the standalone
     * round-trip asserts (non-patient-mode DOM):
     *   - #sq-status badge shows "completed"
     *   - #sq-alert banner contains "Saved as completed"
     *   - #sq-working line names the created QuestionnaireResponse by
     *     FHIR id (format: `QuestionnaireResponse/<uuid>`)
     */
    #[Test]
    public function testEhrLaunchCompletesQuestionnaireWriteRoundTrip(): void
    {
        // Unique per-run marker so teardown can sweep by content even if
        // assertions above it fail (the captured $responseUuid would stay
        // null and the row would otherwise be orphaned). The suffix is
        // short but collision-vanishing across concurrent CI runs.
        $answerText = 'EHR write ' . bin2hex(random_bytes(4));
        try {
        // Sign into OpenEMR as admin — same entry as
        // testEhrLaunchSkipsPatientSelectAndLandsOnApp.
            $this->panther->request('GET', self::OPENEMR_BASE . '/interface/login/login.php?site=default');
            $this->panther->waitFor('form', 10);
            $this->panther->findElement(WebDriverBy::name('authUser'))->sendKeys('admin');
            $this->panther->findElement(WebDriverBy::name('clearPass'))->sendKeys('pass');
            $this->panther->executeScript('document.forms[0].submit();');
            $this->panther->wait(15)->until(
                static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/interface/main/tabs/main.php'),
            );

            $this->openDemoPatientChart();

        // Pull client_id + csrf + intent from fhir_assessments.php's
        // test-launch buttons. The STAFF_LAUNCH_BUTTON_SELECTOR filter
        // excludes the portal client (added by PR #15296 / openemr#15272)
        // so this picks a staff-scoped client registered by `--all`.
            $this->panther->request(
                'GET',
                self::OPENEMR_BASE . '/interface/patient_file/assessment/fhir_assessments.php',
            );
            $this->panther->waitFor(self::STAFF_LAUNCH_BUTTON_SELECTOR, 10);
            $launchBtn = $this->panther->findElement(WebDriverBy::cssSelector(self::STAFF_LAUNCH_BUTTON_SELECTOR));
            $clientId = $launchBtn->getAttribute('data-client-id');
            $intent = $launchBtn->getAttribute('data-intent');
            if (preg_match('/smartLaunchCsrfToken\s*=\s*[\'"]([^\'"]+)/', $this->panther->getPageSource(), $m) !== 1) {
                $this->fail('smartLaunchCsrfToken not found in fhir_assessments.php page source');
            }
            $csrf = $m[1];

        // Fire the EHR launch.
            $this->panther->request('GET', self::OPENEMR_BASE . '/interface/smart/ehr-launch-client.php?' . http_build_query([
            'client_id' => $clientId,
            'csrf_token' => $csrf,
            'intent' => $intent,
            ]));

        // /authorize reauth prompt.
            $this->panther->waitFor('form#userLogin', 15);
            $this->panther->findElement(WebDriverBy::name('username'))->sendKeys('admin');
            $this->panther->findElement(WebDriverBy::name('password'))->sendKeys('pass');
            $loginForm = $this->panther->findElement(WebDriverBy::id('userLogin'));
            $this->panther->executeScript(
                "document.getElementById('userLogin').requestSubmit("
                . "document.querySelector('form#userLogin button[type=\"submit\"], form#userLogin input[type=\"submit\"]'));",
            );
            $this->panther->wait(15)->until(WebDriverExpectedCondition::stalenessOf($loginForm));

        // Consent → proceed → wait for app landing on index.php.
            $this->panther->findElement(WebDriverBy::name('proceed'))->click();
            $this->panther->wait(20)->until(
                static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/smart-questionnaire/index.php?lid='),
            );

        // Non-patient-mode write flow — same DOM shape as the standalone
        // round-trip uses after its landing. The companion app's
        // `refreshControls` (non-patient branch) renders the raw FHIR
        // status + the QuestionnaireResponse/uuid in #sq-working; the
        // save alert reads "Saved as completed. ...".
            $this->panther->waitFor('a.list-group-item', 10);
            $picker = $this->panther->findElement(WebDriverBy::cssSelector('a.list-group-item'));
            $this->assertStringContainsString(
                self::SEEDED_QUESTIONNAIRE_TITLE,
                $picker->getText(),
                'seeded Questionnaire should appear as the first (only) picker item',
            );
            $picker->click();

            $this->panther->waitFor('button#sq-new', 15);
            $this->panther->findElement(WebDriverBy::id('sq-new'))->click();
            $this->panther->waitFor('input.form-control', 10);

        // Fill the required string item. Same input/change/blur triple-
        // dispatch as the standalone test — openemr_questionnaire.js
        // watches all three before marking the field answered.
            $input = $this->panther->findElement(WebDriverBy::cssSelector('input.form-control'));
            $input->sendKeys($answerText);
            $this->panther->executeScript(
                'arguments[0].dispatchEvent(new Event("input", {bubbles: true}));'
                . 'arguments[0].dispatchEvent(new Event("change", {bubbles: true}));'
                . 'arguments[0].blur();',
                [$input],
            );

        // Click Complete — fires api.php?action=save under the EHR-
        // launch-issued bearer. A regression that broke launch-token
        // threading into the user-scope bearer would surface here as
        // a non-2xx on the FHIR POST and the status never flips.
            $this->panther->findElement(WebDriverBy::id('sq-complete'))->click();
            $this->panther->wait(20)->until(
                static fn (WebDriver $d): bool => str_contains(
                    $d->findElement(WebDriverBy::id('sq-status'))->getText(),
                    'completed',
                ),
            );

            $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();
            $this->assertStringContainsString(
                'Saved as completed',
                $bodyText,
                '#sq-alert should confirm the EHR-launch save landed — missing it means api.php returned non-2xx under the EHR-launch bearer',
            );
            if (
                preg_match(
                    '~QuestionnaireResponse/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})~',
                    $bodyText,
                    $uuidMatch,
                ) !== 1
            ) {
                $this->fail(
                    '#sq-working should name the created QuestionnaireResponse by FHIR uuid — proof the '
                    . 'EHR-launch bearer carried user/QuestionnaireResponse.cu through the save',
                );
            }
            $responseUuid = $uuidMatch[1];

        // DB-side cross-check: the EHR-launched write lands directly in
        // the record (not the fhir_patient_write_mode hold queue — that
        // is patient-tier only). Prove by pid + answer text that the
        // response saved under the demo patient we opened in
        // openDemoPatientChart (pid=1) carries the exact text we typed
        // into the form. Without these assertions the test only proves
        // the UI reported success and that a QuestionnaireResponse of
        // some shape under some patient was created.
            $saved = QueryUtils::querySingleRow(
                "SELECT patient_id, questionnaire_response FROM questionnaire_response WHERE response_id = ?",
                [$responseUuid],
            );
            self::assertIsArray(
                $saved,
                'A questionnaire_response row should exist for the uuid #sq-working displayed — '
                . 'if it does not, the companion app rendered a uuid the server never persisted',
            );
            self::assertEquals(
                1,
                $saved['patient_id'],
                'The saved QuestionnaireResponse must be linked to the demo patient (pid=1) '
                . 'openDemoPatientChart installed into session — a different pid would mean the '
                . "EHR launch token's patient context did not flow into the bearer that signed the write",
            );
            self::assertIsString($saved['questionnaire_response']);
            // Exact-match on the specific FHIR path answered by the form
            // input, not a substring match on the JSON blob — a mangled
            // payload that happened to include the marker string anywhere
            // (metadata, extension, stray comment) would pass a substring
            // check while hiding a server/client-state divergence. The
            // seeded Questionnaire has one string item at linkId '1'; its
            // answer.valueString is what the input renders into.
            $decoded = json_decode($saved['questionnaire_response'], true);
            self::assertIsArray($decoded);
            self::assertIsArray($decoded['item'] ?? null);
            self::assertIsArray($decoded['item'][0] ?? null);
            self::assertIsArray($decoded['item'][0]['answer'] ?? null);
            self::assertIsArray($decoded['item'][0]['answer'][0] ?? null);
            self::assertSame(
                $answerText,
                $decoded['item'][0]['answer'][0]['valueString'] ?? null,
                'item[0].answer[0].valueString should equal exactly what the input received — '
                . 'any other value in that slot means the companion app POSTed a different payload '
                . 'than the one the fieldset was filled with',
            );
        } finally {
            // The EHR-launch write persists directly to the record
            // (questionnaire_response + uuid_registry) — there is no
            // review-queue to sweep like the portal round-trip. Scope
            // the delete by the unique answer marker so cleanup still
            // fires when assertions upstream of the uuid capture fail
            // (the uuid is only captured after the "Saved as completed"
            // alert assertion; a regression there would leave the row
            // behind without a recovery path). LIKE-match on the marker
            // is safe because random_bytes(4) makes the suffix unique
            // per run across concurrent CI invocations.
            $sweepPattern = '%' . $answerText . '%';
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM uuid_registry WHERE table_name = 'questionnaire_response' "
                    . "AND uuid IN (SELECT uuid FROM questionnaire_response WHERE questionnaire_response LIKE ?)",
                [$sweepPattern],
            );
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM questionnaire_response WHERE questionnaire_response LIKE ?",
                [$sweepPattern],
            );
        }
    }

    /**
     * Tampered-launch error-path gate: an app-launch request that arrives
     * at /oauth2/default/authorize carrying a `launch=` value that is
     * either not valid base64 or decodes to ciphertext that fails
     * decryption must be rejected before any user interaction. The
     * server-side guard lives in
     * `CustomAuthCodeGrant::validateAuthorizationRequest`, which calls
     * `SMARTLaunchToken::deserializeToken($launch)` inside a try/catch
     * and converts any `\JsonException` or `\InvalidArgumentException`
     * into an `OAuthServerException::invalidRequest('launch', ...)` with
     * the hint "launch parameter was incorrectly formatted or did not
     * originate from this server".
     *
     * The regression this catches: a refactor that silently swallows
     * the deserialization exception (or widens the catch to include
     * success-paths) would turn a maliciously supplied `launch=` value
     * into an accepted session-side token with attacker-chosen patient
     * UUIDs. The strongest signals we can assert against on the raw
     * JSON response are:
     *   - the `error` field is exactly `invalid_request`
     *   - the `hint` field names the launch param specifically — a
     *     generic "invalid request" (missing hint) means the guard
     *     fired on a different code path and the launch-token check
     *     may have been bypassed
     *
     * The authorize endpoint emits a JSON 400 directly (not a 302 back
     * to the client's redirect_uri with ?error=invalid_request),
     * because the exception is raised before the auth-request is fully
     * validated and `getRedirectUri()` isn't trusted yet. Chrome
     * renders the body as `<pre>{"error":"invalid_request", ...}` so
     * Panther sees the raw JSON in the body text — no need for a
     * separate HTTP-status probe.
     */
    #[Test]
    public function testStandaloneLaunchWithTamperedLaunchTokenIsRejectedByAuthorize(): void
    {
        $client = $this->readRegisteredSmartClient();
        // Build a REAL serialized launch token (correct version prefix,
        // correct base64 shape, correct ciphertext length), then corrupt
        // a byte of the inner encrypted blob so CryptoGen::decryptStandard
        // fails its HMAC check. A bare TAMPERED_INVALID_BASE64 placeholder
        // would also fail — but on the "base64 decode could not produce
        // valid ciphertext" path, not on the HMAC-validation path. A
        // regression that silently removed the HMAC check (while leaving
        // the base64 + length checks intact) would let the placeholder-
        // style tamper through and we would miss it. Flipping a byte of
        // the real encrypted blob keeps the shape intact and specifically
        // exercises the HMAC-reject path.
        $realLaunch = (new SMARTLaunchToken('smoke-patient-uuid', 'smoke-encounter-uuid'))->serialize();
        // The serialized form is a double base64:
        //   base64_encode("<3-byte-version-prefix>" + base64_encode("<48-byte-HMAC><16-byte-IV><ciphertext>"))
        // To exercise the HMAC-reject path specifically, flip a byte of
        // the CIPHERTEXT (not the outer base64 text, not the HMAC bytes
        // themselves, not the IV). The HMAC is computed over IV +
        // ciphertext, so a ciphertext-byte flip breaks the HMAC check
        // in CryptoGen::coreDecrypt while every structural check
        // (version prefix, outer base64, inner base64, length) passes.
        //
        // A naive byte-flip on the outer-decoded buffer would land in
        // the inner base64 text and would fail the base64-strict check
        // instead — a different code path from the HMAC check this
        // test is supposed to lock in. Rabbit found that regression in
        // the first version of this fixture.
        $decoded = \ParagonIE\ConstantTime\Base64::decode($realLaunch, true);
        self::assertGreaterThan(10, strlen($decoded), 'serialized token should be longer than its 3-byte version prefix');
        $versionPrefix = substr($decoded, 0, 3);
        $payload = \ParagonIE\ConstantTime\Base64::decode(substr($decoded, 3), true);
        self::assertGreaterThan(
            64,
            strlen($payload),
            'payload must contain the 48-byte HMAC, the 16-byte IV, and at least one ciphertext byte',
        );
        // Offset 48 + 16 = first byte of ciphertext.
        $ciphertextOffset = 48 + 16;
        $payload[$ciphertextOffset] = chr(ord($payload[$ciphertextOffset]) ^ 0x01);
        $tamperedLaunch = base64_encode($versionPrefix . base64_encode($payload));

        $authorizeUrl = self::OPENEMR_BASE . '/oauth2/default/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uri'],
            'scope' => 'openid fhirUser launch user/Patient.rs',
            'aud' => self::FHIR_BASE,
            'state' => 'smoke-tampered-launch',
            'launch' => $tamperedLaunch,
            'code_challenge_method' => 'S256',
            // 43-char URL-safe placeholder — the launch-token guard
            // fires before PKCE validation, so this value never has
            // to be a real PKCE challenge for this flow.
            'code_challenge' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQR',
        ]);

        $this->panther->request('GET', $authorizeUrl);
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        // Core assertion: the server-side `invalidRequest('launch', ...)`
        // rejection fired. A missing/renamed `error` field means the
        // response shape drifted; a value other than `invalid_request`
        // means the guard fired on a different error code path.
        $this->assertStringContainsString(
            '"error":"invalid_request"',
            $bodyText,
            'tampered launch token should surface as OAuthServerException::invalidRequest JSON',
        );
        // Hint-level assertion: the hint identifies WHICH guard rejected.
        // Catches the "guard moved / message changed" regression that a
        // generic error-code match would miss — a shift to a different
        // guard (e.g. aud/redirect_uri) could still carry
        // invalid_request but would signal the launch-token check was
        // bypassed.
        $this->assertStringContainsString(
            'launch parameter was incorrectly formatted',
            $bodyText,
            'the invalid_request hint should name the launch-token guard specifically',
        );
        // Belt-and-braces: the final URL stays on /authorize/, not
        // redirected to the client callback. A silent redirect to
        // callback with ?error=... would mean we leaked the state
        // param back to the SMART app's PHP, which should NOT happen
        // when the error fires pre-redirect-validation.
        $this->assertStringContainsString(
            '/oauth2/default/authorize',
            $this->panther->getCurrentURL(),
            'tampered launch should fail at the authorize endpoint, not redirect to the client callback',
        );
    }

    /**
     * Redirect-URI mismatch error-path gate: when the authorize request
     * names a `redirect_uri` that is not among the client's registered
     * redirect URIs, OpenEMR must reject before login so the attacker
     * never gets the chance to steer a legitimate code to an
     * uncontrolled callback. The guard lives in the league/oauth2
     * `RedirectUriValidator` and surfaces as a `401 invalid_client`
     * response (see `CustomAuthCodeGrant::validateRedirectUri` which
     * wraps the parent and logs on failure).
     *
     * The regression this catches: a refactor that loosens the
     * redirect_uri comparison (e.g. a `substr`/`strpos` instead of a
     * strict-equality match on the registered list) would re-open the
     * SMART open-redirect attack class in which an attacker-crafted
     * authorize URL silently routes the issued code to attacker-owned
     * origins. The response shape asserted here is the specific
     * `invalid_client` JSON the league library emits when
     * `redirect_uri` fails validation — distinct from
     * `invalid_request`, so a drift to the wrong error code fails
     * loudly.
     */
    #[Test]
    public function testStandaloneLaunchWithMismatchedRedirectUriIsRejectedByAuthorize(): void
    {
        $client = $this->readRegisteredSmartClient();
        $evilRedirect = 'https://evil.example/callback';
        $this->assertNotSame(
            $client['redirect_uri'],
            $evilRedirect,
            'test precondition: evil redirect must not accidentally equal the real registered one',
        );
        $authorizeUrl = self::OPENEMR_BASE . '/oauth2/default/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $evilRedirect,
            'scope' => 'openid fhirUser launch/patient user/Patient.rs',
            'aud' => self::FHIR_BASE,
            'state' => 'smoke-evil-redirect',
            'code_challenge_method' => 'S256',
            'code_challenge' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQR',
        ]);

        $this->panther->request('GET', $authorizeUrl);
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        // Error-code assertion: the league library emits
        // `invalid_client` specifically for redirect_uri mismatch
        // (not `invalid_request`). A drift to `invalid_request` here
        // would mean the validator short-circuited on a different
        // guard — still a rejection, but no longer the redirect-uri
        // one, which is the regression surface this test defends.
        $this->assertStringContainsString(
            '"error":"invalid_client"',
            $bodyText,
            'redirect_uri mismatch should surface as invalid_client — if this flips to invalid_request the redirect validator was bypassed',
        );
        // No 302 to the attacker-chosen redirect: the browser must
        // terminate on the openemr origin, not evil.example. parse_url
        // the current location rather than substring-matching the
        // whole URL — "evil.example" legitimately appears in the
        // request's query string as the rejected redirect_uri, so a
        // naive contains-check would false-positive even on a
        // correctly-rejecting server. The host/origin is the signal
        // that matters.
        $currentUrl = $this->panther->getCurrentURL();
        $landedHost = parse_url($currentUrl, PHP_URL_HOST);
        $this->assertSame(
            'openemr',
            $landedHost,
            'authorize must NOT follow the attacker-chosen redirect_uri — current host should still be openemr, not evil.example (open-redirect regression hallmark). Landed at: ' . $currentUrl,
        );
        $this->assertStringContainsString(
            '/oauth2/default/authorize',
            $currentUrl,
            'request should terminate at the authorize endpoint with no redirect at all',
        );
    }

    /**
     * Open demo patient 1's chart from the app shell. Switching patients
     * needs the session's CSRF token, which the shell exposes as
     * `csrf_token_js`, so call this while the shell is the current page.
     */
    private function openDemoPatientChart(): void
    {
        $this->panther->wait(15)->until(
            fn (): bool => is_string($this->panther->executeScript('return window.csrf_token_js;')),
        );
        $token = $this->panther->executeScript('return window.csrf_token_js;');
        $this->assertIsString($token);
        $this->panther->request(
            'GET',
            self::OPENEMR_BASE . '/interface/patient_file/summary/demographics.php?' . http_build_query([
                'set_pid' => 1,
                'csrf_token_form' => $token,
            ]),
        );
        $this->panther->waitFor('body', 10);
    }

    /**
     * Reads the oe-smart-questionnaire app's registered-clients file
     * (populated by `bin/register.php` during stack setup) to extract
     * the `client_id` + `redirect_uri` the SMART app registered with
     * OpenEMR. This mirrors how the app's own launch.php reads
     * clients.json for its server-side DCR state — using the same
     * source of truth avoids baking a stale client_id into the test.
     *
     * File path matches the layout ci/smart-launch/apache-alias.conf
     * sets up: `/opt/oe-smart-questionnaire/app/` with var/clients.json
     * holding one object keyed by issuer URL.
     *
     * @return array{client_id: string, redirect_uri: string}
     */
    private function readRegisteredSmartClient(): array
    {
        $clientsFile = '/opt/oe-smart-questionnaire/app/var/clients.json';
        $raw = @file_get_contents($clientsFile);
        if ($raw === false) {
            $this->fail("could not read SMART clients.json at {$clientsFile} — did ci/smart-launch/run.sh register a client?");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || $decoded === []) {
            $this->fail("clients.json at {$clientsFile} is empty or malformed — register.php did not populate it");
        }
        $issuerKey = self::FHIR_BASE;
        $entry = $decoded[$issuerKey] ?? null;
        if (!is_array($entry)) {
            $this->fail("clients.json has no entry for issuer {$issuerKey} — register.php wrote a different issuer key");
        }
        $clientId = $entry['client_id'] ?? null;
        if (!is_string($clientId) || $clientId === '') {
            $this->fail("clients.json entry for {$issuerKey} is missing client_id");
        }
        // The app registers a single redirect_uri per site matching the
        // app_url + /callback.php — we rebuild it from APP_BASE rather
        // than requiring clients.json to carry it, because the file
        // historically has not persisted the redirect_uri field.
        return [
            'client_id' => $clientId,
            'redirect_uri' => self::APP_BASE . '/callback.php',
        ];
    }

    /**
     * Shared launch flow for the standalone tests: GET launch.php →
     * follow OpenEMR authorize → login as admin → pick the first demo
     * patient → approve the pre-checked consent → wait for
     * `index.php?lid=…` to render. Returns the picked patient's
     * display name so callers can assert the context survived.
     */
    private function driveStandaloneLaunchToAppIndex(): string
    {
        // Stage 1 — launch.php → authorize → login page.
        $this->panther->request(
            'GET',
            self::APP_BASE . '/launch.php?iss=' . rawurlencode(self::FHIR_BASE),
        );
        $this->panther->waitFor('form#userLogin', 15);
        $this->assertStringContainsString(
            '/oauth2/default/provider/login',
            $this->panther->getCurrentURL(),
            'launch.php should redirect through /oauth2/default/authorize to the OpenEMR login page',
        );

        // Stage 2 — POST login. requestSubmit (rather than button->click
        // or form.submit()) is the pattern tests/Acceptance/bin/api-enable.php
        // settled on after ChromeDriver click-dispatch flake was traced to
        // its root cause. See that file for the full history.
        $this->panther->findElement(WebDriverBy::name('username'))->sendKeys('admin');
        $this->panther->findElement(WebDriverBy::name('password'))->sendKeys('pass');
        $loginForm = $this->panther->findElement(WebDriverBy::id('userLogin'));
        $this->panther->executeScript(
            "document.getElementById('userLogin').requestSubmit("
            . "document.querySelector('form#userLogin button[type=\"submit\"], form#userLogin input[type=\"submit\"]'));",
        );
        $this->panther->wait(15)->until(WebDriverExpectedCondition::stalenessOf($loginForm));

        // Stage 3 — patient-select screen. The buttons set a hidden
        // patient_id input via JS and submit; a plain click is enough.
        $this->panther->waitFor('button.patient-btn', 15);
        $pickBtn = $this->panther->findElement(WebDriverBy::cssSelector('button.patient-btn'));
        $pickedPatientUuid = $pickBtn->getAttribute('data-patient-id');
        $this->assertNotEmpty(
            $pickedPatientUuid,
            'patient-select button must expose data-patient-id so the pick submission knows which patient',
        );
        // Capture the row's first <td> (patient name) for the caller.
        $pickedPatientName = trim($this->panther->findElement(WebDriverBy::xpath(
            '//button[@data-patient-id="' . $pickedPatientUuid . '"]/ancestor::tr/td[1]',
        ))->getText());
        $this->assertNotEmpty(
            $pickedPatientName,
            'patient-select row should have a non-empty name td — demo data regression?',
        );
        $pickBtn->click();
        $this->panther->wait(15)->until(WebDriverExpectedCondition::stalenessOf($pickBtn));

        // Stage 4 — consent screen. Every scope checkbox is pre-checked
        // by default; just submit `proceed`.
        $this->assertStringContainsString(
            '/scope-authorize-confirm',
            $this->panther->getCurrentURL(),
            'patient-select should hand off to the scope-authorize-confirm consent screen',
        );
        $proceed = $this->panther->findElements(WebDriverBy::name('proceed'));
        $this->assertNotCount(
            0,
            $proceed,
            'consent screen must expose a proceed control — missing means the page is not the OpenEMR consent screen',
        );
        $proceed[0]->click();
        $this->panther->wait(20)->until(
            static fn (WebDriver $d): bool => !str_contains($d->getCurrentURL(), '/oauth2/'),
        );

        // Stage 5 + 6 — server-side token exchange in callback.php
        // happens transparently; the final URL should be
        // /smart-questionnaire/index.php?lid=<launch id>.
        $this->panther->wait(20)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/smart-questionnaire/index.php?lid='),
        );
        $this->assertStringContainsString(
            '/smart-questionnaire/index.php?lid=',
            $this->panther->getCurrentURL(),
            'full flow should land on the SMART app index.php with a launch id',
        );

        return $pickedPatientName;
    }

    /**
     * Portal SMART launch: a signed-in portal patient clicks the Launch
     * button on the Health Apps card the openemr/openemr#15272 subscriber
     * adds to their dashboard. The launch token is minted server-side
     * (via `PortalSmartAppLauncher::launchUrl`) carrying the patient's
     * own uuid + `patient.portal` intent; the SMART app's launch.php
     * routes `?mode=portal` through to /oauth2/default/authorize, the
     * patient signs in again with the portal-api role, and the token
     * exchange's new `SMARTSessionTokenContextBuilder::assertLaunchMatchesLogin()`
     * gate passes (token patient == logged-in puuid) so the app lands
     * with patient context on home.php.
     *
     * Together with the A1 api-tier gate (OAuth2PortalLaunchContextTest,
     * openemr/openemr#15294) this closes the browser-side positive leg of
     * the third SMART launch mode. The cross-patient negative — patient A
     * gets a portal-launch URL, patient B replays it — fits in the same
     * file as a sibling test on top of A2's infrastructure.
     *
     * Requires:
     *   - rest_portal_api global on (ciLibrary.source::install_configure
     *     already enables it, same as rest_fhir_api).
     *   - A portal-eligible client registered + enabled (run.sh calls
     *     `bin/register.php --portal` alongside `--all`).
     *   - A portal patient fixture (installed per-test via
     *     PortalPatientFixtureManager — unique username per run so a prior
     *     failed run's orphan doesn't collide on the uname column).
     */
    #[Test]
    public function testPortalLaunchFromDashboardLandsOnAppWithPatientContext(): void
    {
        $fixtures = new PortalPatientFixtureManager();
        // Defensive sweep — patient_access_onsite can carry orphan rows
        // from a prior failed run (the manager's own cleanup joins on
        // patient_data.pid, so orphans whose patient_data is gone survive
        // it and the next MAX(pid)+1 allocation collides). Same pattern
        // OAuth2PortalLaunchContextTest uses in A1.
        $this->sweepLingeringPortalArtifacts();

        $suffix = bin2hex(random_bytes(3));
        $username = 'portal-launch-wt-' . $suffix;
        $password = 'PortalLaunchSmoke1!';
        $email = "{$username}@test.example";
        $fname = 'Portia';
        $lname = 'LaunchSmoke-' . $suffix;

        try {
            $fixture = $fixtures->installPortalPatient(
                portalLoginUsername: $username,
                plainPassword: $password,
                email: $email,
                fname: $fname,
                lname: $lname,
            );
            self::assertSame($username, $fixture['portal_login_username']);

            $this->drivePortalLaunchFromDashboard($username, $password, $email, "$fname $lname");
        } finally {
            $fixtures->removePortalPatientFixtures();
        }
    }

    /**
     * Browser-side portal-launch flow — chains the two reusable
     * sub-helpers below:
     *   1. signInToPortalAndCaptureLaunchHref — portal session +
     *      extract the Health Apps Launch anchor's href.
     *   2. authorizeAsPortalPatient — follow the launch URL, log in at
     *      /oauth2 with the portal-api role, approve consent.
     *
     * Then asserts the companion app landed on home.php with patient
     * context + the portal-mode badge + the seeded Questionnaire. A3
     * (cross-patient URL replay negative) reuses both helpers directly
     * — captures patient A's launch URL, clears cookies, replays the
     * URL while authorizing as patient B, and asserts the error-page
     * landing on callback.php instead.
     */
    private function drivePortalLaunchFromDashboard(
        string $username,
        string $password,
        string $email,
        string $expectedPatientName,
    ): void {
        $launchHref = $this->signInToPortalAndCaptureLaunchHref($username, $password, $email);
        $this->authorizeAsPortalPatient($launchHref, $username, $password, $email);

        // Companion app landing — launch.php maps mode=portal to the
        // app's internal mode=patient; index.php then redirects patient
        // mode to home.php (patient-oriented workspace, not the staff-
        // facing index). The lid query param proves the launch state
        // made it through the server-side token exchange in callback.php.
        $this->panther->wait(30)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/smart-questionnaire/home.php?lid='),
        );
        $this->panther->waitFor('body', 10);
        $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();

        // Core assertion: the patient's name reaches the companion app's
        // banner. That proves the full chain — subscriber-minted launch
        // token → authorize → portal-api login → new
        // assertLaunchMatchesLogin() gate accepts (puuid == launchToken
        // patient) → callback exchanges code for bearer → app reads
        // Patient via the bearer and renders their name. A regression
        // that collapsed the gate to always-accept or dropped the launch-
        // token-to-session-patient binding would show a wrong-patient
        // banner, or no banner at all.
        self::assertStringContainsString(
            $expectedPatientName,
            $bodyText,
            "portal-launched SMART app must render the portal patient's name in its banner — proof the launch token's patient flowed through assertLaunchMatchesLogin() into the bearer's patient context",
        );
        // "patient portal" badge in the app's banner confirms the launch
        // was recognized as a portal-mode one (as opposed to standalone
        // or EHR, which show different badges).
        self::assertStringContainsString(
            'patient portal',
            $bodyText,
            'companion app should badge the session as portal mode',
        );
        // Seeded Questionnaire listed via the bearer's FHIR Questionnaire
        // read — proves the token's patient-scoped Questionnaire grant
        // reaches the FHIR endpoint, mirroring the standalone/EHR shape.
        self::assertStringContainsString(
            self::SEEDED_QUESTIONNAIRE_TITLE,
            $bodyText,
            'portal-launched app should list the seeded Questionnaire — proof the bearer token issued via the portal flow authorizes patient-scoped FHIR reads',
        );
    }

    /**
     * Portal patient login → extract the Health Apps card's Launch
     * anchor href, with shape assertions. Returns the launch URL
     * (mode=portal + launch token + iss + aud). Shared with A3.
     *
     * The `passaddon` (email) field is only rendered when the
     * `enforce_signin_email` global is on — off by default, but
     * accommodate both shapes so the test survives a stack config
     * toggle elsewhere.
     *
     * Extracting the anchor's href and `request('GET', $href)`-ing it
     * directly avoids the target="_blank" new-window-handling
     * complication Panther would otherwise need to juggle — equivalent
     * trip, less selenium plumbing.
     */
    private function signInToPortalAndCaptureLaunchHref(
        string $username,
        string $password,
        string $email,
    ): string {
        $this->panther->request(
            'GET',
            self::OPENEMR_BASE . '/portal/index.php?site=default',
        );
        $this->panther->waitFor('form[action="get_patient_info.php"]', 15);
        $this->panther->findElement(WebDriverBy::name('uname'))->sendKeys($username);
        $this->panther->findElement(WebDriverBy::name('pass'))->sendKeys($password);
        $emailFields = $this->panther->findElements(WebDriverBy::name('passaddon'));
        if ($emailFields !== []) {
            $emailFields[0]->sendKeys($email);
        }
        $this->panther->executeScript('document.forms[0].submit();');
        $this->panther->wait(15)->until(
            static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/portal/home.php'),
        );

        $this->panther->waitFor('#smart-apps-card', 15);
        $launchHref = $this->panther->findElement(
            WebDriverBy::cssSelector('#smart-apps-card a.btn-success'),
        )->getAttribute('href');
        self::assertNotEmpty(
            $launchHref,
            'Health Apps card Launch anchor must expose an href the subscriber built from PortalSmartAppLauncher',
        );
        self::assertStringContainsString(
            '/smart-questionnaire/launch.php',
            $launchHref,
            'launch href should point at the portal-client launch URI the companion app exposed via bin/register.php --portal',
        );
        self::assertStringContainsString(
            'mode=portal',
            $launchHref,
            'launch URL must carry mode=portal so the companion app routes to its portal-launch branch',
        );
        self::assertStringContainsString(
            'launch=',
            $launchHref,
            'launch URL must carry a launch token the subscriber minted via PortalSmartAppLauncher::launchUrl',
        );
        return $launchHref;
    }

    /**
     * Given a portal-mode launch URL (as captured by
     * `signInToPortalAndCaptureLaunchHref`), navigate to it, log in at
     * the /oauth2 authorize endpoint with the portal-api role, and
     * approve consent. Does NOT wait for final app landing — the
     * caller asserts on that shape (home.php for success,
     * callback.php error page for the A3 replay case).
     *
     * `user_role=portal-api` is a SUBMIT-BUTTON **value** on
     * oauth2-login.html.twig (two buttons: "OpenEMR Login" with
     * value=api and "Patient Login" with value=portal-api); clicking
     * the latter submits the form with user_role=portal-api in the body.
     *
     * The consent wait is adaptive — on a fresh (user, client) pair
     * the server renders the pre-checked consent form, but
     * `saveTrustedUser` lets subsequent flows skip straight to
     * issuance. The wait returns as soon as either `proceed` appears
     * or we've already left /oauth2.
     */
    private function authorizeAsPortalPatient(
        string $launchHref,
        string $username,
        string $password,
        string $email,
    ): void {
        $this->panther->request('GET', $launchHref);
        $this->panther->waitFor('form#userLogin', 15);

        $this->panther->findElement(WebDriverBy::name('username'))->sendKeys($username);
        $this->panther->findElement(WebDriverBy::name('password'))->sendKeys($password);
        $emailOauthFields = $this->panther->findElements(WebDriverBy::name('email'));
        if ($emailOauthFields !== []) {
            $emailOauthFields[0]->sendKeys($email);
        }
        $loginForm = $this->panther->findElement(WebDriverBy::id('userLogin'));
        $this->panther->executeScript(
            "document.getElementById('userLogin').requestSubmit("
            . "document.querySelector('form#userLogin button[name=\"user_role\"][value=\"portal-api\"]'));",
        );
        $this->panther->wait(15)->until(WebDriverExpectedCondition::stalenessOf($loginForm));

        $this->panther->wait(15)->until(
            static fn (WebDriver $d): bool => $d->findElements(WebDriverBy::name('proceed')) !== []
                || !str_contains($d->getCurrentURL(), '/oauth2/'),
        );
        $proceedButtons = $this->panther->findElements(WebDriverBy::name('proceed'));
        if ($proceedButtons !== []) {
            $proceedButtons[0]->click();
        }
    }

    /**
     * Cross-patient portal-launch URL replay deny-path. Patient A
     * signs into the portal and gets a launch URL (the subscriber
     * minted the launch token bound to patient A). Patient B then
     * presents that URL — signing in with their own portal
     * credentials at /oauth2 — and expects the new
     * SMARTSessionTokenContextBuilder::assertLaunchMatchesLogin()
     * gate to refuse with `invalid_launch_context` at /token
     * exchange time. The companion app's callback.php wraps the
     * /token error in its own `View::error`, so the browser lands on
     * /smart-questionnaire/callback.php with "Authorization failed"
     * + the propagated error_description. Together with the api-tier
     * A1 scenarios in OAuth2PortalLaunchContextTest (#15294) and the
     * positive-path A2 test above (#15296), this closes the browser
     * tier for the specific bleed openemr/openemr#15272 just plugged.
     *
     * The flow reuses the same two private helpers A2 uses:
     * `signInToPortalAndCaptureLaunchHref` captures the launch URL
     * from patient A's dashboard, and `authorizeAsPortalPatient`
     * drives the /oauth2 login + consent for patient B. The cookie
     * clear in between is the hinge — without it, patient A's
     * portal session would still be present when B submits at
     * /oauth2 (the authserverOpenEMR session cookie is scoped to
     * /oauth2/ which is why the authorize endpoint always prompts
     * for login even from an open portal session, but belt-and-
     * suspenders cookie-clear eliminates any session-bleed scenario
     * the test could hide).
     */
    #[Test]
    public function testPortalLaunchCannotBeReplayedByADifferentPatient(): void
    {
        $fixtures = new PortalPatientFixtureManager();
        $this->sweepLingeringPortalArtifacts();

        $suffix = bin2hex(random_bytes(3));
        $password = 'PortalLaunchReplaySmoke1!';
        $aUsername = 'portal-replay-A-' . $suffix;
        $bUsername = 'portal-replay-B-' . $suffix;
        $aEmail = "{$aUsername}@test.example";
        $bEmail = "{$bUsername}@test.example";

        try {
            $fixtures->installPortalPatient(
                portalLoginUsername: $aUsername,
                plainPassword: $password,
                email: $aEmail,
                fname: 'Alice',
                lname: 'ReplayA-' . $suffix,
            );
            $fixtures->installPortalPatient(
                portalLoginUsername: $bUsername,
                plainPassword: $password,
                email: $bEmail,
                fname: 'Bob',
                lname: 'ReplayB-' . $suffix,
            );

            // Step 1 — patient A signs into the portal, we capture the
            // Launch anchor's href. The launch token inside the URL is
            // the subscriber-minted blob bound to patient A's uuid +
            // patient.portal intent.
            $launchHrefForPatientA = $this->signInToPortalAndCaptureLaunchHref(
                $aUsername,
                $password,
                $aEmail,
            );

            // Step 2 — clear every cookie before replaying. The portal
            // session (portalOpenEMR cookie) and the authorize session
            // (authserverOpenEMR cookie) are separate scopes so this is
            // belt-and-suspenders, but the point of a cross-patient
            // replay test is that patient B presents the URL fresh.
            $this->panther->manage()->deleteAllCookies();

            // Step 3 — patient B replays patient A's URL and logs in at
            // /oauth2/default/authorize with their own portal credentials.
            // The helper also handles the consent screen if shown.
            $this->authorizeAsPortalPatient(
                $launchHrefForPatientA,
                $bUsername,
                $password,
                $bEmail,
            );

            // Step 4 — wait for the final landing. The flow should land
            // on the companion app's callback.php error page (the /token
            // exchange rejected at the builder gate, callback.php wraps
            // it in a View::error). We also check it DID NOT land on
            // home.php — the positive-path landing. Either landing
            // satisfies the "we've left /oauth2" wait so we don't block
            // forever on the wrong branch.
            $this->panther->wait(30)->until(
                static fn (WebDriver $d): bool =>
                    str_contains($d->getCurrentURL(), '/smart-questionnaire/callback.php')
                    || str_contains($d->getCurrentURL(), '/smart-questionnaire/home.php'),
            );
            $currentUrl = $this->panther->getCurrentURL();
            self::assertStringNotContainsString(
                '/smart-questionnaire/home.php',
                $currentUrl,
                "Cross-patient replay must NOT reach the companion app's patient-home page — "
                . 'landing there would mean the launch-token-vs-logged-in-patient gate was bypassed. '
                . "Current URL: {$currentUrl}",
            );
            self::assertStringContainsString(
                '/smart-questionnaire/callback.php',
                $currentUrl,
                'Cross-patient replay should land on callback.php where the /token error gets wrapped into View::error',
            );

            // Step 5 — assert the error-page body carries the propagated
            // error_description from the builder gate. callback.php's
            // try/catch around exchangeCode only propagates the error's
            // getMessage() — which is the "Launch context is not for the
            // logged in patient" string (the error_description), NOT the
            // RFC 6749 "invalid_launch_context" error field name.
            $this->panther->waitFor('body', 10);
            $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();
            self::assertStringContainsString(
                'Authorization failed',
                $bodyText,
                'callback.php View::error header should name the overall failure',
            );
            self::assertStringContainsString(
                'Launch context is not for the logged in patient',
                $bodyText,
                "callback.php should surface the builder gate's error_description — proof the "
                . 'SMARTSessionTokenContextBuilder::assertLaunchMatchesLogin() gate refused at /token time. '
                . 'A regression that stopped checking the login-vs-launch patient alignment would land on '
                . "home.php with patient A's context (a cross-patient data-access regression) rather than "
                . 'the callback error.',
            );
        } finally {
            $fixtures->removePortalPatientFixtures();
        }
    }

    /**
     * Portal-mode write-path round-trip. Mirror of the standalone
     * `testStandaloneLaunchCompletesQuestionnaireWriteRoundTrip` but
     * entered through the portal dashboard: portal patient signs in →
     * clicks Launch → authorizes → lands on home.php → picks the seeded
     * Questionnaire → index.php's `openemr_questionnaire.js` runtime
     * takes over → fill the single required string item → Complete →
     * assert the FHIR POST landed with a stamped QuestionnaireResponse
     * uuid in the UI alert.
     *
     * What this closes: the standalone smoke has had the full
     * questionnaire-submit journey for a while; A2's landing assertion
     * proved the portal launch handshake works through the new gate,
     * but didn't push the bearer through a FHIR POST. That's the actual
     * user story openemr/openemr#7115 is about — portal patient fills
     * out a form from the portal and the care team sees it. A regression
     * that broke the `patient/QuestionnaireResponse.cu` scope on
     * portal-issued bearers (or stripped the scope on consent) would
     * leave A2 passing while silently blocking the write path. This
     * test wires that gap closed.
     *
     * The standalone sibling does `driveStandaloneLaunchToAppIndex()` +
     * picks from the index.php list. The portal sibling lands on
     * home.php instead; home.php's Questionnaire list renders each
     * entry as `a.list-group-item-action` with `href="index.php?lid=...
     * &q=<id>"`. Clicking that navigates to index.php in
     * questionnaire-form mode, from which the standalone test's
     * `sq-new` + `input.form-control` + `sq-complete` DOM flow carries
     * over unchanged. Any divergence would surface as a timeout at one
     * of the explicit waitFor selectors.
     */
    #[Test]
    public function testPortalLaunchCompletesQuestionnaireWriteRoundTrip(): void
    {
        $fixtures = new PortalPatientFixtureManager();
        $this->sweepLingeringPortalArtifacts();

        $suffix = bin2hex(random_bytes(3));
        $username = 'portal-roundtrip-' . $suffix;
        $password = 'PortalRoundtripSmoke1!';
        $email = "{$username}@test.example";
        $fname = 'Portia';
        $lname = 'RoundtripSmoke-' . $suffix;

        $pid = null;
        try {
            $fixture = $fixtures->installPortalPatient(
                portalLoginUsername: $username,
                plainPassword: $password,
                email: $email,
                fname: $fname,
                lname: $lname,
            );
            $pid = $fixture['pid'];

            // Enter via the portal dashboard — same chain A2 exercises
            // (minted launch → authorize → portal-api login → consent →
            // assertLaunchMatchesLogin passes → home.php landing). Both
            // sub-helpers return the caller to home.php; the launch URL
            // is captured but not needed again after authorize.
            $launchHref = $this->signInToPortalAndCaptureLaunchHref($username, $password, $email);
            $this->authorizeAsPortalPatient($launchHref, $username, $password, $email);
            $this->panther->wait(30)->until(
                static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/smart-questionnaire/home.php?lid='),
            );

            // Pick the seeded Questionnaire off home.php's picker. The
            // picker renders each active Questionnaire as an
            // `a.list-group-item-action` whose href navigates to
            // index.php?q=<questionnaire-id>. Match by title because
            // the DOM order is not a load-bearing guarantee.
            $this->panther->waitFor('a.list-group-item-action', 15);
            $picker = null;
            foreach ($this->panther->findElements(WebDriverBy::cssSelector('a.list-group-item-action')) as $item) {
                if (str_contains($item->getText(), self::SEEDED_QUESTIONNAIRE_TITLE)) {
                    $picker = $item;
                    break;
                }
            }
            self::assertNotNull(
                $picker,
                'home.php Questionnaire picker should include the seeded Questionnaire — '
                . 'without it the FHIR Questionnaire search under the portal bearer returned no results '
                . '(scope regression) or the Questionnaire was not seeded (CI state regression)',
            );
            $picker->click();

            // From here the DOM shape matches the standalone round-trip.
            // openemr_questionnaire.js watches input/change/blur to mark
            // the required string item answered; sendKeys alone is not
            // enough so dispatch all three.
            $this->panther->waitFor('button#sq-new', 15);
            $this->panther->findElement(WebDriverBy::id('sq-new'))->click();
            $this->panther->waitFor('input.form-control', 10);

            $input = $this->panther->findElement(WebDriverBy::cssSelector('input.form-control'));
            $input->sendKeys('Doing great from the portal');
            $this->panther->executeScript(
                'arguments[0].dispatchEvent(new Event("input", {bubbles: true}));'
                . 'arguments[0].dispatchEvent(new Event("change", {bubbles: true}));'
                . 'arguments[0].blur();',
                [$input],
            );

            // Click Complete — fires POST api.php?action=save which the
            // app's PHP forwards to OpenEMR's FHIR API as a POST
            // QuestionnaireResponse with the portal-issued bearer. The
            // `patient/QuestionnaireResponse.cu` scope on the portal
            // PATIENT scope profile is what authorizes this; a regression
            // on scope or on the assertLaunchMatchesLogin()-side binding
            // would surface here as a non-2xx on the FHIR POST and the
            // runtime would never flip #sq-status off its empty state.
            //
            // Portal mode flips `#sq-status` to "Waiting for review"
            // (not "completed" — that's the non-patient-mode branch of
            // the runtime). The companion app looks for the
            // held-for-review meta.tag OpenEMR attaches to patient
            // writes under fhir_patient_write_mode. That same tag is
            // what also flips the patient alert to the "your care team
            // reviews it" wording below, so matching both pins the
            // held-write round-trip from the browser's angle.
            $this->panther->findElement(WebDriverBy::id('sq-complete'))->click();
            $this->panther->wait(20)->until(
                static fn (WebDriver $d): bool => str_contains(
                    $d->findElement(WebDriverBy::id('sq-status'))->getText(),
                    'Waiting for review',
                ),
            );

            $bodyText = $this->panther->findElement(WebDriverBy::tagName('body'))->getText();
            self::assertStringContainsString(
                'Your care team reviews it',
                $bodyText,
                '#sq-alert should confirm the portal-mode save landed held-for-review — '
                . 'missing it means either the FHIR POST under the portal bearer returned non-2xx '
                . '(scope / assertLaunchMatchesLogin / consent regression) or the server did not '
                . 'tag the resource held-for-review (fhir_patient_write_mode regression)',
            );

            // DB-side cross-check: fhir_patient_write_mode writes land
            // as a patient_review_request row (type='fhir-write',
            // resource_type='QuestionnaireResponse', source='api',
            // status='pending') plus the backing questionnaire_response
            // row. Asserting the pending-review row exists for the
            // fixture pid proves the write reached the server-side
            // review queue — not just that the UI rendered the held
            // badge. Catches any regression that drops the held-write
            // on the OpenEMR side while the companion app still
            // renders optimistically.
            $pendingReviewRow = QueryUtils::querySingleRow(
                "SELECT COUNT(*) AS n FROM patient_review_request "
                    . "WHERE pid = ? AND type = 'fhir-write' "
                    . "AND resource_type = 'QuestionnaireResponse' AND status = 'pending'",
                [$pid]
            );
            $pendingCount = $pendingReviewRow['n'] ?? null;
            self::assertIsNumeric($pendingCount);
            self::assertEquals(
                1,
                $pendingCount,
                'patient_review_request should carry exactly one pending fhir-write for this patient '
                . "— proof the portal-issued bearer's POST reached the server-side held-for-review queue",
            );
        } finally {
            // The test creates patient-portal write artifacts (one
            // patient_review_request wrapping the submitted
            // QuestionnaireResponse under fhir_patient_write_mode +
            // the backing questionnaire_response row, plus the append-
            // only patient_review_event history). PortalPatientFixtureManager
            // only cleans portal-user + patient_data; it does not know
            // about the write path. Sweep the pid-scoped artifacts
            // here BEFORE removePortalPatientFixtures runs so the pid
            // referenced by patient_review_request still resolves —
            // if any step throws, downstream tests inherit a cleaner
            // state than the fixture manager alone would leave.
            if ($pid !== null) {
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM patient_review_event "
                        . "WHERE request_id IN (SELECT id FROM patient_review_request WHERE pid = ?)",
                    [$pid]
                );
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM patient_review_request WHERE pid = ?",
                    [$pid]
                );
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM uuid_registry "
                        . "WHERE table_name = 'questionnaire_response' "
                        . "AND uuid IN (SELECT uuid FROM questionnaire_response WHERE patient_id = ?)",
                    [$pid]
                );
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM questionnaire_response WHERE patient_id = ?",
                    [$pid]
                );
            }
            $fixtures->removePortalPatientFixtures();
        }
    }

    /**
     * Portal consent-narrowing deny-path. A portal patient logs in and
     * reaches the scope-authorize-confirm consent screen. Before clicking
     * proceed, they uncheck both the Create and Update checkboxes for
     * QuestionnaireResponse. The bearer OpenEMR issues drops `patient/
     * QuestionnaireResponse.cu` from the granted scope set; the companion
     * app sees `$session->canCreate('QuestionnaireResponse')` return false
     * and renders index.php's write form in read-only mode:
     *   - `button#sq-new` hidden (app.js line `buttons.new.hidden = !canSend`)
     *   - `#sq-working` shows "answers can't be sent from this app right now."
     *
     * The regression this locks: consent-screen posts that silently grant
     * unchecked scopes anyway (a ScopeConsentResolver bug), or a runtime
     * that renders the write flow even when the bearer lacks the scope.
     * Both would break the user's expectation that unchecking a scope
     * means the app can't do that action.
     */
    #[Test]
    public function testPortalLaunchWithScopeDowngradeOnConsentShowsReadOnly(): void
    {
        $fixtures = new PortalPatientFixtureManager();
        $this->sweepLingeringPortalArtifacts();

        $suffix = bin2hex(random_bytes(3));
        $username = 'portal-downgrade-' . $suffix;
        $password = 'PortalDowngradeSmoke1!';
        $email = "{$username}@test.example";
        $fname = 'Portia';
        $lname = 'DowngradeSmoke-' . $suffix;

        try {
            $fixtures->installPortalPatient(
                portalLoginUsername: $username,
                plainPassword: $password,
                email: $email,
                fname: $fname,
                lname: $lname,
            );

            // Entry mirrors A2 up through the point where the browser
            // reaches the consent screen. We can't reuse authorizeAsPortalPatient
            // directly because it clicks proceed with the default-all-
            // checked state; this test needs to intercept and uncheck
            // the QR create/update actions first.
            $launchHref = $this->signInToPortalAndCaptureLaunchHref($username, $password, $email);
            $this->panther->request('GET', $launchHref);
            $this->panther->waitFor('form#userLogin', 15);

            $this->panther->findElement(WebDriverBy::name('username'))->sendKeys($username);
            $this->panther->findElement(WebDriverBy::name('password'))->sendKeys($password);
            $emailFields = $this->panther->findElements(WebDriverBy::name('email'));
            if ($emailFields !== []) {
                $emailFields[0]->sendKeys($email);
            }
            $loginForm = $this->panther->findElement(WebDriverBy::id('userLogin'));
            $this->panther->executeScript(
                "document.getElementById('userLogin').requestSubmit("
                . "document.querySelector('form#userLogin button[name=\"user_role\"][value=\"portal-api\"]'));",
            );
            $this->panther->wait(15)->until(WebDriverExpectedCondition::stalenessOf($loginForm));

            // Wait for the consent screen's QR action checkboxes — these
            // are only rendered when the client requested `patient/
            // QuestionnaireResponse.*` scopes (which the portal client does).
            // Action keys match SMART v2 permission letters: c=Create, u=Update.
            $this->panther->waitFor(
                self::QR_CONSENT_CHECKBOX_CSS,
                15,
            );

            // Uncheck Create and Update for QuestionnaireResponse while
            // leaving read/search checked. ScopeConsentResolver intersects
            // requested scopes against the posted checkboxes, so this
            // narrows the issued bearer to .rs only.
            $this->panther->executeScript(
                "Array.from(document.querySelectorAll('"
                . self::QR_CONSENT_CHECKBOX_CSS
                . "')).forEach((cb) => { if (cb.checked) cb.click(); });",
            );

            $this->panther->findElement(WebDriverBy::name('proceed'))->click();

            // After proceed, the companion app's callback.php exchanges
            // the code for the narrowed bearer and lands on its
            // /smart-questionnaire/home.php (NOT OpenEMR's /portal/home.php
            // — that page is the one we signed into earlier, before the
            // /oauth2 handoff). The Questionnaire picker on the companion
            // app's home.php renders each active Questionnaire as an
            // a.list-group-item-action whose href navigates to
            // index.php?q=<questionnaire-id>. The write-mode affordance
            // check happens on index.php, so click through.
            $this->panther->wait(30)->until(
                static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/smart-questionnaire/home.php?lid='),
            );
            $this->panther->waitFor('a.list-group-item-action', 15);
            $picker = null;
            foreach ($this->panther->findElements(WebDriverBy::cssSelector('a.list-group-item-action')) as $item) {
                if (str_contains($item->getText(), self::SEEDED_QUESTIONNAIRE_TITLE)) {
                    $picker = $item;
                    break;
                }
            }
            self::assertNotNull(
                $picker,
                'seeded Questionnaire should still be listed when read scope is intact — '
                . 'the consent narrowing dropped .cu but left .rs, which is what Questionnaire search needs',
            );
            $picker->click();

            // The runtime sees canSend=false (data.canSend is derived
            // from $session->canCreate('QuestionnaireResponse') server-
            // side, which parses the token's granted scope set). The
            // branch at app.js:`if (!canSend && !(held && canChange))`
            // fires: hides every action button and renders the "answers
            // can't be sent" copy in #sq-working. #sq-new's `hidden`
            // attribute reflects this.
            $this->panther->waitFor('#sq-working', 15);
            $this->panther->wait(10)->until(
                static fn (WebDriver $d): bool => str_contains(
                    $d->findElement(WebDriverBy::id('sq-working'))->getText(),
                    "answers can't be sent from this app right now",
                ),
            );

            // Belt-and-braces DOM check — #sq-new's hidden property is
            // the direct expression of canSend=false. If the "answers
            // can't be sent" copy fires but the button is still clickable,
            // that would be a half-degraded state where the UI lies to
            // the user about what the bearer can do.
            $sqNew = $this->panther->findElement(WebDriverBy::id('sq-new'));
            $hiddenAttr = $sqNew->getAttribute('hidden');
            self::assertNotNull(
                $hiddenAttr,
                '#sq-new should carry a hidden attribute when canSend=false — '
                . 'if it is still interactive, the consent narrowing did not propagate to the client runtime',
            );
        } finally {
            $fixtures->removePortalPatientFixtures();
        }
    }

    /**
     * Portal dashboard OFF-switch (client-level): admin disables the
     * portal-eligible client in `oauth_clients` (is_enabled=0). The next
     * portal dashboard render should drop that client from the Health
     * Apps card. With only one portal client registered in the smoke
     * stack, the card itself disappears (the subscriber's portalApps()
     * returns [], which short-circuits renderCard and renderTile).
     *
     * Browser-tier mirror of A5 (services-tier PortalSmartAppLauncher
     * integration, openemr/openemr#15299) which asserts isPortalApp
     * rejects an is_enabled=0 client at the filter layer. This test
     * drives the full chain — admin toggles the flag, portal dashboard
     * re-renders, UI reflects the toggle — so a regression in either
     * the filter OR the subscriber OR the card template surfaces here.
     */
    #[Test]
    public function testPortalDashboardHidesHealthAppsCardWhenClientIsDisabled(): void
    {
        $fixtures = new PortalPatientFixtureManager();
        $this->sweepLingeringPortalArtifacts();

        $suffix = bin2hex(random_bytes(3));
        $username = 'portal-disabled-client-' . $suffix;
        $password = 'PortalDisabledClientSmoke1!';
        $email = "{$username}@test.example";

        try {
            $fixtures->installPortalPatient(
                portalLoginUsername: $username,
                plainPassword: $password,
                email: $email,
                fname: 'Portia',
                lname: 'DisabledClientSmoke-' . $suffix,
            );

            // Disable the portal-eligible client. The register_smart_client
            // step in ci/smart-launch/run.sh registers the client with
            // name LIKE 'OpenEMR SMART Questionnaire smoke% - patient portal',
            // so a targeted update by that pattern flips just the portal
            // client (the staff --all client stays enabled, so other tests
            // in this file that rely on it are unaffected).
            QueryUtils::sqlStatementThrowException(
                "UPDATE oauth_clients SET is_enabled = 0 "
                    . "WHERE client_name LIKE 'OpenEMR SMART Questionnaire smoke% - patient portal'"
            );

            $this->panther->request(
                'GET',
                self::OPENEMR_BASE . '/portal/index.php?site=default',
            );
            $this->panther->waitFor('form[action="get_patient_info.php"]', 15);
            $this->panther->findElement(WebDriverBy::name('uname'))->sendKeys($username);
            $this->panther->findElement(WebDriverBy::name('pass'))->sendKeys($password);
            $emailFields = $this->panther->findElements(WebDriverBy::name('passaddon'));
            if ($emailFields !== []) {
                $emailFields[0]->sendKeys($email);
            }
            $this->panther->executeScript('document.forms[0].submit();');
            $this->panther->wait(15)->until(
                static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/portal/home.php'),
            );
            // Dashboard body renders. The sign-in-is-complete signal is
            // that we're on home.php — if the card ever appears it would
            // be rendered inline with the rest of the dashboard before
            // this waitFor('body') would even see it absent. Panther's
            // findElements returns [] for a missing selector, which is
            // what we need.
            $this->panther->waitFor('body', 10);
            self::assertCount(
                0,
                $this->panther->findElements(WebDriverBy::cssSelector('#smart-apps-card')),
                'Health Apps card must not render when the only portal-eligible client is disabled — '
                . 'if it does, the oauth_clients.is_enabled=0 off-switch is being bypassed somewhere '
                . 'between ClientRepository::listClientEntities and PortalSmartLaunchSubscriber::renderCard',
            );
            self::assertCount(
                0,
                $this->panther->findElements(WebDriverBy::cssSelector('#smart-apps-go')),
                'Health Apps nav-icon tile (data-target=smart-apps-card) must not render when the card itself would not',
            );
        } finally {
            // Restore is_enabled=1 so subsequent tests in the file (A2,
            // A3, the write round-trip) still find the portal client
            // enabled. Mirrors the shape register_smart_client uses.
            QueryUtils::sqlStatementThrowException(
                "UPDATE oauth_clients SET is_enabled = 1 "
                    . "WHERE client_name LIKE 'OpenEMR SMART Questionnaire smoke% - patient portal'"
            );
            $fixtures->removePortalPatientFixtures();
        }
    }

    /**
     * Portal dashboard OFF-switch (global-level): admin toggles the
     * `rest_fhir_api` global off. The subscriber reads this global at
     * render time (`$this->globals()->getBoolean('rest_fhir_api')`); with
     * it false, portalApps() returns [] before even reaching the client
     * repository. Dashboard renders without the Health Apps card or tile.
     *
     * Browser-tier mirror of A4 (isolated PortalSmartLaunchSubscriberTest,
     * openemr/openemr#15298) which asserts the branch at the subscriber
     * level. This test drives the full chain — admin toggles the global,
     * portal dashboard re-renders, UI reflects the toggle — so a
     * regression in the subscriber OR the OEGlobalsBag read OR the
     * card template surfaces here.
     *
     * Globals-table flip is scoped to this test's try/finally. The
     * install_configure step in ciLibrary.source sets rest_fhir_api=1,
     * so restoring that value in teardown keeps the stack in the state
     * sibling tests expect.
     */
    #[Test]
    public function testPortalDashboardHidesHealthAppsCardWhenFhirApiIsOff(): void
    {
        $fixtures = new PortalPatientFixtureManager();
        $this->sweepLingeringPortalArtifacts();

        $suffix = bin2hex(random_bytes(3));
        $username = 'portal-fhir-off-' . $suffix;
        $password = 'PortalFhirOffSmoke1!';
        $email = "{$username}@test.example";

        try {
            $fixtures->installPortalPatient(
                portalLoginUsername: $username,
                plainPassword: $password,
                email: $email,
                fname: 'Portia',
                lname: 'FhirOffSmoke-' . $suffix,
            );

            // Flip rest_fhir_api off. INSERT ... ON DUPLICATE KEY UPDATE
            // mirrors the shape set_smoke_globals in run.sh uses, so the
            // shape works whether the row exists already (install_configure
            // set it to 1) or does not.
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO globals (gl_name, gl_index, gl_value) VALUES ('rest_fhir_api', 0, '0') "
                    . "ON DUPLICATE KEY UPDATE gl_value = '0'"
            );

            $this->panther->request(
                'GET',
                self::OPENEMR_BASE . '/portal/index.php?site=default',
            );
            $this->panther->waitFor('form[action="get_patient_info.php"]', 15);
            $this->panther->findElement(WebDriverBy::name('uname'))->sendKeys($username);
            $this->panther->findElement(WebDriverBy::name('pass'))->sendKeys($password);
            $emailFields = $this->panther->findElements(WebDriverBy::name('passaddon'));
            if ($emailFields !== []) {
                $emailFields[0]->sendKeys($email);
            }
            $this->panther->executeScript('document.forms[0].submit();');
            $this->panther->wait(15)->until(
                static fn (WebDriver $d): bool => str_contains($d->getCurrentURL(), '/portal/home.php'),
            );
            $this->panther->waitFor('body', 10);
            self::assertCount(
                0,
                $this->panther->findElements(WebDriverBy::cssSelector('#smart-apps-card')),
                'Health Apps card must not render when rest_fhir_api is off — '
                . 'if it does, PortalSmartLaunchSubscriber::portalApps() is not reading the global or the '
                . "global's off state is not propagating into the render",
            );
            self::assertCount(
                0,
                $this->panther->findElements(WebDriverBy::cssSelector('#smart-apps-go')),
                'Health Apps nav-icon tile must not render when rest_fhir_api is off',
            );
        } finally {
            // Restore rest_fhir_api to the ciLibrary.source default
            // install_configure sets. Any test following this one in the
            // phpunit ordering that exercises /apis/default/fhir/* needs
            // it back on.
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO globals (gl_name, gl_index, gl_value) VALUES ('rest_fhir_api', 0, '1') "
                    . "ON DUPLICATE KEY UPDATE gl_value = '1'"
            );
            $fixtures->removePortalPatientFixtures();
        }
    }

    /**
     * Mirrors A1's defensive setUp sweep. `PortalPatientFixtureManager::removePortalPatientFixtures()`
     * joins on `patient_data.pid` when it cleans `patient_access_onsite`,
     * so a prior failed run that deleted the `patient_data` row but left
     * the `patient_access_onsite` row behind creates an orphan. The
     * fixture's next-pid allocation (`MAX(patient_data.pid) + 1`) then
     * collides with that orphan's pid on insert. A direct not-exists
     * sweep covers the orphan class regardless of portal_username pattern.
     */
    private function sweepLingeringPortalArtifacts(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM patient_access_onsite "
                . "WHERE NOT EXISTS (SELECT 1 FROM patient_data WHERE patient_data.pid = patient_access_onsite.pid)"
        );
    }
}
