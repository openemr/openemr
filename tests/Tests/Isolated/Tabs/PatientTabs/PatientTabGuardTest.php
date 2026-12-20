<?php

/**
 * PatientTabGuard: which requests it refuses, and how it says so.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs\PatientTabs;

use OpenEMR\Tabs\PatientTabs\PatientPageStamp;
use OpenEMR\Tabs\PatientTabs\PatientTabGuard;
use OpenEMR\Tabs\PatientTabs\PatientTabSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[Group('isolated')]
class PatientTabGuardTest extends TestCase
{
    private const KEY = 'session-key';

    /** @var list<string> messages logged by the guard */
    private static array $logged = [];

    protected function setUp(): void
    {
        self::$logged = [];
    }

    private static function session(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('csrf_private_key', self::KEY);
        return $session;
    }

    /**
     * @return array<string, array{Request, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function requestProvider(): array
    {
        $headers = static fn(array $h): Request => Request::create('/x', 'POST', server: array_combine(
            array_map(static fn(string $k): string => 'HTTP_' . strtoupper(str_replace('-', '_', $k)), array_keys($h)),
            array_values($h),
        ));
        $claim = static fn(array $post, string $script = '/openemr/library/ajax/set_pt.php'): Request => Request::create($script, 'POST', $post, server: [
            'SCRIPT_NAME' => $script,
            'SCRIPT_FILENAME' => '/var/www' . $script,
            'HTTP_X_OPENEMR_WINDOW' => 'w2',
            'HTTP_X_OPENEMR_WINDOW_CLAIM' => '1',
        ]);
        return [
            'names nothing' => [Request::create('/x', 'POST'), null],
            'active tab by header' => [$headers(['X-OpenEMR-Patient-Tab' => 'b']), null],
            'other tab by header' => [$headers(['X-OpenEMR-Patient-Tab' => 'a']), 409],
            'other tab by form field' => [Request::create('/x', 'POST', ['oe_patient_tab' => 'a']), 409],
            'closed tab' => [$headers(['X-OpenEMR-Patient-Tab' => 'gone']), 409],
            'window in use' => [$headers(['X-OpenEMR-Window' => 'w1']), null],
            'other window' => [$headers(['X-OpenEMR-Window' => 'w2']), 409],
            'other window by form field' => [Request::create('/x', 'POST', ['oe_window' => 'w2']), 409],
            'other window taking over' => [$claim(['mode' => 'patient_tabs', 'action' => 'claim_window']), null],
            'other window, claim header on another request' => [$claim(['mode' => 'patient_tabs', 'action' => 'open', 'pid' => '10']), 409],
            'other window, claim header on a page' => [$claim([]), 409],
            'other window, the whole claim sent to another page' => [$claim(['mode' => 'patient_tabs', 'action' => 'claim_window'], '/openemr/interface/main/main_screen.php'), 409],
        ];
    }

    #[DataProvider('requestProvider')]
    public function testCheck(Request $request, ?int $expectedStatus): void
    {
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, 'w1', self::session(), 'other tab', 'other window');

        self::assertSame($expectedStatus, $refusal?->getStatusCode());
    }

    public function testNoWindowClaimedYetLetsAnyWindowThrough(): void
    {
        $request = Request::create('/x', 'POST', ['oe_window' => 'w2']);

        self::assertNull(self::guard()->check($request, PatientTabSet::empty(), null, self::session(), 'tab', 'window'));
    }

    private static function guard(): PatientTabGuard
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                PatientTabGuardTest::noteLogged((string) $message);
            }
        };
        return new PatientTabGuard(new Environment(new ArrayLoader([
            'patient_tabs/not_saved.html.twig' => '{{ windowNotInUse ? "window" : "not saved" }}{{ stalePage|default(false) ? " stale" : "" }} {{ patientTab }}',
        ])), $logger);
    }

    public function testWithNoPatientShownEveryPatientTabIsRefused(): void
    {
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4)->showNone();

        foreach (['a', 'b'] as $tab) {
            $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => $tab]);
            $refusal = self::guard()->check($request, $tabs, null, self::session(), 'other tab', 'other window');
            self::assertSame(409, $refusal?->getStatusCode());
            self::assertSame($tab, $refusal->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
        }
        self::assertNull(self::guard()->check(Request::create('/x', 'POST'), $tabs, null, self::session(), 'other tab', 'other window'));
    }

    public function testATabRefusalNamesTheTab(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, null, self::session(), 'other tab', 'other window');

        self::assertSame('a', $refusal?->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
    }

    public function testARefusedFormPostGetsTheNotSavedPage(): void
    {
        $request = Request::create('/x', 'POST', ['oe_patient_tab' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, null, self::session(), 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertSame(409, $refusal->getStatusCode());
        self::assertSame('not saved a', $refusal->getContent());
        self::assertSame('a', $refusal->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
        self::assertStringStartsWith('text/html', (string) $refusal->headers->get('Content-Type'));
    }

    public function testAFormFromAWindowNoLongerInUseGetsTheNotSavedPage(): void
    {
        $request = Request::create('/x', 'POST', ['oe_window' => 'w2']);

        $refusal = self::guard()->check($request, PatientTabSet::empty(), 'w1', self::session(), 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertSame(409, $refusal->getStatusCode());
        self::assertSame('window ', $refusal->getContent());
        self::assertSame('1', $refusal->headers->get(PatientTabGuard::REFUSED_WINDOW_HEADER));
        self::assertStringStartsWith('text/html', (string) $refusal->headers->get('Content-Type'));
    }

    public function testAWindowRefusalNamesNoTab(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_WINDOW' => 'w2']);

        $refusal = self::guard()->check($request, PatientTabSet::empty(), 'w1', self::session(), 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertFalse($refusal->headers->has(PatientTabGuard::REFUSED_TAB_HEADER));
        self::assertSame('1', $refusal->headers->get(PatientTabGuard::REFUSED_WINDOW_HEADER), 'The window should learn it is not the one in use');
    }

    public function testAjaxRefusalIsJson(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, null, self::session(), 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertSame(
            ['error' => 'patient_tab_inactive', 'message' => 'other tab'],
            json_decode((string) $refusal->getContent(), true),
        );
    }

    public function testTheRequestsPatientTabIsReadFromTheHeaderOrTheForm(): void
    {
        self::assertSame('a', PatientTabGuard::requestTab(Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a'])));
        self::assertSame('b', PatientTabGuard::requestTab(Request::create('/x', 'POST', ['oe_patient_tab' => 'b'])));
        self::assertNull(PatientTabGuard::requestTab(Request::create('/x', 'POST')));
    }

    public function testARefusalForARequestNamingNoTabMarksNone(): void
    {
        // setEncounter() refusing a page load after a patient switch, from a page with no tag.
        $refusal = self::guard()->refusedTab(Request::create('/x', 'GET'), '', 'other tab');

        self::assertSame(409, $refusal->getStatusCode());
        self::assertSame('not saved ', $refusal->getContent());
        self::assertSame('', $refusal->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
    }

    public static function noteLogged(string $message): void
    {
        self::$logged[] = $message;
    }

    /**
     * Phil (10, tab a) and Wanda (20, tab b) open; Wanda shown.
     */
    private static function philAndWanda(): PatientTabSet
    {
        return PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);
    }

    public function testAPageBuiltForTheShownPatientPasses(): void
    {
        $stamp = (new PatientPageStamp('b', 20))->sign(self::KEY);
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'b', 'HTTP_X_OPENEMR_PATIENT_PAGE' => $stamp]);

        self::assertNull(self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window'));
    }

    public function testAPageBuiltForAnotherPatientInTheShownPatientsFrameIsRefused(): void
    {
        // A page built while Phil was shown now sits in Wanda's frame: her tag is active, but
        // the page holds Phil's data.
        $stamp = (new PatientPageStamp('a', 10))->sign(self::KEY);
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'b', 'HTTP_X_OPENEMR_PATIENT_PAGE' => $stamp]);

        $refusal = self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window');

        self::assertSame(409, $refusal?->getStatusCode());
        self::assertSame('b', $refusal->headers->get(PatientTabGuard::REFUSED_TAB_HEADER), "The refusal names Wanda's tab, where the page is");
    }

    public function testAFormBuiltForAnotherPatientIsToldToReopenTheChartNotToGoBack(): void
    {
        $stamp = (new PatientPageStamp('a', 10))->sign(self::KEY);
        $request = Request::create('/x', 'POST', ['oe_patient_tab' => 'b', 'oe_patient_page' => $stamp]);

        $refusal = self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window');

        self::assertSame('not saved stale b', $refusal?->getContent());
    }

    public function testAStampThatDoesNotNameTheTabsPatientIsRefused(): void
    {
        // Signed for Wanda's tab with Phil's pid: never made by the server for this session.
        $stamp = (new PatientPageStamp('b', 10))->sign(self::KEY);
        $request = Request::create('/x', 'POST', ['oe_patient_tab' => 'b', 'oe_patient_page' => $stamp]);

        self::assertSame(409, self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window')?->getStatusCode());
    }

    public function testAStampSignedForAnotherSessionIsRefused(): void
    {
        $stamp = (new PatientPageStamp('b', 20))->sign('another session');
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'b', 'HTTP_X_OPENEMR_PATIENT_PAGE' => $stamp]);

        $refusal = self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window');

        self::assertSame(409, $refusal?->getStatusCode());
        self::assertSame('b', $refusal->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
    }

    public function testAStampForAnotherPatientWithNoTabIsOnlyLoggedForNow(): void
    {
        // A shared tab (Calendar) or a popup: no patient tab named.
        $stamp = (new PatientPageStamp('a', 10))->sign(self::KEY);
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_PAGE' => $stamp]);

        self::assertNull(self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window'));
        self::assertCount(1, self::$logged);
    }

    public function testATagForAHiddenTabIsStillRefusedWhateverTheStamp(): void
    {
        $stamp = (new PatientPageStamp('b', 20))->sign(self::KEY);
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a', 'HTTP_X_OPENEMR_PATIENT_PAGE' => $stamp]);

        $refusal = self::guard()->check($request, self::philAndWanda(), null, self::session(), 'other tab', 'other window');

        self::assertSame('a', $refusal?->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
    }
}
