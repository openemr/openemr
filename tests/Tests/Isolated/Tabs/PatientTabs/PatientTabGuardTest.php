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

        $refusal = (new PatientTabGuard())->check($request, $tabs, 'w1', 'other tab', 'other window');

        self::assertSame($expectedStatus, $refusal?->getStatusCode());
    }

    public function testNoWindowClaimedYetLetsAnyWindowThrough(): void
    {
        $request = Request::create('/x', 'POST', ['oe_window' => 'w2']);

        self::assertNull((new PatientTabGuard())->check($request, PatientTabSet::empty(), null, 'tab', 'window'));
    }

    public function testAjaxRefusalIsJson(): void
    {
        $request = Request::create('/x', 'POST', server: ['HTTP_X_OPENEMR_PATIENT_TAB' => 'a']);
        $tabs = PatientTabSet::empty()->open(10, 'a', 1, 4)->open(20, 'b', 2, 4);

        $refusal = (new PatientTabGuard())->check($request, $tabs, null, 'other tab', 'other window');

        self::assertNotNull($refusal);
        self::assertSame(
            ['error' => 'patient_tab_inactive', 'message' => 'other tab'],
            json_decode((string) $refusal->getContent(), true),
        );
    }
}
