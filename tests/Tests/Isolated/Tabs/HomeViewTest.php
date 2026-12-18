<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs;

use OpenEMR\Tabs\HomeView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class HomeViewTest extends TestCase
{
    /**
     * @param list<string> $access the access granted, as "section/value"
     * @param list<string> $globalsSet
     * @param list<HomeView> $expected
     */
    #[DataProvider('availabilityProvider')]
    public function testWhichViewsAreAvailable(array $access, array $globalsSet, array $expected): void
    {
        $views = HomeView::available(
            static fn(string $section, string $value): bool => in_array($section . '/' . $value, $access, true),
            static fn(string $global): bool => in_array($global, $globalsSet, true),
        );

        self::assertSame($expected, $views);
    }

    /**
     * @return array<string, array{list<string>, list<string>, list<HomeView>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function availabilityProvider(): array
    {
        $all = ['patients/appt', 'patients/demo'];
        return [
            'all, in badge order' => [$all, [], [HomeView::Calendar, HomeView::Finder, HomeView::FlowBoard]],
            'no appointment access' => [['patients/demo'], [], [HomeView::Finder]],
            'no demographics access' => [['patients/appt'], [], [HomeView::Calendar, HomeView::FlowBoard]],
            'no access' => [[], [], []],
            'calendar turned off also turns off the flow board' => [$all, ['disable_calendar'], [HomeView::Finder]],
            'flow board turned off' => [$all, ['disable_pat_trkr'], [HomeView::Calendar, HomeView::Finder]],
        ];
    }

    public function testEachViewOpensItsPage(): void
    {
        self::assertSame('/interface/main/main_info.php', HomeView::Calendar->url());
        self::assertSame('/interface/main/finder/dynamic_finder.php', HomeView::Finder->url());
        self::assertSame('/interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1', HomeView::FlowBoard->url());
    }
}
