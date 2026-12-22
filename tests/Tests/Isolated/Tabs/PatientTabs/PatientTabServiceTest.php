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

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Tabs\PatientTabs\EncounterNotForPatient;
use OpenEMR\Tabs\PatientTabs\PatientChangedDuringRequest;
use OpenEMR\Tabs\PatientTabs\PatientNotViewable;
use OpenEMR\Tabs\PatientTabs\PatientTabLimitReached;
use OpenEMR\Tabs\PatientTabs\PatientTabService;
use OpenEMR\Tabs\PatientTabs\PatientTabSet;
use OpenEMR\Tabs\PatientTabs\UnknownPatientTab;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
class PatientTabServiceTest extends TestCase
{
    private SessionWrapperFactory $factory;
    private ?SessionInterface $savedSession = null;
    private Session $session;
    private int $nextId = 0;
    /** @var list<int> patients the user may not view */
    private array $hidden = [];
    /** @var array<int, int> encounter => the patient it belongs to */
    private array $encounters = [500 => 10, 600 => 20];

    protected function setUp(): void
    {
        $this->factory = SessionWrapperFactory::getInstance();
        $active = (new \ReflectionClass($this->factory))->getProperty('activeSession')->getValue($this->factory);
        $this->savedSession = $active instanceof SessionInterface ? $active : null;
        $this->session = new Session(new MockArraySessionStorage());
        $this->factory->setActiveSession($this->session);
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass($this->factory))->getProperty('activeSession')->setValue($this->factory, $this->savedSession);
    }

    private function service(int $max = 2, bool $multiple = true): PatientTabService
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@1000');
            }
        };
        return new PatientTabService($clock, $max, fn(): string => 'tab' . ++$this->nextId, fn(int $pid): bool => !in_array($pid, $this->hidden, true), fn(int $encounter): ?int => $this->encounters[$encounter] ?? null, $multiple);
    }

    public function testOpeningAPatientMakesItTheSessionPatientAndLeavesTheTherapyGroup(): void
    {
        $this->session->set('therapy_group', 7);

        $set = $this->service()->open(10);

        self::assertSame('tab1', $set->activeId);
        self::assertSame(10, $this->session->get('pid'));
        self::assertSame(0, $this->session->get('encounter'));
        self::assertFalse($this->session->has('therapy_group'));
        self::assertSame($set->toSession(), $this->session->get(PatientTabService::SESSION_KEY));
    }

    public function testSwitchingBackRestoresThatPatientsEncounter(): void
    {
        $service = $this->service();
        $service->open(10);
        $service->setMainEncounter(10, '500');
        $service->open(20);
        self::assertSame(20, $this->session->get('pid'));

        $service->activate('tab1');

        self::assertSame(10, $this->session->get('pid'));
        self::assertSame(500, $this->session->get('encounter'));
    }

    public function testClosingTheShownPatientLeavesNoPatient(): void
    {
        $service = $this->service();
        $service->open(10);

        $set = $service->close('tab1');

        self::assertNull($set->activeId);
        self::assertSame(0, $this->session->get('pid'));
    }

    public function testClosingAHiddenPatientLeavesTheSessionPatientAndTherapyGroup(): void
    {
        $service = $this->service();
        $service->open(10);
        $service->open(20);
        $service->setMainEncounter(20, '900');
        $this->session->set('therapy_group', 7);

        $set = $service->close('tab1');

        self::assertSame('tab2', $set->activeId);
        self::assertSame(20, $this->session->get('pid'));
        self::assertSame('900', $this->session->get('encounter'));
        self::assertSame(7, $this->session->get('therapy_group'));
        self::assertSame($set->toSession(), $this->session->get(PatientTabService::SESSION_KEY));
    }

    public function testShowingNoPatientClearsTheSessionPatientAndKeepsThemOpen(): void
    {
        $service = $this->service();
        $service->open(10);
        $this->session->set('encounter', 500);
        $service->open(20);

        $set = $service->showNone();

        self::assertNull($set->activeId);
        self::assertCount(2, $set->tabs);
        self::assertSame(0, $this->session->get('pid'));
        self::assertSame(0, $this->session->get('encounter'));
        $service->activate('tab1');
        self::assertSame(10, $this->session->get('pid'));
    }

    public function testWithMultiplePatientTabsOffOpeningAnotherPatientReplacesTheOneOpen(): void
    {
        $service = $this->service(1, false);
        $service->open(10);

        self::assertFalse($service->isFull($this->session), 'A new patient replaces the one open, so it is never full');

        $set = $service->open(20);

        self::assertSame([20], array_map(static fn($tab) => $tab->pid, $set->tabs));
        self::assertSame(20, $this->session->get('pid'));
    }

    public function testWithMultiplePatientTabsOffAPageSettingThePidReplacesThePatientOpen(): void
    {
        $service = $this->service(1, false);
        $service->open(10);

        $set = $service->followMainPid(20);

        self::assertSame([20], array_map(static fn($tab) => $tab->pid, $set->tabs));
        self::assertSame(20, $this->session->get('pid'));
    }

    public function testOpeningOneOverTheMaxChangesNothing(): void
    {
        $service = $this->service(2);
        $service->open(10);
        $service->open(20);
        $before = $this->session->all();

        try {
            $service->open(30);
            self::fail('Opening a third patient with a max of 2 should be refused');
        } catch (PatientTabLimitReached $limit) {
            self::assertSame(2, $limit->max);
        }
        self::assertSame($before, $this->session->all());
        self::assertTrue($service->isFull($this->session));
    }

    public function testSwitchingToAClosedTabIsRefused(): void
    {
        $this->expectException(UnknownPatientTab::class);

        $this->service()->activate('gone');
    }

    public function testFollowingTheMainPidWritesThePatientWithTheTabList(): void
    {
        $this->session->set('therapy_group', 7);

        $set = $this->service()->followMainPid(10);

        self::assertSame('tab1', $set->activeId);
        self::assertSame(10, $this->session->get('pid'));
        self::assertSame(0, $this->session->get('encounter'));
        self::assertSame($set->toSession(), $this->session->get(PatientTabService::SESSION_KEY));
        // No patient was set before: a therapy group chart stays, as setPid() always did.
        self::assertSame(7, $this->session->get('therapy_group'));
    }

    public function testFollowingTheMainPidFromAPatientClosesATherapyGroupInTheSameWrite(): void
    {
        $service = $this->service();
        $service->open(10);
        $this->session->set('therapy_group', 7);

        $service->followMainPid(20);

        self::assertSame(20, $this->session->get('pid'));
        self::assertFalse($this->session->has('therapy_group'));
    }

    public function testFollowingTheMainPidBackToAnOpenPatientRestoresItsEncounter(): void
    {
        $service = $this->service();
        $service->open(10);
        $service->setMainEncounter(10, '500');
        $service->open(20);
        self::assertSame(0, $this->session->get('encounter'));

        $set = $service->followMainPid(10);

        self::assertSame('tab1', $set->activeId);
        self::assertSame(10, $this->session->get('pid'));
        self::assertSame(500, $this->session->get('encounter'));
    }

    public function testFollowingTheMainPidOverTheMaxChangesNothing(): void
    {
        $service = $this->service(1);
        $service->open(10);
        $before = $this->session->all();

        try {
            $service->followMainPid(20);
            self::fail('A second patient with a max of 1 should be refused');
        } catch (PatientTabLimitReached) {
            self::assertSame($before, $this->session->all());
        }
    }

    public function testClearingTheMainPidClosesTheShownPatient(): void
    {
        $service = $this->service();
        $service->open(10);

        $set = $service->followMainPid(0);

        self::assertSame([], $set->tabs);
        self::assertSame(0, $this->session->get('pid'));
    }

    public function testAPatientTheUserMayNotViewGetsNoTabEitherWay(): void
    {
        $service = $this->service();
        $service->open(10);
        $this->hidden = [20];
        $before = $this->session->all();

        foreach (['open' => $service->open(...), 'a page setting the pid' => $service->followMainPid(...)] as $way => $opening) {
            try {
                $opening(20);
                self::fail('Opening a patient the user may not view should be refused: ' . $way);
            } catch (PatientNotViewable) {
                self::assertSame($before, $this->session->all(), $way);
            }
        }
    }

    public function testAPatientAlreadyOpenIsAskedAgainEveryWay(): void
    {
        $service = $this->service();
        $service->open(10);
        $service->open(20);
        // What the user may view changed after the tab opened.
        $this->hidden = [10];
        $before = $this->session->all();

        foreach (['open' => fn(): PatientTabSet => $service->open(10), 'switch' => fn(): PatientTabSet => $service->activate('tab1'), 'a page setting the pid' => fn(): PatientTabSet => $service->followMainPid(10)] as $way => $switching) {
            try {
                $switching();
                self::fail('Switching to a patient the user may no longer view should be refused: ' . $way);
            } catch (PatientNotViewable) {
                self::assertSame($before, $this->session->all(), $way);
            }
        }
    }

    public function testSettingTheSamePatientAgainKeepsTheSessionEncounter(): void
    {
        $service = $this->service();
        $service->open(10);
        // A page set the encounter without telling the tabs.
        $this->session->set('encounter', 700);

        $set = $service->followMainPid(10);

        self::assertSame(700, $this->session->get('encounter'));
        self::assertSame(700, $set->active()?->encounter, 'The tab takes the session encounter');
    }

    public function testSettingTheEncounterWritesTheSessionAndTheShownPatientsTab(): void
    {
        $service = $this->service();
        $service->open(10);
        $service->open(20);
        $service->activate('tab1');

        $service->setMainEncounter(10, '500');

        self::assertSame('500', $this->session->get('encounter'));
        $tabs = $service->current($this->session);
        self::assertSame(500, $tabs->find('tab1')?->encounter);
        self::assertSame(0, $tabs->find('tab2')?->encounter);
    }

    public function testAPatientSwitchDuringTheRequestRefusesItsEncounter(): void
    {
        $service = $this->service();
        $service->open(10);
        // The request started for patient 10; the user switched to 20 while it ran.
        $service->open(20);
        $before = $this->session->all();

        try {
            $service->setMainEncounter(10, '500');
            self::fail("A request for patient 10 must not set an encounter once 20 is shown");
        } catch (PatientChangedDuringRequest) {
        }
        self::assertSame($before, $this->session->all(), 'Neither patient gets the encounter');
    }

    public function testAnotherPatientsEncounterIsRefused(): void
    {
        $service = $this->service();
        $service->open(10);
        $before = $this->session->all();

        try {
            $service->setMainEncounter(10, '600');
            self::fail("Patient 20's encounter must not become patient 10's");
        } catch (EncounterNotForPatient) {
        }
        self::assertSame($before, $this->session->all());
    }

    public function testANumberThatIsNoEncounterIsKeptAsGiven(): void
    {
        // setEncounter(0) falls back to today's date, which is no encounter.
        $service = $this->service();
        $service->open(10);

        $service->setMainEncounter(10, '20261213');

        self::assertSame('20261213', $this->session->get('encounter'));
        self::assertSame(20261213, $service->current($this->session)->find('tab1')?->encounter);
    }

    public function testATherapyGroupEncounterLeavesThePatientTabsAlone(): void
    {
        $service = $this->service();
        $service->open(10);
        $service->close('tab1');
        $tabsBefore = $this->session->get(PatientTabService::SESSION_KEY);

        $service->setMainEncounter(0, '600');

        self::assertSame('600', $this->session->get('encounter'));
        self::assertSame($tabsBefore, $this->session->get(PatientTabService::SESSION_KEY));
    }

    public function testTheWindowInUseIsKept(): void
    {
        $service = $this->service();
        self::assertNull($service->currentWindow($this->session));

        $service->claimWindow('w1');

        self::assertSame('w1', $service->currentWindow($this->session));
    }

    public function testTheMaxIsAtLeastOne(): void
    {
        self::assertSame(1, $this->service(0)->maxOpen());
        self::assertSame(4, $this->service(4)->maxOpen());
    }

    public function testTabIdsAreLongAndDiffer(): void
    {
        $first = PatientTabService::newTabId();

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first);
        self::assertNotSame($first, PatientTabService::newTabId());
    }
}
