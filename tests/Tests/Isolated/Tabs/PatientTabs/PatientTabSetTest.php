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

use OpenEMR\Tabs\PatientTabs\PatientTabLimitReached;
use OpenEMR\Tabs\PatientTabs\PatientTabSet;
use OpenEMR\Tabs\PatientTabs\UnknownPatientTab;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class PatientTabSetTest extends TestCase
{
    public function testOpeningPatientsMakesEachActive(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->open(20, 'b', 200, 4);

        self::assertSame(['a', 'b'], array_map(static fn($tab) => $tab->id, $set->tabs));
        self::assertSame('b', $set->activeId);
        self::assertSame(20, $set->active()?->pid);
    }

    public function testOpeningAnOpenPatientSwitchesToItsTab(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->open(20, 'b', 200, 4)->open(10, 'c', 300, 4);

        self::assertCount(2, $set->tabs);
        self::assertSame('a', $set->activeId);
        self::assertSame(300, $set->find('a')?->lastUsed);
    }

    public function testOpeningOneTooManyIsRefused(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 2)->open(20, 'b', 200, 2);

        $this->expectException(PatientTabLimitReached::class);
        $set->open(30, 'c', 300, 2);
    }

    public function testActivatingAnUnknownTabIsRefused(): void
    {
        $this->expectException(UnknownPatientTab::class);
        PatientTabSet::empty()->open(10, 'a', 100, 4)->activate('nope', 200);
    }

    public function testEachTabKeepsItsOwnEncounter(): void
    {
        $set = PatientTabSet::empty()
            ->open(10, 'a', 100, 4)->followMainEncounter(5)
            ->open(20, 'b', 200, 4)->followMainEncounter(7);

        self::assertSame(5, $set->find('a')?->encounter);
        self::assertSame(7, $set->activate('b', 300)->active()?->encounter);
        self::assertSame(5, $set->activate('a', 300)->active()?->encounter);
    }

    public function testClosingTheActiveTabLeavesNoPatientActive(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->open(20, 'b', 200, 4)->close('b');

        self::assertNull($set->activeId);
        self::assertSame(['a'], array_map(static fn($tab) => $tab->id, $set->tabs));
    }

    public function testShowingNoPatientKeepsEveryPatientOpen(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->open(20, 'b', 200, 4)->showNone();

        self::assertNull($set->activeId);
        self::assertSame(['a', 'b'], array_map(static fn($tab) => $tab->id, $set->tabs));
        self::assertSame('a', $set->activate('a', 300)->activeId);
    }

    public function testOpeningAloneReplacesThePatientOpen(): void
    {
        $set = PatientTabSet::empty()->openAlone(10, 'a', 100)->openAlone(20, 'b', 200);

        self::assertSame('b', $set->activeId);
        self::assertSame([20], array_map(static fn($tab) => $tab->pid, $set->tabs));
    }

    public function testOpeningTheSamePatientAloneKeepsTheirTab(): void
    {
        $set = PatientTabSet::empty()->openAlone(10, 'a', 100)->showNone()->openAlone(10, 'b', 200);

        self::assertSame('a', $set->activeId);
        self::assertSame([['a', 10, 200]], array_map(static fn($tab): array => [$tab->id, $tab->pid, $tab->lastUsed], $set->tabs));
    }

    public function testFollowingTheMainPidAloneReplacesThePatientOpen(): void
    {
        $set = PatientTabSet::empty()->openAlone(10, 'a', 100)->followMainPid(30, 'x', 200, 1, true);

        self::assertSame('x', $set->activeId);
        self::assertSame([30], array_map(static fn($tab) => $tab->pid, $set->tabs));
    }

    public function testFollowingTheMainPidOpensANewTab(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->followMainPid(30, 'x', 200, 4);

        self::assertSame('x', $set->activeId);
        self::assertSame([10, 30], array_map(static fn($tab) => $tab->pid, $set->tabs));
    }

    public function testFollowingTheMainPidAtTheLimitIsRefusedAndNeverRepointsATab(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 1)->followMainEncounter(5);

        try {
            $set->followMainPid(30, 'x', 200, 1);
            self::fail('Expected the limit to be reached');
        } catch (PatientTabLimitReached) {
        }

        $active = $set->active();
        self::assertNotNull($active);
        self::assertSame(10, $active->pid);
        self::assertSame(5, $active->encounter);
    }

    public function testFollowingTheMainPidAtTheLimitWithNoActiveTabIsRefused(): void
    {
        $set = PatientTabSet::fromSession([
            'active' => null,
            'tabs' => [
                ['id' => 'a', 'pid' => 10, 'encounter' => 0, 'lastUsed' => 100],
                ['id' => 'b', 'pid' => 20, 'encounter' => 0, 'lastUsed' => 200],
            ],
        ]);

        $this->expectException(PatientTabLimitReached::class);
        $set->followMainPid(30, 'x', 300, 2);
    }

    public function testFollowingTheMainPidToAnOpenPatientSwitchesToIt(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->open(20, 'b', 200, 4)->followMainPid(10, 'x', 300, 4);

        self::assertSame('a', $set->activeId);
        self::assertCount(2, $set->tabs);
    }

    public function testFollowingTheMainPidWithNoActiveTabAddsOne(): void
    {
        $set = PatientTabSet::empty()->followMainPid(10, 'x', 100, 4);

        self::assertSame('x', $set->activeId);
        self::assertSame(10, $set->active()?->pid);
    }

    public function testFollowingAClearedPidClosesTheActiveTab(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->open(20, 'b', 200, 4)->followMainPid(0, 'x', 300, 4);

        self::assertNull($set->activeId);
        self::assertSame(['a'], array_map(static fn($tab) => $tab->id, $set->tabs));
    }

    public function testRoundTripsThroughTheSession(): void
    {
        $set = PatientTabSet::empty()->open(10, 'a', 100, 4)->followMainEncounter(5)->open(20, 'b', 200, 4);

        self::assertEquals($set, PatientTabSet::fromSession($set->toSession()));
    }

    public function testUnreadableSessionDataIsDropped(): void
    {
        $set = PatientTabSet::fromSession([
            'active' => 'gone',
            'tabs' => [
                ['id' => 'a', 'pid' => 10, 'encounter' => 0, 'lastUsed' => 1],
                ['id' => 'b', 'pid' => '20', 'encounter' => 0, 'lastUsed' => 1],
                ['id' => 'c', 'pid' => 10, 'encounter' => 0, 'lastUsed' => 1],
                'junk',
            ],
        ]);

        self::assertSame(['a'], array_map(static fn($tab) => $tab->id, $set->tabs));
        self::assertNull($set->activeId);
        self::assertEquals(PatientTabSet::empty(), PatientTabSet::fromSession('not an array'));
    }
}
