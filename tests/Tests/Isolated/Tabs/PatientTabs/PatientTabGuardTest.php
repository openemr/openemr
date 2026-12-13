<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs\PatientTabs;

use OpenEMR\Tabs\PatientTabs\PatientTabGuard;
use OpenEMR\Tabs\PatientTabs\PatientTabSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[Group('isolated')]
class PatientTabGuardTest extends TestCase
{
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
        return [
            'names nothing' => [Request::create('/x', 'POST'), null],
            'active tab by header' => [$headers(['X-OpenEMR-Patient-Tab' => 'b']), null],
            'other tab by header' => [$headers(['X-OpenEMR-Patient-Tab' => 'a']), 409],
            'other tab by form field' => [Request::create('/x', 'POST', ['oe_patient_tab' => 'a']), 409],
            'closed tab' => [$headers(['X-OpenEMR-Patient-Tab' => 'gone']), 409],
            'window in use' => [$headers(['X-OpenEMR-Window' => 'w1']), null],
            'other window' => [$headers(['X-OpenEMR-Window' => 'w2']), 409],
            'other window by form field' => [Request::create('/x', 'POST', ['oe_window' => 'w2']), 409],
            'other window taking over' => [$headers(['X-OpenEMR-Window' => 'w2', 'X-OpenEMR-Window-Claim' => '1']), null],
        ];
    }

    #[DataProvider('requestProvider')]
    public function testCheck(Request $request, ?int $expectedStatus): void
    {
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, 'w1', 'other tab', 'other window');

        self::assertSame($expectedStatus, $refusal?->getStatusCode());
    }

    public function testNoWindowClaimedYetLetsAnyWindowThrough(): void
    {
        $request = Request::create('/x', 'POST', ['oe_window' => 'w2']);

        self::assertNull(self::guard()->check($request, PatientTabSet::empty(), null, 'tab', 'window'));
    }

    private static function guard(): PatientTabGuard
    {
        return new PatientTabGuard(new Environment(new ArrayLoader([
            'patient_tabs/not_saved.html.twig' => '{{ windowNotInUse ? "window" : "not saved" }} {{ patientTab }}',
        ])));
    }

    public function testATabRefusalNamesTheTab(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, null, 'other tab', 'other window');

        self::assertSame('a', $refusal?->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
    }

    public function testARefusedFormPostGetsTheNotSavedPage(): void
    {
        $request = Request::create('/x', 'POST', ['oe_patient_tab' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, null, 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertSame(409, $refusal->getStatusCode());
        self::assertSame('not saved a', $refusal->getContent());
        self::assertSame('a', $refusal->headers->get(PatientTabGuard::REFUSED_TAB_HEADER));
        self::assertStringStartsWith('text/html', (string) $refusal->headers->get('Content-Type'));
    }

    public function testAFormFromAWindowNoLongerInUseGetsTheNotSavedPage(): void
    {
        $request = Request::create('/x', 'POST', ['oe_window' => 'w2']);

        $refusal = self::guard()->check($request, PatientTabSet::empty(), 'w1', 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertSame(409, $refusal->getStatusCode());
        self::assertSame('window ', $refusal->getContent());
        self::assertSame('1', $refusal->headers->get(PatientTabGuard::REFUSED_WINDOW_HEADER));
        self::assertStringStartsWith('text/html', (string) $refusal->headers->get('Content-Type'));
    }

    public function testAWindowRefusalNamesNoTab(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_WINDOW' => 'w2']);

        $refusal = self::guard()->check($request, PatientTabSet::empty(), 'w1', 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertFalse($refusal->headers->has(PatientTabGuard::REFUSED_TAB_HEADER));
        self::assertSame('1', $refusal->headers->get(PatientTabGuard::REFUSED_WINDOW_HEADER), 'The window should learn it is not the one in use');
    }

    public function testAjaxRefusalIsJson(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = self::guard()->check($request, $tabs, null, 'other tab', 'other window');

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
}
