<?php

/**
 * Render Twig templates with known parameters and compare output to fixtures.
 *
 * The compilation test (TwigTemplateCompilationTest) verifies that every
 * template parses and references valid filters/functions, but never renders
 * templates with actual data. This test fills that gap: it renders real
 * templates with fixture data and asserts the full HTML output matches
 * an expected file, catching structural bugs like wrong attributes, missing
 * prefixes, or broken escaping.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Isolated\Common\Twig;

use OpenEMR\Appointment\VisitList\VisitListForm;
use OpenEMR\Billing\EraPosting\ClaimPayment;
use OpenEMR\Billing\EraWorklist\InsuranceCompanyOption;
use OpenEMR\Billing\PayerClaimNumber;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusInquiry;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusLine;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusPartner;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusPerson;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusTarget;
use OpenEMR\Billing\Statement\InvoiceStatementHistory;
use OpenEMR\Billing\Statement\StatementLogEntry;
use OpenEMR\Common\DirectMessaging\DirectMessageLogRecord;
use OpenEMR\Common\DirectMessaging\DirectMessageLogStatus;
use OpenEMR\Common\DirectMessaging\DirectMessageType;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Controllers\Interface\Billing\ClaimStatusController;
use OpenEMR\Controllers\Interface\Billing\EraWorklistController;
use OpenEMR\Controllers\Interface\PatientFile\Assessment\AssessmentDashboardController;
use OpenEMR\Controllers\Interface\PatientFile\Assessment\AssessmentWorkspaceController;
use OpenEMR\Controllers\Interface\Reports\DirectMessageLogController;
use OpenEMR\Controllers\Interface\Super\QuestionnaireAvailability\PostOutcome;
use OpenEMR\Controllers\Interface\Super\QuestionnaireAvailabilityController;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Menu\BaseMenuItem;
use OpenEMR\Patient\Cards\PrescriptionCardRow;
use OpenEMR\PostCalendar\PostCalendarTwigExtension;
use OpenEMR\Services\Globals\CollapsedSections;
use OpenEMR\Services\NativeQuestionnaireResponseProcessor;
use OpenEMR\Services\Patient\DuplicatePatientColumn;
use OpenEMR\Services\Patient\DuplicatePatientGroup;
use OpenEMR\Services\Patient\DuplicatePatientRow;
use OpenEMR\Services\Patient\PatientMergeResult;
use OpenEMR\Services\PatientFinder\PatientFinderFontSize;
use OpenEMR\Tabs\PatientNameDisplay;
use OpenEMR\Task\TaskNoteEntry;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Task\TaskSummary;
use OpenEMR\Tests\Isolated\Controllers\Interface\Billing\EraWorklistRows;
use OpenEMR\Tests\Isolated\Controllers\Interface\PatientFile\Assessment\AssessmentDashboardControllerTest;
use OpenEMR\Tests\Isolated\Controllers\Interface\PatientFile\Assessment\FakeAssessmentStore;
use OpenEMR\Tests\Isolated\Controllers\Interface\Super\FakeAvailabilityLookups;
use OpenEMR\Tests\Isolated\Controllers\Interface\Super\FakeAvailabilityService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

#[Group('isolated')]
#[Group('twig')]
final class TwigTemplateRenderTest extends TestCase
{
    private static ?Environment $twig = null;

    /**
     * The rendering globals as they were before this class first touched them.
     *
     * Captured at the first mutation rather than in setUpBeforeClass(), because PHPUnit resolves
     * data providers before any class fixture runs and this provider has to set them to build the
     * duplicate-report columns.
     *
     * @var array<string, array{present: bool, value: mixed}>|null
     */
    private static ?array $globalsSnapshot = null;

    /** Mirrors DuplicatePatientService::HIGHLIGHT_THRESHOLD; kept local so fixtures stay stable. */
    private const HIGHLIGHT = 17;

    /**
     * Stand-in for the release value version.php assigns to v_js_includes.
     *
     * Pinned so fixtures render a stable cache-buster: a template that drops
     * `?v={{ assetVersion|attr_url }}` shows up as a fixture diff rather than
     * rendering an empty `?v=` that asserts nothing.
     */
    private const ASSET_VERSION = 82;

    protected function setUp(): void
    {
        self::applyRenderingGlobals();
        self::applyAssetVersion();
    }

    /**
     * PHPUnit runs these tests in the same process as everything else, so the globals this class
     * needs must not outlive it.
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$globalsSnapshot === null) {
            return;
        }

        $globals = OEGlobalsBag::getInstance();
        foreach (self::$globalsSnapshot as $key => $original) {
            if ($original['present']) {
                $globals->set($key, $original['value']);
                continue;
            }
            $globals->remove($key);
            // The singleton reads $GLOBALS as its source of truth, so restoring a key to "absent"
            // has to clear it there too -- remove() alone only empties the bag's own array.
            unset($GLOBALS[$key]);
        }

        self::$globalsSnapshot = null;
        self::$twig = null;
    }

    /**
     * Set the globals rendering needs, remembering what they were the first time round.
     *
     * fileroot and date_display_format keep any value the surrounding suite already established;
     * disable_translation is forced so xl() returns the source string and xlt()/xla() apply only
     * escaping, rather than reaching for the translation tables.
     */
    private static function applyRenderingGlobals(): void
    {
        $globals = OEGlobalsBag::getInstance();

        if (self::$globalsSnapshot === null) {
            self::$globalsSnapshot = [];
            foreach (['fileroot', 'date_display_format', 'disable_translation', 'v_js_includes'] as $key) {
                self::$globalsSnapshot[$key] = [
                    'present' => $globals->has($key),
                    'value' => $globals->get($key),
                ];
            }
        }

        if (!$globals->has('fileroot')) {
            $globals->set('fileroot', self::fileroot());
        }
        if (!$globals->has('date_display_format')) {
            $globals->set('date_display_format', 0);
        }
        $globals->set('disable_translation', true);
    }

    /**
     * Pin the asset cache-buster to ASSET_VERSION.
     *
     * Deliberately not folded into applyRenderingGlobals(): renderCaseProvider() calls that, and
     * PHPUnit resolves every data provider before any test runs, so setting v_js_includes there
     * pins it for the whole process before this class's tests -- and before unrelated ones.
     * TwigExtensionIsolatedTest::testGetGlobals asserts assetVersion is null and would fail.
     * applyRenderingGlobals() still snapshots the key, so tearDownAfterClass restores it.
     */
    private static function applyAssetVersion(): void
    {
        OEGlobalsBag::getInstance()->set('v_js_includes', self::ASSET_VERSION);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[Test]
    #[DataProvider('renderCaseProvider')]
    public function templateRendersExpectedOutput(string $templateName, array $parameters, string $fixturePath): void
    {
        $twig = self::twigEnvironment();
        // Normalize immediately so fixtures and comparisons use the same form.
        // Twig's block processing leaves trailing whitespace on empty lines;
        // stripping it here keeps fixture files clean for pre-commit hooks.
        $rendered = self::normalizeTrailingWhitespace(
            $twig->render($templateName, $parameters)
        );

        // @codeCoverageIgnoreStart
        if (getenv('UPDATE_FIXTURES') === '1') {
            file_put_contents($fixturePath, $rendered);
            self::markTestSkipped("Fixture updated: $fixturePath");
        }
        // @codeCoverageIgnoreEnd

        $expected = file_get_contents($fixturePath);
        self::assertIsString($expected, "Failed to read fixture: $fixturePath");
        self::assertSame(
            $expected,
            $rendered,
            "Rendered output does not match fixture: $fixturePath\n"
            . "If you modified this template, update fixtures with: composer update-twig-fixtures\n"
            . "Review the changes with `git diff` before committing."
        );
    }

    #[Test]
    public function serviceIntervalRetainsOnlyTheEnteredHoursAsAnEscapedAttribute(): void
    {
        $twig = self::twigEnvironment();
        $template = 'interface/faxsms/service_interval.html.twig';
        self::assertStringContainsString('value="2"', $twig->render($template, ['period' => '2']));
        self::assertStringContainsString('value=""', $twig->render($template, ['period' => '']));
        self::assertStringContainsString('value="2&quot; data-extra=&quot;x"', $twig->render($template, ['period' => '2" data-extra="x']));
    }

    /**
     * Provide [templateName, parameters, fixturePath] for each render test case.
     *
     * To add a new test case:
     * 1. Add a yield below with the template name, parameters, and fixture path.
     * 2. Generate the expected output file:
     *    composer update-twig-fixtures
     * 3. Review the generated fixture with `git diff` and commit it.
     *
     * @return iterable<string, array{string, array<string, mixed>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function renderCaseProvider(): iterable
    {
        // Data providers run before setUp(), and building the duplicate-report columns calls xl().
        // Without this, xl() reaches for the translation tables and fails in an isolated run.
        self::applyRenderingGlobals();

        $fixtureDir = __DIR__ . '/fixtures/render';

        $officeNote = [
            'timestamp' => '12/14/2026 9:15 am',
            'user' => 'Smith & Jones',
            'body' => "First <line>\nSecond & last",
        ];
        yield 'office note compact card' => [
            'office_notes/card.html.twig',
            $officeNote,
            $fixtureDir . '/office-note-card.html',
        ];
        yield 'office note table cells' => [
            'office_notes/cells.html.twig',
            $officeNote,
            $fixtureDir . '/office-note-cells.html',
        ];
        yield 'office note edit field' => [
            'office_notes/edit_body.html.twig',
            ['body' => "First </textarea>\nLast"],
            $fixtureDir . '/office-note-edit-body.html',
        ];

        yield 'portal/partial/_nav_icon local link (defaults)' => [
            'portal/partial/_nav_icon.html.twig',
            [
                'id'      => 'test-nav',
                'url'     => 'testSection',
                'navText' => 'Test Nav',
                'icon'    => 'home',
            ],
            $fixtureDir . '/nav-icon-local-link.html',
        ];

        yield 'portal/partial/_nav_icon external link' => [
            'portal/partial/_nav_icon.html.twig',
            [
                'id'        => 'test-nav',
                'url'       => 'https://example.com',
                'navText'   => 'External',
                'icon'      => 'globe',
                'localLink' => false,
            ],
            $fixtureDir . '/nav-icon-external-link.html',
        ];

        // Menu item attribute values are quoted, so a space or quote in one cannot add another attribute.
        yield 'oemr_ui tab_row_controls primary menu with attributes' => [
            'oemr_ui/page_heading/partials/tab_row_controls.html.twig',
            [
                'primaryMenu' => [
                    new BaseMenuItem([
                        'id' => '#summary',
                        'displayText' => 'Summary',
                        'attributes' => [
                            'data-section' => 'a b onmouseover=alert(1)',
                            'title' => 'Say "hi"',
                            'href' => 'javascript:alert(1)',
                        ],
                    ]),
                ],
                'buttonList' => [],
                'titleNavContent' => '',
            ],
            $fixtureDir . '/tab-row-controls-primary-menu.html',
        ];

        // Task text is what staff and API clients typed: it is shown as text, markup and all.
        yield 'carecoordination/not_imported with markup in a file name' => [
            'carecoordination/not_imported.html.twig',
            [
                'documents' => [
                    ['document_id' => 7, 'name' => '<b>old</b>.xml', 'date' => '', 'type' => 'CCD'],
                    ['document_id' => 8, 'name' => 'broken.xml', 'date' => '', 'type' => null],
                ],
                'viewUrl' => '/base/documents/documents/retrieve/',
            ],
            $fixtureDir . '/carecoordination-not-imported.html',
        ];
        yield 'tasks/task_history with markup in a note' => [
            'tasks/task_history.html.twig',
            [
                'entries' => [
                    new TaskNoteEntry(new \DateTimeImmutable('2026-12-06 09:30:00'), 'note', null, null, "<img src=x onerror=alert(1)>\nsecond line", 'Ada'),
                ],
            ],
            $fixtureDir . '/task-history-note-markup.html',
        ];

        yield 'oauth2/ehr-launch-autosubmit' => [
            'oauth2/ehr-launch-autosubmit.html.twig',
            [
                'endpoint' => '/oauth2/launch',
            ],
            $fixtureDir . '/ehr-launch-autosubmit.html',
        ];

        // SMART apps card (portal dashboard Health Apps list). The template
        // escaping matters: app.url runs through |attr and app.name through
        // |text because both come from admin-registered DCR data that could
        // carry quotes/HTML. target="_blank" on the Launch link pairs with
        // rel="noopener noreferrer" to block tabnapping. The three cases
        // below pin: the empty-list structural shape, a single safe app,
        // and a multi-app case whose inputs carry quotes + angle brackets
        // so a regression on either filter surfaces in the fixture diff.

        yield 'portal/partial/cards/_smart_apps_card empty apps list' => [
            'portal/partial/cards/_smart_apps_card.html.twig',
            [
                'id' => 'smart-apps-card',
                'apps' => [],
            ],
            $fixtureDir . '/smart-apps-card-empty.html',
        ];

        yield 'portal/partial/cards/_smart_apps_card single app' => [
            'portal/partial/cards/_smart_apps_card.html.twig',
            [
                'id' => 'smart-apps-card',
                'apps' => [
                    ['name' => 'Visit Prep', 'url' => 'https://app.example/launch.php?mode=portal&launch=abc'],
                ],
            ],
            $fixtureDir . '/smart-apps-card-single.html',
        ];

        yield 'portal/partial/cards/_smart_apps_card multiple apps with escaping' => [
            'portal/partial/cards/_smart_apps_card.html.twig',
            [
                'id' => 'smart-apps-card',
                'apps' => [
                    // Plain app.
                    ['name' => 'Visit Prep', 'url' => 'https://app.example/launch.php?mode=portal&launch=abc'],
                    // Quotes + angle brackets in the name so a regression on |text surfaces.
                    ['name' => 'Smart "Questionnaire" <app>', 'url' => 'https://q.example/launch.php?mode=portal&launch=xyz'],
                    // Quotes in the URL so a regression on |attr surfaces.
                    ['name' => 'Third app', 'url' => 'https://app.example/launch.php?mode=portal&launch="abc"'],
                ],
            ],
            $fixtureDir . '/smart-apps-card-multiple.html',
        ];

        yield 'portal/login/autologin pin required' => [
            'portal/login/autologin.html.twig',
            [
                'pagetitle'              => 'Telehealth Login',
                'images_static_relative' => '/public/images',
                'pin_required'           => 1,
                'action'                 => '/portal/autologin',
                'csrf_token'             => 'test-csrf-token',
                'service_auth'           => 'test-auth-value',
            ],
            $fixtureDir . '/autologin-pin-required.html',
        ];

        yield 'portal/login/autologin no pin' => [
            'portal/login/autologin.html.twig',
            [
                'pagetitle'              => 'Telehealth Login',
                'images_static_relative' => '/public/images',
                'pin_required'           => false,
                'action'                 => '/portal/autologin',
                'csrf_token'             => 'test-csrf-token',
                'service_auth'           => 'test-auth-value',
            ],
            $fixtureDir . '/autologin-no-pin.html',
        ];

        // Appointments card test cases - verify display flag behavior
        // When user lacks permission, demographics.php doesn't render the card at all.
        // These tests verify the template correctly handles the display flags.

        yield 'message sender cell' => [
            'patient/partials/message_sender.html.twig',
            ['sender' => 'Smith <Admin> & Co'],
            $fixtureDir . '/message-sender.html',
        ];

        yield 'patient/card/appointments all sections hidden' => [
            'patient/card/appointments.html.twig',
            [
                'title'               => 'Appointments',
                'id'                  => 'appointments_ps_expand',
                'initiallyCollapsed'  => false,
                'btnLabel'            => 'Add',
                'btnLink'             => 'return newEvt()',
                'linkMethod'          => 'javascript',
                'appts'               => [],
                'recurrAppts'         => [],
                'pastAppts'           => [],
                'displayAppts'        => false,
                'displayRecurrAppts'  => false,
                'displayPastAppts'    => false,
                'extraApptDate'       => '',
                'therapyGroupCategories' => [],
                'auth'                => false,
                'resNotNull'          => false,
            ],
            $fixtureDir . '/appointments-all-hidden.html',
        ];

        yield 'patient/card/appointments future only with empty list' => [
            'patient/card/appointments.html.twig',
            [
                'title'               => 'Appointments',
                'id'                  => 'appointments_ps_expand',
                'initiallyCollapsed'  => false,
                'btnLabel'            => 'Add',
                'btnLink'             => 'return newEvt()',
                'linkMethod'          => 'javascript',
                'appts'               => [],
                'recurrAppts'         => [],
                'pastAppts'           => [],
                'displayAppts'        => true,
                'displayRecurrAppts'  => false,
                'displayPastAppts'    => false,
                'extraApptDate'       => '',
                'therapyGroupCategories' => [],
                'auth'                => true,
                'resNotNull'          => true,
            ],
            $fixtureDir . '/appointments-future-empty.html',
        ];

        // The dashboard preference/care-team cards render the Edit pencil with
        // linkMethod 'javascript': the href stays '#' and the expression goes
        // in an onclick. A literal 'javascript:' href would be stripped to '#'
        // by |safe_href and lose the behavior entirely.
        yield 'patient/card/appointments edit button via javascript linkMethod' => [
            'patient/card/appointments.html.twig',
            [
                'title'               => 'Appointments',
                'id'                  => 'appointments_ps_expand',
                'initiallyCollapsed'  => false,
                'btnLabel'            => 'Edit',
                'btnClass'            => 'js-card-toggle-edit',
                'btnLink'             => 'event.preventDefault();',
                'linkMethod'          => 'javascript',
                'appts'               => [],
                'recurrAppts'         => [],
                'pastAppts'           => [],
                'displayAppts'        => false,
                'displayRecurrAppts'  => false,
                'displayPastAppts'    => false,
                'extraApptDate'       => '',
                'therapyGroupCategories' => [],
                'auth'                => true,
                'resNotNull'          => false,
            ],
            $fixtureDir . '/appointments-edit-javascript-link.html',
        ];

        // Calendar render cases — see CalendarRenderDataBuilder for the
        // shape each template iterates. Print views are tested with empty
        // events; the per-event content path is unit-covered by
        // CalendarRenderDataBuilderTest. Screen views are tested with
        // empty events because their per-event decoration runs through
        // dateformat() (DB-dependent).
        $emptyMini = ['monthLabel' => 'March 2026', 'weeks' => []];
        $defaultDowList = [0, 1, 2, 3, 4, 5, 6];
        $defaultDayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

        foreach (['patient' => true, 'provider' => false] as $tab => $show) {
            yield "appointment editor comments, $tab" => [
                'calendar/add_edit_event/comments_fields.html.twig',
                [
                    'comments' => 'Bring "all" meds',
                    'showFollowupInterval' => $show,
                    'followupInterval' => 'r/s "2 wks" of 5',
                    'followupIntervalMaxLength' => 64,
                    'followupChoices' => ['2 wk', 'r/s "4 wk"'],
                ],
                $fixtureDir . "/appointment-comments-fields-$tab.html",
            ];
        }

        // The classic dialog (UI/UX Enhancements > New Appointment Dialog off) keeps the previous
        // Notes fields; remove these cases with that switch.
        foreach (['patient' => true, 'provider' => false] as $tab => $show) {
            yield "classic appointment editor comments, $tab" => [
                'calendar/add_edit_event/classic/comments_fields.html.twig',
                [
                    'comments' => 'Bring "all" meds',
                    'showFollowupInterval' => $show,
                    'followupInterval' => 'r/s "2 wks" of 5',
                    'followupIntervalMaxLength' => 64,
                    'followupChoices' => ['2 wk', 'r/s "4 wk"'],
                ],
                $fixtureDir . "/appointment-classic-comments-fields-$tab.html",
            ];
        }

        $schedule = [
            'date' => '2026-03-16',
            'allDay' => false,
            'startHour' => 9,
            'startMinute' => '30',
            'twelveHour' => true,
            'pm' => false,
            'duration' => 15,
            'hiddenClass' => '',
            'visitListForm' => VisitListForm::inactive(),
            'showFindAvailable' => true,
            'repeatsRegularly' => false,
            'repeatsOnDays' => false,
            'frequencies' => [1 => 'every', 2 => '2nd'],
            'frequency' => null,
            'repeatTypes' => [0 => 'day', 1 => 'week', 5 => '?', 6 => '?'],
            'repeatType' => null,
            'endDate' => '',
            'excludedDates' => '',
            'excludedDatesTitle' => '',
            'weekdays' => [1 => 'Su', 2 => 'Mo', 3 => 'Tu'],
            'checkedDays' => [],
        ];
        yield 'appointment editor schedule, new' => [
            'calendar/add_edit_event/schedule_fields.html.twig',
            $schedule,
            $fixtureDir . '/appointment-schedule-fields-new.html',
        ];
        yield 'appointment editor schedule, repeats weekly with an excluded date' => [
            'calendar/add_edit_event/schedule_fields.html.twig',
            array_merge($schedule, [
                'repeatsRegularly' => true,
                'frequency' => '2',
                'repeatType' => '1',
                'endDate' => '2026-06-01',
                'excludedDates' => '20260323',
                'excludedDatesTitle' => "Excluded:\n23 Mar 2026\n",
            ]),
            $fixtureDir . '/appointment-schedule-fields-weekly.html',
        ];
        yield 'appointment editor schedule, days of week' => [
            'calendar/add_edit_event/schedule_fields.html.twig',
            array_merge($schedule, [
                'allDay' => true,
                'twelveHour' => false,
                'repeatsOnDays' => true,
                'endDate' => '2026-06-01',
                'checkedDays' => ['2', '3'],
            ]),
            $fixtureDir . '/appointment-schedule-fields-days.html',
        ];
        yield 'appointment editor schedule, Visit List patient' => [
            'calendar/add_edit_event/schedule_fields.html.twig',
            array_merge($schedule, [
                'hiddenClass' => ' d-none',
                'visitListForm' => new VisitListForm(true, '3', ''),
                'showFindAvailable' => false,
                'duration' => 0,
            ]),
            $fixtureDir . '/appointment-schedule-fields-visit-list.html',
        ];
        $details = [
            'kind' => 'patient',
            'categoryOptions' => '<option value="5" selected>Office Visit</option>',
            'prefcatOptions' => '<option value="0">None</option>',
            'statusField' => '<select name="form_apptstatus" id="form_apptstatus"><option value="-">None</option></select>',
            'roomList' => '<select name="form_room" id="form_room"><option value="">Room Number</option></select>',
            'billingFacility' => '<select name="billing_facility" id="billing_facility"><option value="3">Main</option></select>',
            'belowPatient' => '',
            'title' => 'Office "Visit"',
            'facilities' => [['id' => 3, 'name' => 'Main'], ['id' => 4, 'name' => 'East & West']],
            'facilityId' => 4,
            'patientField' => [
                'liveSearch' => true,
                'patientName' => 'Doe, Jane',
                'patientId' => 7,
                'canAddPatient' => true,
                'webroot' => '',
                'csrfToken' => 'token',
                'minLength' => 2,
                'assetVersion' => '1',
            ],
            'patientTitle' => ['Home: 555-0100', 'Mobile: 555-0101'],
            'patientRow' => ['DOB' => '0000-00-00'],
            'groupName' => null,
            'groupId' => null,
            'showGroup' => false,
            'multiProviders' => false,
            'providers' => [
                ['id' => 1, 'fname' => 'Alice', 'lname' => 'Smith', 'active' => 1],
                ['id' => 2, 'fname' => '', 'lname' => 'Jones', 'active' => 0],
            ],
            'chosenProviders' => [],
            'userId' => 0,
            'defaultProvider' => 2,
        ];
        yield 'appointment editor details, patient with no DOB' => [
            'calendar/add_edit_event/details_fields.html.twig',
            $details,
            $fixtureDir . '/appointment-details-fields-patient.html',
        ];
        yield 'appointment editor details, provider' => [
            'calendar/add_edit_event/details_fields.html.twig',
            array_merge($details, ['kind' => 'provider', 'roomList' => '', 'patientRow' => null]),
            $fixtureDir . '/appointment-details-fields-provider.html',
        ];
        yield 'appointment editor details, group with several providers' => [
            'calendar/add_edit_event/details_fields.html.twig',
            array_merge($details, [
                'kind' => 'group',
                'patientRow' => null,
                'groupName' => 'Tuesday Group',
                'groupId' => 12,
                'showGroup' => true,
                'patientTitle' => [],
                'multiProviders' => true,
                'chosenProviders' => [2],
                'userId' => 1,
            ]),
            $fixtureDir . '/appointment-details-fields-group.html',
        ];
        foreach (['new' => false, 'saved' => true] as $state => $saved) {
            yield "appointment editor action bar, $state" => [
                'calendar/add_edit_event/action_bar.html.twig',
                [
                    'saved' => $saved,
                    'askAll' => $saved,
                ],
                $fixtureDir . "/appointment-action-bar-$state.html",
            ];
            yield "appointment editor header, $state" => [
                'calendar/add_edit_event/header.html.twig',
                [
                    'saved' => $saved,
                    'informant' => $saved ? 'Alice "Al" Smith' : '',
                    'changedAt' => $saved ? '2026-03-16 09:12:00' : '',
                    'kinds' => [
                        ['label' => 'Patient', 'href' => 'add_edit_event.php?eid=7&date=2026-03-16', 'active' => !$saved],
                        ['label' => 'Provider', 'href' => 'add_edit_event.php?prov=true&eid=7&date=2026-03-16', 'active' => $saved],
                        ['label' => 'Group', 'href' => 'add_edit_event.php?group=true&eid=7&date=2026-03-16', 'active' => false],
                    ],
                ],
                $fixtureDir . "/appointment-header-$state.html",
            ];
        }
        foreach (['new' => true, 'previous' => false] as $dialog => $newDialog) {
            yield "appointment dialog opener, $dialog dialog" => [
                'calendar/add_edit_event/opener_js.html.twig',
                ['newDialog' => $newDialog],
                $fixtureDir . "/appointment-opener-js-$dialog.html",
            ];
        }
        yield 'appointment editor header, saved by someone not on file' => [
            'calendar/add_edit_event/header.html.twig',
            [
                'saved' => true,
                'informant' => '',
                'changedAt' => '2026-03-16 09:12:00',
                'kinds' => [['label' => 'Patient', 'href' => 'add_edit_event.php?eid=7&date=2026-03-16', 'active' => true]],
            ],
            $fixtureDir . '/appointment-header-no-informant.html',
        ];

        foreach (['live' => true, 'popup' => false] as $search => $live) {
            yield "appointment editor patient box, $search search" => [
                'calendar/add_edit_event/patient_field.html.twig',
                [
                    'liveSearch' => $live,
                    'patientName' => 'O\'Brien, "Jo" <Ann>',
                    'patientId' => 7,
                    'canAddPatient' => true,
                    'webroot' => '/openemr',
                    'csrfToken' => 'token',
                    'minLength' => 2,
                    'assetVersion' => (string) self::ASSET_VERSION,
                ],
                $fixtureDir . "/appointment-patient-field-$search.html",
            ];
        }

        yield 'appointment editor patient box, live search with no patient and no add link' => [
            'calendar/add_edit_event/patient_field.html.twig',
            [
                'liveSearch' => true,
                'patientName' => '',
                'patientId' => 0,
                'canAddPatient' => false,
                'webroot' => '/openemr',
                'csrfToken' => 'token',
                'minLength' => 1,
                'assetVersion' => (string) self::ASSET_VERSION,
            ],
            $fixtureDir . '/appointment-patient-field-live-empty.html',
        ];

        yield 'appointment editor refused save' => [
            'calendar/add_edit_event/refused.html.twig',
            ['message' => 'The follow-up is "too" long.'],
            $fixtureDir . '/appointment-editor-refused.html',
        ];

        yield 'calendar month_print empty' => [
            'calendar/default/views/month_print/outlook_ajax_template.html.twig',
            [
                'providers'         => [['id' => 1, 'fname' => 'Alice', 'lname' => 'Smith']],
                'dowList'           => $defaultDowList,
                'A_SHORT_DAY_NAMES' => $defaultDayNames,
                'dateLabel'         => 'March 2026',
                'dayHeaderDates'    => [],
                'currentMonthMini'  => $emptyMini,
                'nextMonthMini'     => ['monthLabel' => 'April 2026', 'weeks' => []],
                'A_EVENTS'          => [],
                'dowOfDate'         => [],
            ],
            $fixtureDir . '/calendar-month-print-empty.html',
        ];

        yield 'calendar week_print empty' => [
            'calendar/default/views/week_print/outlook_ajax_template.html.twig',
            [
                'providers'         => [['id' => 1, 'fname' => 'Alice', 'lname' => 'Smith', 'dayPairs' => []]],
                'dowList'           => $defaultDowList,
                'A_SHORT_DAY_NAMES' => $defaultDayNames,
                'dateRange'         => ['firstMonth' => 'March', 'firstDay' => '15', 'lastMonth' => 'March', 'lastDay' => '21'],
                'currentMonthMini'  => $emptyMini,
                'nextMonthMini'     => ['monthLabel' => 'April 2026', 'weeks' => []],
            ],
            $fixtureDir . '/calendar-week-print-empty.html',
        ];

        yield 'calendar day_print empty' => [
            'calendar/default/views/day_print/outlook_ajax_template.html.twig',
            [
                'providers'         => [['id' => 1, 'fname' => 'Alice', 'lname' => 'Smith', 'events' => []]],
                'dowList'           => $defaultDowList,
                'A_SHORT_DAY_NAMES' => $defaultDayNames,
                'dateHeader'        => ['dateLabel' => '15 March 2026', 'weekdayLabel' => 'Sunday'],
                'currentMonthMini'  => $emptyMini,
                'nextMonthMini'     => ['monthLabel' => 'April 2026', 'weeks' => []],
                'timeRows'          => [],
                'timeslotCss'       => '20px',
            ],
            $fixtureDir . '/calendar-day-print-empty.html',
        ];

        // Screen views share a large set of chrome variables (nav URLs,
        // chevron icons, monthSelectorHtml, facility picker, provider
        // picker). Empty providersGrid / dayColumns + empty facilities
        // / provinfo render the page chrome only — the per-event paths
        // are covered by CalendarRenderDataBuilderTest.
        $screenCommon = [
            'dowList'                 => $defaultDowList,
            'A_SHORT_DAY_NAMES'       => $defaultDayNames,
            'prevMonth'               => '20260201',
            'nextMonth'               => '20260401',
            'prevMonthName'           => 'February',
            'nextMonthName'           => 'April',
            'currentMiniCal'          => $emptyMini,
            'monthSelectorHtml'       => '<select id="monthPicker"></select>',
            'showFacilitySelect'      => false,
            'showAllFacilitiesOption' => true,
            'pc_facility'             => 0,
            'facilities'              => [],
            'provinfo'                => [],
            'selectedUsernames'       => [],
            'chevron_icon_left'       => 'fa-chevron-left',
            'chevron_icon_right'      => 'fa-chevron-right',
            'isToday'                 => false,
            'webroot'                 => '',
            'body_class'              => '',
            'hoverBox'                => true,
            'dragDrop'                => true,
        ];

        yield 'calendar month-screen empty' => [
            'calendar/default/views/month/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'           => 'month',
                'Date'               => '20260315',
                'currentMonthLabel'  => 'March 2026',
                'PREV_MONTH_URL'     => '?prev',
                'NEXT_MONTH_URL'     => '?next',
                'providersGrid'      => [],
            ]),
            $fixtureDir . '/calendar-month-screen-empty.html',
        ];

        yield 'calendar day-screen empty' => [
            'calendar/default/views/day/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'        => 'day',
                'Date'            => '20260315',
                'dayHeaderLabel'  => 'Sunday March 15 2026',
                'PREV_DAY_URL'    => '?prev',
                'NEXT_DAY_URL'    => '?next',
                'timeRows'        => [],
                'timeslotCss'     => '20px',
                'providers'       => [],
            ]),
            $fixtureDir . '/calendar-day-screen-empty.html',
        ];

        // With the classic appointment dialog, the calendar opens it at its old heights.
        yield 'calendar day-screen empty, classic dialog' => [
            'calendar/default/views/day/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'        => 'day',
                'Date'            => '20260315',
                'dayHeaderLabel'  => 'Sunday March 15 2026',
                'PREV_DAY_URL'    => '?prev',
                'NEXT_DAY_URL'    => '?next',
                'timeRows'        => [],
                'timeslotCss'     => '20px',
                'providers'       => [],
                'newAppointmentDialog' => false,
            ]),
            $fixtureDir . '/calendar-day-screen-classic-dialog.html',
        ];

        yield 'calendar day-screen without the hover box or drag and drop (the default)' => [
            'calendar/default/views/day/ajax_template.html.twig',
            array_merge(array_diff_key($screenCommon, ['hoverBox' => true, 'dragDrop' => true]), [
                'viewtype'       => 'day',
                'Date'           => '20260315',
                'dayHeaderLabel' => 'Sunday March 15 2026',
                'PREV_DAY_URL'   => '?prev',
                'NEXT_DAY_URL'   => '?next',
                'timeRows'       => [],
                'timeslotCss'    => '20px',
                'providers'      => [],
            ]),
            $fixtureDir . '/calendar-day-screen-hover-drag-off.html',
        ];

        yield 'calendar day-screen with only the hover box' => [
            'calendar/default/views/day/ajax_template.html.twig',
            array_merge($screenCommon, [
                'hoverBox'       => true,
                'dragDrop'       => false,
                'viewtype'       => 'day',
                'Date'           => '20260315',
                'dayHeaderLabel' => 'Sunday March 15 2026',
                'PREV_DAY_URL'   => '?prev',
                'NEXT_DAY_URL'   => '?next',
                'timeRows'       => [],
                'timeslotCss'    => '20px',
                'providers'      => [],
            ]),
            $fixtureDir . '/calendar-day-screen-hover-only.html',
        ];

        yield 'calendar day-screen with only drag and drop' => [
            'calendar/default/views/day/ajax_template.html.twig',
            array_merge($screenCommon, [
                'hoverBox'       => false,
                'dragDrop'       => true,
                'viewtype'       => 'day',
                'Date'           => '20260315',
                'dayHeaderLabel' => 'Sunday March 15 2026',
                'PREV_DAY_URL'   => '?prev',
                'NEXT_DAY_URL'   => '?next',
                'timeRows'       => [],
                'timeslotCss'    => '20px',
                'providers'      => [],
            ]),
            $fixtureDir . '/calendar-day-screen-drag-only.html',
        ];

        // Hover boxes, as CalendarHoverCard builds them; the second has characters the
        // data-hover attribute must escape.
        $blockHover = [
            'kind'    => 'block',
            'heading' => 'Visit List',
            'pid'     => 0,
            'gid'     => 0,
            'fields'  => ['time' => '9:00am–5:00pm', 'patients' => '2'],
        ];
        $rowHover = [
            'kind'    => 'patient',
            'heading' => "O'Brien, Pat <Jr>",
            'pid'     => 542,
            'gid'     => 0,
            'fields'  => ['visitList' => 'Visit List 9:00am–5:00pm', 'order' => '2', 'comment' => 'Gate "B" & <dog>'],
        ];

        // One Visit List, as VisitListDayColumn builds it, shown by every calendar view.
        $visitList = [
            'title'       => 'Visit List',
            'timeLabel'   => '9:00am–5:00pm',
            'providerId'  => 7,
            'eventDate'   => '20260309',
            'startHour'   => '9',
            'startMinute' => '00',
            'count'       => 2,
            'rows'        => [
                [
                    'eid'           => 41,
                    'pid'           => 541,
                    'eventDate'     => '20260309',
                    'pccattype'     => '0',
                    'sequenceLabel' => '#1',
                    'stopLabel'     => 'Stop 1',
                    'patientName'   => 'Hollis, Margaret',
                    'categoryName'  => 'Established Patient',
                    'statusTitle'   => '@ Arrived',
                    'bgColor'       => '#FF2414',
                    'tooltip'       => "Hollis, Margaret\nEstablished Patient",
                    'patientTooltip' => "Hollis, Margaret\n(Click to view)",
                ],
                [
                    'eid'           => 42,
                    'pid'           => 542,
                    'eventDate'     => '20260309',
                    'pccattype'     => '0',
                    'sequenceLabel' => '#2',
                    'stopLabel'     => '',
                    'patientName'   => "O'Brien, Pat <Jr>",
                    'categoryName'  => 'New Patient',
                    'statusTitle'   => '',
                    'bgColor'       => '#a2d9e2',
                    'tooltip'       => "O'Brien, Pat <Jr>\nNew Patient",
                    'patientTooltip' => "O'Brien, Pat <Jr>\n(Click to view)",
                    'hover'         => $rowHover,
                ],
            ],
            'hover'       => $blockHover,
        ];

        yield 'calendar day-screen with a Visit List' => [
            'calendar/default/views/day/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'        => 'day',
                'Date'            => '20260309',
                'dayHeaderLabel'  => 'Monday March 9 2026',
                'PREV_DAY_URL'    => '?prev',
                'NEXT_DAY_URL'    => '?next',
                'timeRows'        => [],
                'timeslotCss'     => '20px',
                'providers'       => [
                    [
                        'id'              => 7,
                        'fname'           => 'Alex',
                        'lname'           => 'Rivera',
                        'username'        => 'arivera',
                        'classForWeekend' => 'work-day',
                        'events'          => [
                            [
                                'eid'                => 40,
                                'catid'              => 16,
                                'eventDate'          => '20260309',
                                'pccattype'          => '1',
                                'evtClass'           => 'event_visit_list',
                                'displayBgColor'     => '#9ec5fe',
                                'displayContentHtml' => 'Visit List',
                                'tooltip'            => 'Monday March 9 2026',
                                'evtTopCss'          => '40px',
                                'evtHeightCss'       => '320px',
                                'divWidthCss'        => '',
                                'divLeftCss'         => '',
                                'visitList'          => $visitList,
                                'hover'              => $blockHover,
                            ],
                        ],
                    ],
                ],
            ]),
            $fixtureDir . '/calendar-day-screen-visit-list.html',
        ];

        yield 'calendar week-screen empty' => [
            'calendar/default/views/week/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'        => 'week',
                'Date'            => '20260315',
                'weekHeaderLabel' => 'Mar 15 - Mar 21 2026',
                'PREV_WEEK_URL'   => '?prev',
                'NEXT_WEEK_URL'   => '?next',
                'timeRows'        => [],
                'timeslotCss'     => '20px',
                'providers'       => [],
            ]),
            $fixtureDir . '/calendar-week-screen-empty.html',
        ];

        // The Visit List block's event, as the timed screen views decorate it.
        $visitListScreenEvent = [
            'eid'                => 40,
            'catid'              => 16,
            'eventDate'          => '20260309',
            'pccattype'          => '1',
            'evtClass'           => 'event_visit_list',
            'displayBgColor'     => '#9ec5fe',
            'displayContentHtml' => 'Visit List',
            'tooltip'            => 'Monday March 9 2026',
            'evtTopCss'          => '40px',
            'evtHeightCss'       => '320px',
            'divWidthCss'        => '',
            'divLeftCss'         => '',
            'visitList'          => $visitList,
            'hover'              => $blockHover,
        ];

        yield 'calendar week-screen with a Visit List' => [
            'calendar/default/views/week/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'        => 'week',
                'Date'            => '20260309',
                'weekHeaderLabel' => 'Mar 08 - Mar 14',
                'PREV_WEEK_URL'   => '?prev',
                'NEXT_WEEK_URL'   => '?next',
                'timeRows'        => [],
                'timeslotCss'     => '20px',
                'providers'       => [
                    [
                        'id'         => 7,
                        'fname'      => 'Alex',
                        'lname'      => 'Rivera',
                        'username'   => 'arivera',
                        'dayColumns' => [
                            [
                                'dateYmd'         => '20260309',
                                'dateAttrTitle'   => '09 Mar 2026',
                                'gotoUrl'         => '?day=20260309',
                                'dayHeaderLabel'  => 'Mon 03/09',
                                'classForWeekend' => 'work-day',
                                'isCurrentDay'    => true,
                                'isHolidayDay'    => false,
                                'events'          => [$visitListScreenEvent],
                            ],
                        ],
                    ],
                ],
            ]),
            $fixtureDir . '/calendar-week-screen-visit-list.html',
        ];

        yield 'calendar month-screen with a Visit List on a holiday' => [
            'calendar/default/views/month/ajax_template.html.twig',
            array_merge($screenCommon, [
                'viewtype'          => 'month',
                'Date'              => '20260309',
                'currentMonthLabel' => 'March 2026',
                'PREV_MONTH_URL'    => '?prev',
                'NEXT_MONTH_URL'    => '?next',
                'providersGrid'     => [
                    [
                        'id'               => 7,
                        'fname'            => 'Alex',
                        'lname'            => 'Rivera',
                        'dateHeaderLabels' => ['Mon'],
                        'days'             => [
                            [
                                'dateYmd'         => '20260309',
                                'dateDisplay'     => '09',
                                'dateAttrTitle'   => '09 Mar 2026',
                                'gotoUrl'         => '?day=20260309',
                                'classForWeekend' => 'work-day',
                                'isStartOfWeek'   => true,
                                'isEndOfWeek'     => true,
                                'isHolidayDay'    => true,
                                'events'          => [[
                                    'eid'                => 40,
                                    'eventDate'          => '20260309',
                                    'pccattype'          => '1',
                                    'evtClass'           => 'event_visit_list',
                                    'displayBgColor'     => '#9ec5fe',
                                    'displayContentHtml' => 'Visit List',
                                    'tooltip'            => 'Visit List',
                                    'visitList'          => $visitList,
                                    'hover'              => $blockHover,
                                ]],
                            ],
                        ],
                    ],
                ],
            ]),
            $fixtureDir . '/calendar-month-screen-visit-list.html',
        ];

        // The Visit List block's event, as the print views decorate it.
        $visitListPrintEvent = [
            'eid'         => 40,
            'aid'         => 1,
            'catid'       => 16,
            'eventDate'   => '20260309',
            'evtClass'    => 'event_visit_list',
            'catcolor'    => '#9ec5fe',
            'content'     => 'Visit List',
            'bodyContent' => 'Visit List',
            'evtTop'      => '40px',
            'evtHeight'   => '320px',
            'divWidth'    => '',
            'divLeft'     => '',
            'visitList'   => $visitList,
        ];

        yield 'calendar day_print with a Visit List' => [
            'calendar/default/views/day_print/outlook_ajax_template.html.twig',
            [
                'providers'         => [['id' => 1, 'fname' => 'Alice', 'lname' => 'Smith', 'events' => [$visitListPrintEvent]]],
                'hasVisitList'      => true,
                'webroot'           => '',
                'dowList'           => $defaultDowList,
                'A_SHORT_DAY_NAMES' => $defaultDayNames,
                'dateHeader'        => ['dateLabel' => '09 March 2026', 'weekdayLabel' => 'Monday'],
                'currentMonthMini'  => $emptyMini,
                'nextMonthMini'     => ['monthLabel' => 'April 2026', 'weeks' => []],
                'timeRows'          => [],
                'timeslotCss'       => '20px',
            ],
            $fixtureDir . '/calendar-day-print-visit-list.html',
        ];

        yield 'calendar week_print with a Visit List' => [
            'calendar/default/views/week_print/outlook_ajax_template.html.twig',
            [
                'providers'         => [[
                    'id'       => 1,
                    'fname'    => 'Alice',
                    'lname'    => 'Smith',
                    'dayPairs' => [[
                        'left'  => ['weekdayLabel' => 'Mon', 'dateMD' => '03/09', 'events' => [$visitListPrintEvent]],
                        'right' => null,
                    ]],
                ]],
                'dowList'           => $defaultDowList,
                'A_SHORT_DAY_NAMES' => $defaultDayNames,
                'dateRange'         => ['firstMonth' => 'March', 'firstDay' => '09', 'lastMonth' => 'March', 'lastDay' => '15'],
                'currentMonthMini'  => $emptyMini,
                'nextMonthMini'     => ['monthLabel' => 'April 2026', 'weeks' => []],
            ],
            $fixtureDir . '/calendar-week-print-visit-list.html',
        ];

        yield 'calendar month_print with a Visit List' => [
            'calendar/default/views/month_print/outlook_ajax_template.html.twig',
            [
                'providers'         => [['id' => 1, 'fname' => 'Alice', 'lname' => 'Smith']],
                'dowList'           => $defaultDowList,
                'A_SHORT_DAY_NAMES' => $defaultDayNames,
                'dateLabel'         => 'March 2026',
                'dayHeaderDates'    => [],
                'currentMonthMini'  => $emptyMini,
                'nextMonthMini'     => ['monthLabel' => 'April 2026', 'weeks' => []],
                'A_EVENTS'          => ['2026-03-09' => [$visitListPrintEvent]],
                'dowOfDate'         => ['2026-03-09' => 1],
            ],
            $fixtureDir . '/calendar-month-print-visit-list.html',
        ];

        yield 'patient/card/appointments with future appointments' => [
            'patient/card/appointments.html.twig',
            [
                'title'               => 'Appointments',
                'id'                  => 'appointments_ps_expand',
                'initiallyCollapsed'  => false,
                'btnLabel'            => 'Add',
                'btnLink'             => 'return newEvt()',
                'linkMethod'          => 'javascript',
                'appts'               => [
                    [
                        'pc_catid'      => 5,
                        'pc_catname'    => 'Office Visit',
                        'pc_hometext'   => '',
                        'pc_recurrtype' => 0,
                        'jsEvent'       => '123,456',
                        'dayName'       => 'Monday',
                        'pc_eventDate'  => '2026-03-15',
                        'pc_eventTime'  => '10:00',
                        'displayMeridiem' => 'AM',
                        'uname'         => 'Dr. Smith',
                        'pc_status'     => '-',
                        'bgColor'       => '#ffffff',
                    ],
                ],
                'recurrAppts'         => [],
                'pastAppts'           => [],
                'displayAppts'        => true,
                'displayRecurrAppts'  => false,
                'displayPastAppts'    => false,
                'extraApptDate'       => '',
                'therapyGroupCategories' => [],
                'auth'                => true,
                'resNotNull'          => true,
            ],
            $fixtureDir . '/appointments-with-future.html',
        ];

        // Install Code Set page. The first case covers the post-upload render (messages of both
        // types, a selected code type, the replace checkbox reflecting an unchecked submission and
        // the RXCUI help paragraph); the second covers a module-only install where core's own
        // importers have been filtered out.
        yield 'super/load_codes with messages' => [
            'super/load_codes.html.twig',
            [
                'csrfToken'          => 'test-csrf-token',
                'messages'           => [
                    'success' => ['Code set load successful.', 'Codes inserted: 12, codes updated: 3'],
                    'error'   => ['The code set could not be imported. Check the system log for details.'],
                ],
                'supportedCodeTypes' => ['RXCUI', 'LOINC', 'ICPC2'],
                'selectedCodeType'   => 'LOINC',
                'formReplace'        => false,
                'maxFileSize'        => 350000000,
                'showRxcuiHelp'      => true,
            ],
            $fixtureDir . '/load-codes-with-messages.html',
        ];

        yield 'super/load_codes without rxcui' => [
            'super/load_codes.html.twig',
            [
                'csrfToken'          => 'test-csrf-token',
                'messages'           => [],
                'supportedCodeTypes' => ['ICPC2'],
                'selectedCodeType'   => '',
                'formReplace'        => true,
                'maxFileSize'        => 350000000,
                'showRxcuiHelp'      => false,
            ],
            $fixtureDir . '/load-codes-no-rxcui.html',
        ];

        // Merge Patients page. The template has two mutually exclusive states -- the chart-picker
        // form and the report of a merge that has already run -- and the form itself changes
        // depending on whether the duplicate manager supplied both charts.
        yield 'patient_file/merge_patients empty form' => [
            'patient_file/merge_patients.html.twig',
            [
                'csrfToken'            => 'test-csrf-token',
                'pid1'                 => 0,
                'pid2'                 => 0,
                'targetPid'            => 0,
                'sourcePid'            => 0,
                'targetLabel'          => 'Click to select',
                'sourceLabel'          => 'Click to select',
                'dryRun'               => false,
                'requireIdentityMatch' => true,
                'mergeResult'          => null,
            ],
            $fixtureDir . '/merge-patients-empty-form.html',
        ];

        yield 'patient_file/merge_patients prefilled from duplicate manager' => [
            'patient_file/merge_patients.html.twig',
            [
                'csrfToken'            => 'test-csrf-token',
                'pid1'                 => 7,
                'pid2'                 => 12,
                'targetPid'            => 7,
                'sourcePid'            => 12,
                'targetLabel'          => "O'Brien, Mary (7)",
                'sourceLabel'          => 'Obrien, Mary (12)',
                'dryRun'               => true,
                // The duplicate manager has already vetted SSN/DOB, so the page does not warn
                // about them and the merge will not enforce them.
                'requireIdentityMatch' => false,
                'mergeResult'          => null,
            ],
            $fixtureDir . '/merge-patients-prefilled.html',
        ];

        // Once a merge has run the controller renders the report state alone -- the form variables
        // are deliberately absent, because the source chart it would point at no longer exists.
        yield 'patient_file/merge_patients successful merge' => [
            'patient_file/merge_patients.html.twig',
            [
                'mergeResult' => PatientMergeResult::completed([
                    'Changing patient ID for document scan.pdf',
                    'DELETE FROM `history_data` WHERE `pid` = ? (1)',
                    'UPDATE `billing` SET `pid` = ? WHERE `pid` = ? (4)',
                    'Merge complete.',
                ]),
            ],
            $fixtureDir . '/merge-patients-complete.html',
        ];

        yield 'patient_file/merge_patients aborted merge' => [
            'patient_file/merge_patients.html.twig',
            [
                'mergeResult' => PatientMergeResult::failed(
                    ['Changing patient ID for document scan.pdf'],
                    'Target and source DOB do not match'
                ),
            ],
            $fixtureDir . '/merge-patients-aborted.html',
        ];

        // Duplicate Patient Management report. The empty case covers the page chrome an install
        // with no duplicates sees; the populated case covers group separation, the two different
        // action menus, and both highlight styles.
        $dupActions = [
            'markUnique' => 'U',
            'recompute' => 'R',
            'mergeKeep' => 'MK',
            'mergeDiscard' => 'MD',
        ];

        yield 'patient_file/manage_dup_patients no duplicates' => [
            'patient_file/manage_dup_patients.html.twig',
            [
                'csrfToken' => 'test-csrf-token',
                'siteId' => 'default',
                'columns' => DuplicatePatientColumn::defaults(),
                'groups' => [],
                'actions' => $dupActions,
            ],
            $fixtureDir . '/manage-dup-patients-empty.html',
        ];

        yield 'patient_file/manage_dup_patients two groups' => [
            'patient_file/manage_dup_patients.html.twig',
            [
                'csrfToken' => 'test-csrf-token',
                'siteId' => 'default',
                'columns' => DuplicatePatientColumn::defaults(),
                'groups' => self::renderedGroups([
                    new DuplicatePatientGroup(
                        1,
                        DuplicatePatientRow::forPrimary(self::duplicatePatientRow([
                            'pid' => '7',
                            'pubpid' => 'PUB7',
                            'dupscore' => '20',
                        ]), self::HIGHLIGHT),
                        [
                            DuplicatePatientRow::forMatch(self::duplicatePatientRow([
                                'pid' => '9',
                                'pubpid' => 'PUB9',
                                'dupscore' => '20',
                                'myscore' => '20',
                            ]), 7, self::HIGHLIGHT),
                        ]
                    ),
                    new DuplicatePatientGroup(
                        2,
                        DuplicatePatientRow::forPrimary(self::duplicatePatientRow([
                            'pid' => '21',
                            'pubpid' => 'PUB21',
                            'dupscore' => '13',
                            'lname' => "O'Brien",
                            'fname' => 'Sean',
                        ]), self::HIGHLIGHT),
                        [
                            DuplicatePatientRow::forMatch(self::duplicatePatientRow([
                                'pid' => '22',
                                'pubpid' => 'PUB22',
                                'dupscore' => '13',
                                'myscore' => '14',
                                'lname' => "O'Brian",
                                'fname' => 'Sean',
                            ]), 21, self::HIGHLIGHT),
                        ]
                    ),
                ]),
                'actions' => $dupActions,
            ],
            $fixtureDir . '/manage-dup-patients-groups.html',
        ];

        $reasonCodeStatii = [
            '' => ['code' => '', 'description' => 'Select a status code'],
            'negated' => ['code' => 'negated', 'description' => 'Negated'],
        ];

        yield 'forms/newpatient report with billing facility' => [
            '/forms/newpatient/templates/newpatient/report.html.twig',
            [
                'encounters' => [[
                    'category' => 'Office Visit',
                    'reason' => 'Follow up',
                    'provider' => 'Ann Smith, MD',
                    'referringProvider' => false,
                    'taxonomy' => false,
                    'posCode' => '11',
                    'facility' => 'Main Street Clinic',
                    'billingFacility' => 'Main Street Group',
                ]],
            ],
            $fixtureDir . '/newpatient-report-billing-facility.html',
        ];

        yield 'forms/newpatient report with no facility' => [
            '/forms/newpatient/templates/newpatient/report.html.twig',
            [
                'encounters' => [[
                    'category' => 'Office Visit',
                    'reason' => '',
                    'provider' => 'Ann Smith, MD',
                    'referringProvider' => false,
                    'taxonomy' => false,
                    'posCode' => false,
                    'facility' => null,
                    'billingFacility' => false,
                ]],
            ],
            $fixtureDir . '/newpatient-report-no-facility.html',
        ];

        yield 'forms/care_plan reason row (empty)' => [
            '/forms/care_plan/templates/partials/_reason_row.html.twig',
            [
                'row' => [],
                'rowIndex' => 1,
                'reasonCodeStatii' => $reasonCodeStatii,
            ],
            $fixtureDir . '/care-plan-reason-row-empty.html',
        ];

        yield 'forms/care_plan reason row (populated)' => [
            '/forms/care_plan/templates/partials/_reason_row.html.twig',
            [
                'row' => [
                    'reason_code' => 'SNOMED-CT:183932001',
                    'reason_description' => 'Procedure contraindicated',
                    'reason_status' => 'negated',
                    'reason_date_low' => '2026-01-05 09:00',
                    'reason_date_high' => '2026-02-05 09:00',
                ],
                'rowIndex' => 2,
                'reasonCodeStatii' => $reasonCodeStatii,
            ],
            $fixtureDir . '/care-plan-reason-row-populated.html',
        ];

        yield 'forms/care_plan row actions' => [
            '/forms/care_plan/templates/partials/_actions.html.twig',
            ['rowIndex' => 1],
            $fixtureDir . '/care-plan-actions.html',
        ];

        yield 'reports/portal_lockout_tracker empty state' => [
            'reports/portal_lockout_tracker/report.html.twig',
            [
                'showOnlyAutoBlocked' => false,
                'formRefresh' => false,
                'rows' => [],
                'formCsrfToken' => 'test-csrf-token',
                'counterCsrfToken' => 'test-counter-csrf-token',
                'ajaxUrl' => '/library/ajax/login_counter_ip_tracker.php',
            ],
            $fixtureDir . '/portal-lockout-tracker-empty.html',
        ];

        yield 'reports/portal_lockout_tracker populated' => [
            'reports/portal_lockout_tracker/report.html.twig',
            [
                'showOnlyAutoBlocked' => true,
                'formRefresh' => true,
                'rows' => [
                    [
                        'pid' => 42,
                        'portal_login_username' => 'locked.user@example.com',
                        'portal_fail_counter' => 7,
                        'portal_last_fail' => '2026-01-05 09:00:00',
                        'autoBlocked' => true,
                        'autoBlockEnd' => '2026-01-05 10:00:00',
                    ],
                    [
                        'pid' => 43,
                        'portal_login_username' => 'someone',
                        'portal_fail_counter' => 2,
                        'portal_last_fail' => null,
                        'autoBlocked' => false,
                        'autoBlockEnd' => null,
                    ],
                ],
                'formCsrfToken' => 'test-csrf-token',
                'counterCsrfToken' => 'test-counter-csrf-token',
                'ajaxUrl' => '/library/ajax/login_counter_ip_tracker.php',
            ],
            $fixtureDir . '/portal-lockout-tracker-populated.html',
        ];

        yield 'reports/direct_message_log empty' => [
            DirectMessageLogController::TEMPLATE,
            [
                'csrfToken' => 'test-csrf-token',
                'records' => [],
                'logstart' => 0,
            ],
            $fixtureDir . '/direct-message-log-empty.html',
        ];

        // One row per type and status label. Unknown, and codes the enums do not know (null),
        // render blank.
        yield 'reports/direct_message_log populated' => [
            DirectMessageLogController::TEMPLATE,
            [
                'csrfToken' => 'test-csrf-token',
                'records' => [
                    self::directMessageLogRecord(id: 208, type: DirectMessageType::Sent, status: null),
                    self::directMessageLogRecord(id: 207, type: null, status: DirectMessageLogStatus::Unknown, statusChangedAt: null),
                    self::directMessageLogRecord(id: 206, type: DirectMessageType::Sent, status: DirectMessageLogStatus::Failed),
                    self::directMessageLogRecord(
                        id: 205,
                        type: DirectMessageType::Received,
                        status: DirectMessageLogStatus::Received,
                        sender: '<b>sender</b>@direct.example',
                    ),
                    self::directMessageLogRecord(id: 204, type: DirectMessageType::Sent, status: DirectMessageLogStatus::Dispatched),
                    self::directMessageLogRecord(id: 203, type: DirectMessageType::Sent, status: DirectMessageLogStatus::Sent),
                    self::directMessageLogRecord(id: 202, type: DirectMessageType::Sent, status: DirectMessageLogStatus::Queued),
                ],
                'logstart' => 208,
            ],
            $fixtureDir . '/direct-message-log-populated.html',
        ];

        // The notice is escaped for the script it sits in.
        yield 'patient/demographics/unsaved_contact_notice two parts, with markup' => [
            'patient/demographics/unsaved_contact_notice.html.twig',
            ['notice' => "Check the \"addresses\".\nCheck the </script> relations."],
            $fixtureDir . '/unsaved-contact-notice.html',
        ];

        // Posting Payments after an ERA upload: the company unattended posting would choose comes
        // chosen; names and the file name are escaped.
        yield 'billing/era_process a company chosen' => [
            'billing/era_process.html.twig',
            [
                'payers' => [
                    new InsuranceCompanyOption(12, 'PLAN <B> & "SONS"'),
                    new InsuranceCompanyOption(40, 'OTHER PAYER'),
                ],
                'chosen' => 40,
                'eachCheck' => false,
                'eraname' => "20261021_77_60054'x",
                'csrfToken' => 'token"1',
            ],
            $fixtureDir . '/era-process-chosen.html',
        ];

        yield 'billing/era_process no company chosen' => [
            'billing/era_process.html.twig',
            ['payers' => [new InsuranceCompanyOption(12, 'ONLY PAYER')], 'chosen' => 0, 'eachCheck' => false, 'eraname' => '20261021_77_60054', 'csrfToken' => 'token'],
            $fixtureDir . '/era-process-none.html',
        ];

        // The file's checks lead to several companies: each check's own comes chosen.
        yield 'billing/era_process each check its own company' => [
            'billing/era_process.html.twig',
            [
                'payers' => [new InsuranceCompanyOption(12, 'ONE PAYER'), new InsuranceCompanyOption(40, 'OTHER PAYER')],
                'chosen' => 0,
                'eachCheck' => true,
                'eraname' => '20261021_77_60054',
                'csrfToken' => 'token',
            ],
            $fixtureDir . '/era-process-each-check.html',
        ];

        // ERA posting report: nothing is added to it when every claim was one of ours.
        yield 'billing/era_claims_billed_elsewhere none' => [
            'billing/era_claims_billed_elsewhere.html.twig',
            ['claims' => [], 'totalPaid' => 0.0],
            $fixtureDir . '/era-claims-billed-elsewhere-none.html',
        ];

        // Two claims another system billed, one with no date of service; what the payer sent is escaped.
        yield 'billing/era_claims_billed_elsewhere' => [
            'billing/era_claims_billed_elsewhere.html.twig',
            [
                'claims' => [
                    new ClaimPayment('CHK <1>', '20261020', '20261019', 'SMI00123RR', '1', 'ICN1', '20261001', 'ANNE', "O'SAMPLE <B>", '', 0, [], 80.10),
                    new ClaimPayment('CHK <1>', '20261020', '20261019', 'JON&456RR', '4', 'ICN2', '', 'JOHN', 'JONES', '', 0, [], 0.0),
                ],
                'totalPaid' => 80.10,
            ],
            $fixtureDir . '/era-claims-billed-elsewhere.html',
        ];

        yield 'billing/misc_billing_options_icn no remits' => [
            'billing/misc_billing_options_icn.html.twig',
            ['value' => '', 'payerClaimNumbers' => []],
            $fixtureDir . '/misc-billing-options-icn-empty.html',
        ];

        // A saved number, a reprocessed claim's two numbers, and one posted without a payer session.
        yield 'billing/misc_billing_options_icn' => [
            'billing/misc_billing_options_icn.html.twig',
            [
                'value' => 'ICN"SAVED',
                'payerClaimNumbers' => [
                    new PayerClaimNumber('ICNNEW000002', 'MEDICARE <B>', '2026-09-30'),
                    new PayerClaimNumber('ICNOLD000001', 'MEDICARE <B>', '2026-09-15'),
                    new PayerClaimNumber('ICNMANUAL001', '', '2026-09-20'),
                ],
            ],
            $fixtureDir . '/misc-billing-options-icn.html',
        ];

        // Two statements logged, one counted twice: the warning shows.
        $statementHistory = new InvoiceStatementHistory(3, [
            new StatementLogEntry('2026-11-01', 'portal', '30.00', null),
            new StatementLogEntry('2026-12-01', 'email', '30.00', 815),
        ]);
        yield 'billing/invoice_statement_count above the log' => [
            'billing/invoice_statement_count.html.twig',
            ['history' => $statementHistory],
            $fixtureDir . '/invoice-statement-count-above-log.html',
        ];

        yield 'billing/invoice_statement_count matches the log' => [
            'billing/invoice_statement_count.html.twig',
            ['history' => new InvoiceStatementHistory(2, $statementHistory->entries)],
            $fixtureDir . '/invoice-statement-count.html',
        ];

        yield 'billing/invoice_statement_history' => [
            'billing/invoice_statement_history.html.twig',
            ['history' => $statementHistory, 'pid' => 42, 'webroot' => ''],
            $fixtureDir . '/invoice-statement-history.html',
        ];

        yield 'billing/invoice_statement_history none logged' => [
            'billing/invoice_statement_history.html.twig',
            ['history' => new InvoiceStatementHistory(0, []), 'pid' => 42, 'webroot' => ''],
            $fixtureDir . '/invoice-statement-history-empty.html',
        ];

        yield 'billing/era_worklist review empty' => [
            EraWorklistController::TEMPLATE,
            EraWorklistRows::page('review', []),
            $fixtureDir . '/era-worklist-review-empty.html',
        ];

        // A claim payment for each reason and claim status, one not found, one marked worked;
        // more match than are listed.
        yield 'billing/era_worklist review' => [
            EraWorklistController::TEMPLATE,
            EraWorklistRows::page(
                'review',
                EraWorklistRows::reviewClaims(),
                total: 612,
                shown: ['payer' => 'PLAN <B>', 'check' => 'EFT"5', 'from' => '2026-11-01', 'to' => '2026-11-30', 'reason' => 'denied', 'worked' => '1'],
                review: 9,
                files: 6,
            ),
            $fixtureDir . '/era-worklist-review.html',
        ];

        yield 'billing/era_worklist posted empty' => [
            EraWorklistController::TEMPLATE,
            EraWorklistRows::page('posted', []),
            $fixtureDir . '/era-worklist-posted-empty.html',
        ];

        yield 'billing/era_worklist posted' => [
            EraWorklistController::TEMPLATE,
            EraWorklistRows::page('posted', EraWorklistRows::postedChecks(), shown: ['check' => 'EFT'], review: 9),
            $fixtureDir . '/era-worklist-posted.html',
        ];

        yield 'billing/era_worklist files empty' => [
            EraWorklistController::TEMPLATE,
            EraWorklistRows::page('files', []),
            $fixtureDir . '/era-worklist-files-empty.html',
        ];

        // A file in each state unattended posting can leave it in, a held check for each hold
        // reason, and a file marked worked.
        yield 'billing/era_worklist files' => [
            EraWorklistController::TEMPLATE,
            EraWorklistRows::page('files', EraWorklistRows::receivedFiles(), shown: ['worked' => '1'], files: 6),
            $fixtureDir . '/era-worklist-files.html',
        ];

        // A paid claim with an informational status, payer values that need escaping.
        yield 'billing/claim_status paid' => [
            ClaimStatusController::TEMPLATE,
            [
                'encounter' => 42,
                'csrfToken' => 'test-csrf-token',
                'target' => new ClaimStatusTarget(
                    new ClaimStatusPartner('https://api.example.com/token', 'https://api.example.com/claimstatus', 'id', 'secret'),
                    new ClaimStatusInquiry(
                        controlNumber: '000000101',
                        tradingPartnerServiceId: 'BCVTC',
                        providerOrganizationName: 'Example Clinic',
                        providerTaxId: '123456789',
                        providerNpi: '1234567893',
                        memberId: 'W123456789',
                        groupNumber: null,
                        subscriber: new ClaimStatusPerson('Jane', 'Doe', new \DateTimeImmutable('1960-02-29'), 'F'),
                        dependent: null,
                        dateOfService: new \DateTimeImmutable('2026-11-03'),
                        trackingNumber: '000000102',
                    ),
                    'Example <Blue> & Co',
                    1,
                ),
                'statuses' => [
                    new ClaimStatusLine('F1', 'Finalized/Payment', '65', 'Claim/line has been paid.', '20261120', '150.00', '98.50', '20261120', 'EFT<123>'),
                    new ClaimStatusLine('F1', '', '107', 'Processed according to contract', '20261120', '150.00', '98.50', '20261120', 'EFT<123>'),
                ],
                'errors' => [],
                'httpStatus' => 200,
                'failure' => '',
            ],
            $fixtureDir . '/claim-status-paid.html',
        ];

        // The payer refused the request.
        yield 'billing/claim_status payer errors' => [
            ClaimStatusController::TEMPLATE,
            [
                'encounter' => 42,
                'csrfToken' => 'test-csrf-token',
                'target' => null,
                'statuses' => [],
                'errors' => ['72 - subscriber.memberId - Invalid/Missing Subscriber/Insured ID'],
                'httpStatus' => 400,
                'failure' => '',
            ],
            $fixtureDir . '/claim-status-errors.html',
        ];

        // The check could not be made.
        yield 'billing/claim_status failure' => [
            ClaimStatusController::TEMPLATE,
            [
                'encounter' => 42,
                'csrfToken' => 'test-csrf-token',
                'target' => null,
                'statuses' => [],
                'errors' => [],
                'httpStatus' => 0,
                'failure' => 'The X12 partner Token Endpoint is missing',
            ],
            $fixtureDir . '/claim-status-failure.html',
        ];

        yield 'forms/care_plan report' => [
            '/forms/care_plan/templates/care_plan_report.html.twig',
            [
                'rows' => [
                    [
                        'user' => 'admin',
                        'care_plan_type' => 'plan_of_care',
                        'plan_engagement_category' => 'active',
                        'code' => 'SNOMED-CT:168731009',
                        'codetext' => 'Standard chest x-ray',
                        'description' => "First line\nSecond line",
                        'date' => '2026-01-05 09:00:00',
                    ],
                ],
            ],
            $fixtureDir . '/care-plan-report.html',
        ];

        yield 'patient/card care plan empty' => [
            'patient/card/care_plan.html.twig',
            [
                'id' => 'card_care_plan',
                'title' => 'Care Plan',
                'initiallyCollapsed' => false,
                'forceAlwaysOpen' => false,
                'auth' => false,
                'card_bg_color' => '',
                'card_text_color' => '',
                'pid' => 1,
                'rows' => [],
                'mostRecentDate' => null,
                'encounter' => null,
            ],
            $fixtureDir . '/care-plan-card-empty.html',
        ];

        yield 'patient/card care plan populated' => [
            'patient/card/care_plan.html.twig',
            [
                'id' => 'card_care_plan',
                'title' => 'Care Plan',
                'initiallyCollapsed' => false,
                'forceAlwaysOpen' => false,
                'auth' => false,
                'card_bg_color' => '',
                'card_text_color' => '',
                'pid' => 1,
                'rows' => [
                    [
                        'user' => 'admin',
                        'care_plan_type' => 'plan_of_care',
                        'code' => 'SNOMED-CT:168731009',
                        'codetext' => 'Standard chest x-ray',
                        'description' => "First line\nSecond line",
                        'date' => '2026-01-05 09:00:00',
                    ],
                ],
                'mostRecentDate' => '2026-01-05',
                'encounter' => 12,
            ],
            $fixtureDir . '/care-plan-card-populated.html',
        ];

        // Portal registration wizard: register.php passes only webRoot (a string) plus
        // the prefilled fields, not the globals snapshot (#13716). The fixture pins that
        // the template reads webRoot directly.
        yield 'portal/registration/portal_register prefilled' => [
            'portal/registration/portal_register.html.twig',
            [
                'webRoot'              => '/openemr',
                'languageRegistration' => 'English (Standard)',
                'fnameRegistration'    => 'Test',
                'mnameRegistration'    => '',
                'lnameRegistration'    => 'Patient',
                'dobRegistration'      => '1990-01-15',
                'emailRegistration'    => 'test.patient@example.com',
            ],
            $fixtureDir . '/portal-register-prefilled.html',
        ];

        // Prescriptions card on the patient dashboard: no active prescriptions, and a row
        // whose fields carry HTML characters, to show they are escaped.
        $rxCard = [
            'title' => 'Prescriptions',
            'card_container_class_list' => ['flex-fill', 'mx-1', 'card'],
            'id' => 'prescriptions_ps_expand',
            'forceAlwaysOpen' => false,
            'initiallyCollapsed' => false,
            'btnLabel' => 'Edit',
            'btnLink' => "editScripts('/controller.php?controller=prescription&action=list&id=1')",
            'linkMethod' => 'javascript',
            'btnClass' => 'iframe',
            'auth' => true,
        ];

        yield 'patient/card rx empty' => [
            'patient/card/rx.html.twig',
            $rxCard + ['prescriptions' => []],
            $fixtureDir . '/rx-card-empty.html',
        ];

        yield 'patient/card rx escapes HTML in a row' => [
            'patient/card/rx.html.twig',
            $rxCard + ['prescriptions' => [
                new PrescriptionCardRow('<b>Amoxicillin</b> & "clavulanate"', "500mg <i>1 tab</i> 'bid'", '30', 2, '2026-12-01 09:30:00'),
            ]],
            $fixtureDir . '/rx-card-escaped-row.html',
        ];

        // Allergies card on the patient dashboard: severe, life-threatening and fatal allergies come
        // first, and the rest follow in the order given, including one with no severity recorded.
        yield 'patient/card allergies puts severe ones first' => [
            'patient/card/allergies.html.twig',
            [
                'title' => 'Allergies',
                'card_container_class_list' => ['flex-fill', 'mx-1', 'card'],
                'id' => 'allergy_ps_expand',
                'forceAlwaysOpen' => false,
                'initiallyCollapsed' => false,
                'btnLabel' => 'Edit',
                'btnLink' => 'return load_location("/interface/patient_file/summary/stats_full.php?active=all&category=allergy")',
                'linkMethod' => 'javascript',
                'auth' => true,
                'listTouched' => true,
                'list' => [
                    ['title' => 'Latex', 'severity_al' => 'mild', 'reaction_title' => 'Hives'],
                    ['title' => 'Peanuts', 'severity_al' => '', 'reaction_title' => 'Anaphylaxis'],
                    ['title' => 'Sulfa', 'severity_al' => 'moderate_to_severe', 'reaction_title' => 'Rash'],
                    ['title' => 'Penicillin', 'severity_al' => 'life_threatening_severity', 'reaction_title' => 'Anaphylaxis'],
                    ['title' => 'Shellfish', 'severity_al' => 'severe', 'reaction_title' => 'Swelling'],
                ],
            ],
            $fixtureDir . '/allergies-card-severe-first.html',
        ];

        // Medical Problems and Medications cards on the patient dashboard. With Scroll Long Dashboard
        // Lists off (the default) the list is a plain container, as before; on, it carries pami-scroll
        // (height-capped in demographics.php, lifted for print) and can take focus as a named region.
        $issueCard = [
            'card_container_class_list' => ['flex-fill', 'mx-1', 'card'],
            'forceAlwaysOpen' => false,
            'initiallyCollapsed' => false,
            'linkMethod' => 'javascript',
            'listTouched' => true,
            'auth' => true,
            'btnLabel' => 'Edit',
        ];
        $problems = $issueCard + [
            'title' => 'Medical Problems',
            'id' => 'medical_problem_ps_expand',
            'btnLink' => "return load_location('/interface/patient_file/summary/stats_full.php?active=all&category=medical_problem')",
            'list' => [['title' => 'Hypertension'], ['title' => 'Type 2 diabetes']],
        ];

        yield 'patient/card medical problems, lists not scrolled' => [
            'patient/card/medical_problems.html.twig',
            $problems,
            $fixtureDir . '/medical-problems-card.html',
        ];

        yield 'patient/card medical problems, long lists scroll' => [
            'patient/card/medical_problems.html.twig',
            $problems + ['scrollLongList' => true],
            $fixtureDir . '/medical-problems-card-scroll.html',
        ];

        yield 'patient/card medication, long lists scroll' => [
            'patient/card/medication.html.twig',
            $issueCard + [
                'title' => 'Medications',
                'id' => 'medication_ps_expand',
                'btnLink' => "return load_location('/interface/patient_file/summary/stats_full.php?active=all&category=medication')",
                'list' => [['title' => 'Lisinopril', 'drug_dosage_instructions' => '10 mg daily']],
                'scrollLongList' => true,
            ],
            $fixtureDir . '/medication-card-scroll.html',
        ];

        // Questionnaire availability manager. The view comes from the controller itself,
        // fed by in-memory fakes, so the fixtures cover the real view model as well as the
        // markup: the grid alone, the limits panel open, a limit being edited, and an empty
        // repository.
        yield 'super/questionnaire_availability grid' => [
            'super/questionnaire_availability.html.twig',
            self::availabilityView(null, null, new PostOutcome(notices: ['Saved 2 change(s)'])),
            $fixtureDir . '/questionnaire-availability-grid.html',
        ];

        yield 'super/questionnaire_availability limits panel' => [
            'super/questionnaire_availability.html.twig',
            self::availabilityView(50, null, new PostOutcome()),
            $fixtureDir . '/questionnaire-availability-limits.html',
        ];

        yield 'super/questionnaire_availability editing a limit' => [
            'super/questionnaire_availability.html.twig',
            self::availabilityView(null, 4, new PostOutcome(errors: ['Another rule already has exactly these limits'])),
            $fixtureDir . '/questionnaire-availability-edit-limit.html',
        ];

        yield 'super/questionnaire_availability empty repository' => [
            'super/questionnaire_availability.html.twig',
            self::availabilityView(null, null, new PostOutcome(), new FakeAvailabilityService()),
            $fixtureDir . '/questionnaire-availability-empty.html',
        ];

        $importRuntime = ['stylesheet' => '/q.css', 'script' => '/q.js', 'version' => '8.5.0', 'strings' => '{}'];
        yield 'super/questionnaire_import administrator in the dashboard tab' => [
            'super/questionnaire_import.html.twig',
            [
                'csrfToken' => 'token',
                'runtime' => $importRuntime,
                'categories' => ['survey' => 'Survey', 'sdoh' => 'Social Determinants'],
                'surfaces' => [
                    ['value' => 'dashboard', 'label' => 'Patient dashboard', 'checked' => true],
                    ['value' => 'smart', 'label' => 'SMART launch', 'checked' => false],
                ],
                'canAssign' => true,
                'portalEnabled' => true,
                'showLoincNote' => true,
                'templateCategories' => ['' => 'General', 'questionnaire' => 'Questionnaire'],
                'templateCategory' => 'questionnaire',
                'isDialog' => false,
                'source' => '',
                // Another test can leave a webroot in the globals; pin it as the calendar cases do.
                'webroot' => '',
                'sections' => new CollapsedSections(),
            ],
            $fixtureDir . '/questionnaire-import-tab.html',
        ];

        yield 'super/questionnaire_import forms administrator in the portal dialog' => [
            'super/questionnaire_import.html.twig',
            [
                'csrfToken' => 'token',
                'runtime' => $importRuntime,
                'categories' => ['survey' => 'Survey'],
                'surfaces' => [],
                'canAssign' => false,
                'portalEnabled' => false,
                'showLoincNote' => false,
                'templateCategories' => [],
                'templateCategory' => '',
                'isDialog' => true,
                'source' => 'paste',
                // A user who folded the review away earlier.
                // Another test can leave a webroot in the globals; pin it as the calendar cases do.
                'webroot' => '',
                'sections' => new CollapsedSections(['questionnaire_import_review_expand']),
            ],
            $fixtureDir . '/questionnaire-import-dialog.html',
        ];

        yield 'super/questionnaire_preview active questionnaire' => [
            'super/questionnaire_preview.html.twig',
            ['runtime' => $importRuntime, 'name' => 'PHQ-9', 'questionnaireJson' => '{"resourceType":"Questionnaire"}'],
            $fixtureDir . '/questionnaire-preview.html',
        ];

        yield 'super/questionnaire_preview unavailable' => [
            'super/questionnaire_preview.html.twig',
            ['runtime' => $importRuntime, 'name' => '', 'questionnaireJson' => ''],
            $fixtureDir . '/questionnaire-preview-unavailable.html',
        ];

        yield 'patient/assessment/dashboard with assessments, history and SMART apps' => [
            AssessmentDashboardController::TEMPLATE,
            [
                ...AssessmentDashboardControllerTest::controller(
                    FakeAssessmentStore::sample(),
                    collapsed: ['questionnaire_category_unassigned_expand'],
                )->buildView(),
                // Another test can leave a webroot in the globals; pin it as the calendar cases do.
                'webroot' => '',
            ],
            $fixtureDir . '/assessment-dashboard.html',
        ];

        yield 'patient/assessment/dashboard without patients/med' => [
            AssessmentDashboardController::TEMPLATE,
            AssessmentDashboardControllerTest::controller(FakeAssessmentStore::sample(), authorized: false)->buildView(),
            $fixtureDir . '/assessment-dashboard-unauthorized.html',
        ];

        $workspace = new AssessmentWorkspaceController(
            new Environment(new ArrayLoader()),
            FakeAssessmentStore::sample(),
            new NativeQuestionnaireResponseProcessor(),
            7,
            'token',
            '/interface/forms/questionnaire_assessments/native_save.php',
            $importRuntime,
        );
        yield 'patient/assessment/workspace continuing a response' => [
            AssessmentWorkspaceController::TEMPLATE,
            $workspace->buildView(null, 'qr-11'),
            $fixtureDir . '/assessment-workspace.html',
        ];

        yield 'patient/assessment/workspace refused' => [
            AssessmentWorkspaceController::TEMPLATE,
            ['runtime' => $importRuntime, 'title' => 'Questionnaire Assessment', 'error' => 'Questionnaire response was not found.'],
            $fixtureDir . '/assessment-workspace-refused.html',
        ];

        foreach (PatientNameDisplay::cases() as $display) {
            yield 'interface/main/tabs/patient_name ' . $display->value => [
                'interface/main/tabs/patient_name.html.twig',
                ['display' => $display, 'openNewWindow' => true],
                $fixtureDir . '/patient-name-' . $display->value . '.html',
            ];
        }

        yield 'interface/main/tabs/patient_bar_encounters_flags' => [
            'interface/main/tabs/patient_bar_encounters_flags.html.twig',
            [],
            $fixtureDir . '/patient-bar-encounters-flags.html',
        ];

        $tasksCard = [
            // Another test can leave a webroot in the globals; pin it as the calendar cases do.
            'webroot' => '',
            'id' => 'card_tasks_expand',
            'now' => new \DateTimeImmutable('2026-12-06 09:30:00'),
            'listUrl' => '/interface/main/tasks/tasks.php?scope=all&pid=3',
            'newUrl' => '/interface/main/tasks/tasks.php?scope=all&pid=3&new=1',
            'mayCreate' => true,
            'rows' => [],
        ];
        $overdueTask = new TaskSummary(
            uuid: '9d1f3c52-6a0e-4b7a-8f51-0c2f6d4e7a10',
            description: 'Call with <results>',
            code: null,
            status: TaskStatus::Requested,
            priority: TaskPriority::Urgent,
            due: new \DateTimeImmutable('2026-12-01'),
            patientId: 3,
            patientName: null,
            patientPubpid: null,
            ownerType: null,
            ownerUserId: null,
            ownerName: null,
            queue: null,
            queueTitle: null,
            focusType: null,
            focusUuid: null,
            createdBy: null,
            authoredOn: new \DateTimeImmutable('2026-11-28'),
            statusReason: null,
            version: 1,
            requesterName: 'Ada',
        );
        yield 'patient/card/tasks with no open tasks' => [
            'patient/card/tasks.html.twig',
            [...$tasksCard, 'title' => 'No open tasks', 'initiallyCollapsed' => true, 'total' => 0, 'overdue' => 0],
            $fixtureDir . '/tasks-card-empty.html',
        ];
        yield 'patient/card/tasks with overdue tasks' => [
            'patient/card/tasks.html.twig',
            [...$tasksCard, 'title' => 'Tasks (7)', 'initiallyCollapsed' => false, 'rows' => [$overdueTask], 'total' => 7, 'overdue' => 2],
            $fixtureDir . '/tasks-card-overdue.html',
        ];

        $flagsCard = [
            'title' => 'Patient Flags',
            'id' => 'card_patient_flags_expand',
            'initiallyCollapsed' => false,
            'auth' => true,
            'pid' => 5,
            'flags' => [],
            'canSet' => true,
            'csrfToken' => 'token',
            'savedFlagId' => null,
            'error' => null,
            'errorFlagId' => null,
        ];
        yield 'patient/card/patient_flags with the settings icon' => [
            'patient/card/patient_flags.html.twig',
            [...$flagsCard, 'settingsUrl' => '/openemr/interface/super/patient_flags.php'],
            $fixtureDir . '/patient-flags-card-settings.html',
        ];
        yield 'patient/card/patient_flags without the settings icon' => [
            'patient/card/patient_flags.html.twig',
            [...$flagsCard, 'settingsUrl' => null],
            $fixtureDir . '/patient-flags-card-no-settings.html',
        ];
        $flagRow = [
            'description' => '',
            'abbreviation' => '',
            'requiresReason' => false,
            'validForDays' => null,
            'answer' => null,
            'lapsedAnswer' => null,
            'note' => '',
            'updatedBy' => '',
            'updatedAt' => null,
            'expiresAt' => null,
            'options' => [],
            'history' => [],
        ];
        yield 'patient/card/patient_flags with answered, lapsed and unanswered flags' => [
            'patient/card/patient_flags.html.twig',
            [
                ...$flagsCard,
                'settingsUrl' => null,
                'flags' => [
                    [
                        ...$flagRow,
                        'id' => 1,
                        'title' => 'Fall risk',
                        'description' => 'Patient may fall',
                        'abbreviation' => 'FALL',
                        'validForDays' => 90,
                        'answer' => ['title' => 'Yes', 'showsBadge' => true, 'badgeStyle' => 'warning', 'actionText' => 'Assist when walking'],
                        'note' => 'Uses a cane',
                        'updatedBy' => 'Administrator',
                        'updatedAt' => '2026-12-07 06:31:00',
                        'expiresAt' => '2027-03-07',
                        'options' => [
                            ['id' => 10, 'title' => 'Yes', 'selected' => true, 'retired' => false],
                            ['id' => 11, 'title' => 'No', 'selected' => false, 'retired' => false],
                        ],
                        'history' => [
                            ['oldAnswer' => null, 'newAnswer' => 'Yes', 'note' => 'Uses a cane', 'changedBy' => 'Administrator', 'changedAt' => '2026-12-07 06:31:00'],
                        ],
                    ],
                    [
                        ...$flagRow,
                        'id' => 2,
                        'title' => 'Flu vaccine',
                        'abbreviation' => 'FLU',
                        'lapsedAnswer' => 'Given',
                        'updatedBy' => 'Administrator',
                        'updatedAt' => '2025-10-01 09:00:00',
                        'expiresAt' => '2026-10-01',
                        'options' => [['id' => 20, 'title' => 'Given', 'selected' => false, 'retired' => false]],
                    ],
                    [
                        ...$flagRow,
                        'id' => 3,
                        'title' => 'Controlled substance',
                        'options' => [['id' => 30, 'title' => 'Yes', 'selected' => false, 'retired' => false]],
                    ],
                ],
            ],
            $fixtureDir . '/patient-flags-card-flags.html',
        ];

        yield 'interface/main/tabs/patient_name without opening in a new window' => [
            'interface/main/tabs/patient_name.html.twig',
            ['display' => PatientNameDisplay::LargeText, 'openNewWindow' => false],
            $fixtureDir . '/patient-name-no-new-window.html',
        ];

        $finderColumns = [['title' => 'Full Name', 'link' => true], ['title' => 'Date of Birth', 'link' => false]];
        $finder = [
            'oeContainer' => 'container-fluid',
            'oeBelowContainerDiv' => '',
            'pageHeading' => 'Patient Finder',
            'webroot' => '/openemr',
            'session' => ['site_id' => 'default'],
            'canAddPatient' => true,
            'columns' => $finderColumns,
            'recentColumns' => $finderColumns,
            'detailEnabled' => true,
            'canCustomize' => true,
            'newWindowAllowed' => true,
            'newWindowChecked' => true,
            'exactSearch' => '',
            'exactChecked' => false,
            'showInactiveChecked' => false,
            'fontSize' => PatientFinderFontSize::Normal->value,
            'fontSizes' => PatientFinderFontSize::menu(),
        ];
        yield 'patient_finder/finder with opening in a new window' => [
            'patient_finder/finder.html.twig',
            $finder,
            $fixtureDir . '/patient-finder-new-window.html',
        ];
        yield 'patient_finder/finder without opening in a new window' => [
            'patient_finder/finder.html.twig',
            ['newWindowAllowed' => false, 'newWindowChecked' => false] + $finder,
            $fixtureDir . '/patient-finder-no-new-window.html',
        ];

        $flowBoardToolbar = ['selectorsHidden' => false, 'dateRange' => false, 'newWindowAllowed' => true, 'openPatientIn' => 'newWindow'];
        yield 'patient_tracker/toolbar with opening in a new window' => [
            'patient_tracker/toolbar.html.twig',
            $flowBoardToolbar,
            $fixtureDir . '/flow-board-toolbar-new-window.html',
        ];
        yield 'patient_tracker/toolbar without opening in a new window' => [
            'patient_tracker/toolbar.html.twig',
            ['newWindowAllowed' => false, 'openPatientIn' => 'thisTab'] + $flowBoardToolbar,
            $fixtureDir . '/flow-board-toolbar-no-new-window.html',
        ];

        yield 'interface/main/messages/fax_attachment_link with a viewer' => [
            'interface/main/messages/fax_attachment_link.html.twig',
            [
                'title' => 'fax_attachment-42',
                'viewerRequest' => ['url' => '/openemr/viewFax?type=fax', 'fields' => ['csrf_token_form' => 'token', 'docid' => '42']],
            ],
            $fixtureDir . '/fax-attachment-link-with-viewer.html',
        ];

        yield 'interface/main/messages/fax_attachment_link without a viewer' => [
            'interface/main/messages/fax_attachment_link.html.twig',
            ['title' => 'fax_attachment-42', 'viewerRequest' => null],
            $fixtureDir . '/fax-attachment-link-without-viewer.html',
        ];

        yield 'forms/fee_sheet/ippf_save_close_button with charges, may check out' => [
            'forms/fee_sheet/ippf_save_close_button.html.twig',
            ['hasCharges' => true, 'canCheckout' => true],
            $fixtureDir . '/ippf-save-close-button-checkout.html',
        ];

        yield 'forms/fee_sheet/ippf_save_close_button with charges, may not check out' => [
            'forms/fee_sheet/ippf_save_close_button.html.twig',
            ['hasCharges' => true, 'canCheckout' => false],
            $fixtureDir . '/ippf-save-close-button-no-checkout.html',
        ];

        yield 'forms/fee_sheet/ippf_save_close_button without charges' => [
            'forms/fee_sheet/ippf_save_close_button.html.twig',
            ['hasCharges' => false, 'canCheckout' => true],
            $fixtureDir . '/ippf-save-close-button-no-charges.html',
        ];

        yield 'forms/fee_sheet/section_toggle open' => [
            'forms/fee_sheet/section_toggle.html.twig',
            ['section' => 'fee_sheet_select_code_expand', 'title' => 'Select Code', 'collapsed' => false],
            $fixtureDir . '/fee-sheet-section-toggle-open.html',
        ];

        yield 'forms/fee_sheet/section_toggle collapsed, with the save script' => [
            'forms/fee_sheet/section_toggle.html.twig',
            [
                'section' => 'fee_sheet_price_level_expand',
                'title' => 'Set <Price> Level',
                'collapsed' => true,
                'csrfToken' => 'test-token',
                'webroot' => '',
            ],
            $fixtureDir . '/fee-sheet-section-toggle-collapsed.html',
        ];
    }

    /**
     * The availability manager's template variables, built by its controller from fakes.
     *
     * @return array<string, mixed>
     */
    private static function availabilityView(
        ?int $selectedId,
        ?int $editId,
        PostOutcome $outcome,
        ?FakeAvailabilityService $service = null,
    ): array {
        $session = new Session(new MockArraySessionStorage());
        $session->set('csrf_private_key', 'render-test-key');
        $controller = new QuestionnaireAvailabilityController(
            $service ?? FakeAvailabilityService::sample(),
            new FakeAvailabilityLookups(),
            new Environment(new ArrayLoader()),
            $session,
            new NullLogger(),
            new CollapsedSections($selectedId !== null ? ['questionnaire_availability_category_rules_expand'] : []),
        );

        // Another test can leave a webroot in the globals; pin it as the calendar cases do.
        return [...$controller->buildView($selectedId, $editId, $outcome), 'webroot' => ''];
    }

    /**
     * Render each group's cells against core's default columns, the way the controller does.
     *
     * @param list<DuplicatePatientGroup> $groups
     *
     * @return list<DuplicatePatientGroup>
     *
     * @codeCoverageIgnore Only reached from the data provider, which runs before instrumentation.
     */
    private static function renderedGroups(array $groups): array
    {
        $columns = DuplicatePatientColumn::defaults();
        foreach ($groups as $group) {
            foreach ($group->getRows() as $row) {
                $row->renderCells($columns);
            }
        }

        return $groups;
    }

    /**
     * A patient_data row shaped the way DuplicatePatientRow expects.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     *
     * @codeCoverageIgnore Only reached from the data provider, which runs before instrumentation.
     */
    private static function duplicatePatientRow(array $overrides = []): array
    {
        return array_merge([
            'pid' => '1',
            'pubpid' => 'PUB1',
            'dupscore' => '13',
            'lname' => 'Nakamura',
            'fname' => 'Aiko',
            'mname' => 'R',
            'DOB' => '1984-11-02',
            'sex' => 'Female',
            'email' => 'aiko@example.com',
            'phone_home' => '555-1000',
            'phone_biz' => '',
            'phone_cell' => '555-2000',
            'regdate' => '2020-04-01',
            'street' => '12 Elm St',
        ], $overrides);
    }

    /**
     * @codeCoverageIgnore Only reached from the data provider, which runs before instrumentation.
     */
    private static function directMessageLogRecord(
        int $id,
        ?DirectMessageType $type,
        ?DirectMessageLogStatus $status,
        string $sender = 'sender@direct.example',
        ?string $statusChangedAt = '2026-01-05 09:30:00',
    ): DirectMessageLogRecord {
        return new DirectMessageLogRecord(
            id: $id,
            type: $type,
            createdAt: '2026-01-05 09:00:00',
            sender: $sender,
            recipient: 'recipient@direct.example',
            status: $status,
            statusChangedAt: $statusChangedAt,
        );
    }

    /**
     * Build and cache the Twig environment with stubs for isolated render testing.
     *
     * Stubs setupHeader() because the real implementation needs the kernel and
     * event dispatcher, which aren't available in isolated tests. Render tests
     * verify template structure, not header generation.
     */
    private static function twigEnvironment(): Environment
    {
        if (self::$twig !== null) {
            return self::$twig;
        }

        self::applyRenderingGlobals();
        self::applyAssetVersion();

        // Also load interface/ so encounter form templates resolve under the same
        // names they use in production, e.g. /forms/care_plan/templates/x.html.twig.
        $twigContainer = new TwigContainer(self::fileroot() . '/interface');
        $twig = $twigContainer->getTwig();

        // getListItemTitle() reads list_options from the database. Stub it so
        // templates resolving list values render isolated, with the lookup visible
        // in the fixture as [list_id:option_id].
        $twig->addFunction(new TwigFunction(
            'getListItemTitle',
            fn (string $listId, ?string $optionId): string => '[' . $listId . ':' . ($optionId ?? '') . ']',
        ));

        // Override setupHeader() before the first render initializes extensions.
        // The real function requires $kernel for event dispatching; the stub
        // returns an HTML comment so templates that extend base.html.twig
        // render without the full application bootstrap, and the fixture files
        // show exactly where the real function's output would appear.
        $twig->addFunction(new TwigFunction(
            'setupHeader',
            fn (): string => '<!-- setupHeader stub -->',
            ['is_safe' => ['html']]
        ));

        // The real csrfToken() returns a different token for every session, so
        // stub it with a fixed one to keep the fixtures stable.
        $twig->addFunction(new TwigFunction(
            'csrfToken',
            fn (string $subject = 'default', string $fieldName = '_token'): string => '<input type="hidden" name="' . $fieldName . '" value="test-csrf-token">',
        ));

        // jqueryDateTimePicker() requires library/js/xl/jquery-datetimepicker-*.js.php
        // through the kernel's src dir (or the srcdir global), neither of which exists
        // here. The stub keeps the call site visible in the fixture as a JS comment.
        $twig->addFunction(new TwigFunction(
            'jqueryDateTimePicker',
            fn (string $domSelector): string => '/* jqueryDateTimePicker stub: ' . $domSelector . ' */',
            ['is_safe' => ['html']]
        ));

        // PostCalendar templates use pc_sort_events and
        // pc_event_time_anchor — register the extension that supplies
        // them so calendar render cases parse and render correctly.
        $twig->addExtension(new PostCalendarTwigExtension());

        self::$twig = $twig;
        return $twig;
    }

    /**
     * Strip trailing whitespace from each line, and extra newlines from the end.
     *
     * The end-of-file-fixer pre-commit hook ends every fixture with one newline, so a template
     * that renders more must match it.
     */
    private static function normalizeTrailingWhitespace(string $text): string
    {
        $lines = implode("\n", array_map(rtrim(...), explode("\n", $text)));
        $body = rtrim($lines, "\n");
        return $body === $lines ? $body : $body . "\n";
    }

    /** @codeCoverageIgnore */
    private static function fileroot(): string
    {
        return dirname(__DIR__, 5);
    }
}
