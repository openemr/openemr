<?php

/**
 * DB-backed tests for how a therapy group's saved forms are matched to the open group.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Forms;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\GroupAttendanceForm;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class GroupFormOwnerTest extends TestCase
{
    private const GROUP = 990001;
    private const OTHER_GROUP = 990002;
    private const ENCOUNTER = 990101;
    private const OTHER_ENCOUNTER = 990102;
    private const FORMDIR = 'group_attendance';

    private ?SessionInterface $savedSession = null;

    protected function setUp(): void
    {
        $factory = SessionWrapperFactory::getInstance();
        $active = (new \ReflectionClass($factory))->getProperty('activeSession')->getValue($factory);
        $this->savedSession = $active instanceof SessionInterface ? $active : null;
        $this->removeRows();
    }

    protected function tearDown(): void
    {
        $factory = SessionWrapperFactory::getInstance();
        (new \ReflectionClass($factory))->getProperty('activeSession')->setValue($factory, $this->savedSession);
        $this->removeRows();
    }

    private function removeRows(): void
    {
        $groups = [self::GROUP, self::OTHER_GROUP];
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE therapy_group_id IN (?, ?)', $groups);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_group_attendance WHERE group_id IN (?, ?)', $groups);
    }

    private function openGroupAs(string $username): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('pid', 0);
        $session->set('therapy_group', self::GROUP);
        $session->set('authUser', $username);
        SessionWrapperFactory::getInstance()->setActiveSession($session);
    }

    private function addRecord(int $group, int $encounter): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO form_group_attendance (date, group_id, authorized, encounter_id, activity) VALUES (NOW(), ?, 1, ?, 1)',
            [$group, $encounter],
        );
    }

    private function register(int $formId, int $group, int $encounter, int $deleted = 0): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_id, formdir, therapy_group_id, deleted) VALUES (NOW(), ?, ?, ?, ?, ?)',
            [$encounter, $formId, self::FORMDIR, $group, $deleted],
        );
    }

    #[Test]
    public function theOpenGroupOwnsItsFormsOnly(): void
    {
        $own = $this->addRecord(self::GROUP, self::ENCOUNTER);
        $this->register($own, self::GROUP, self::ENCOUNTER);
        $other = $this->addRecord(self::OTHER_GROUP, self::OTHER_ENCOUNTER);
        $this->register($other, self::OTHER_GROUP, self::OTHER_ENCOUNTER);
        $deleted = $this->addRecord(self::GROUP, self::ENCOUNTER);
        $this->register($deleted, self::GROUP, self::ENCOUNTER, deleted: 1);

        $this->openGroupAs('admin');
        $this->assertSame(['pid' => 0, 'encounter' => self::ENCOUNTER], EncounterFormAccess::fetchOpenFormOwner($own, self::FORMDIR, 0));
        $this->assertNull(EncounterFormAccess::fetchOpenFormOwner($other, self::FORMDIR, 0), "another group's form");
        $this->assertNull(EncounterFormAccess::fetchOpenFormOwner($deleted, self::FORMDIR, 0), 'a deleted form');
        $this->assertNull(EncounterFormAccess::fetchOpenFormOwner($own, self::FORMDIR, 42), 'a patient is open');
    }

    #[Test]
    public function aUserWithoutTheGroupEncounterLogFindsNoGroupForm(): void
    {
        $own = $this->addRecord(self::GROUP, self::ENCOUNTER);
        $this->register($own, self::GROUP, self::ENCOUNTER);

        $this->openGroupAs('group-form-owner-test-no-such-user');
        $this->assertNull(EncounterFormAccess::fetchOpenFormOwner($own, self::FORMDIR, 0));
    }

    #[Test]
    public function aFormRegisteredUnderAnotherGroupsRecordIsNotItsOwn(): void
    {
        $record = $this->addRecord(self::GROUP, self::ENCOUNTER);
        $this->register($record, self::GROUP, self::ENCOUNTER);
        // What two saves at once could leave behind: one id, registered for both groups.
        $this->register($record, self::OTHER_GROUP, self::OTHER_ENCOUNTER);

        $this->assertTrue(GroupAttendanceForm::hasOwnRecord($record, self::GROUP, self::ENCOUNTER));
        $this->assertFalse(GroupAttendanceForm::hasOwnRecord($record, self::OTHER_GROUP, self::OTHER_ENCOUNTER));
    }

    #[Test]
    public function aFormRegisteredInAnotherEncounterOfTheGroupIsNotItsOwn(): void
    {
        $record = $this->addRecord(self::GROUP, self::ENCOUNTER);
        $this->register($record, self::GROUP, self::OTHER_ENCOUNTER);
        $this->assertFalse(GroupAttendanceForm::hasOwnRecord($record, self::GROUP, self::OTHER_ENCOUNTER));

        $this->register($record, self::GROUP, self::ENCOUNTER);
        $this->assertTrue(GroupAttendanceForm::hasOwnRecord($record, self::GROUP, self::ENCOUNTER));
        $this->assertFalse(GroupAttendanceForm::hasOwnRecord($record, self::GROUP, self::OTHER_ENCOUNTER), 'the other encounter still has no record');
    }

    #[Test]
    public function anEncounterFindsItsOldestFormWithARecord(): void
    {
        $this->assertNull(GroupAttendanceForm::findId(self::GROUP, self::ENCOUNTER), 'no form yet');

        $other = $this->addRecord(self::OTHER_GROUP, self::OTHER_ENCOUNTER);
        $this->register($other, self::GROUP, self::ENCOUNTER);
        $this->assertNull(GroupAttendanceForm::findId(self::GROUP, self::ENCOUNTER), "another group's record");

        $first = $this->addRecord(self::GROUP, self::ENCOUNTER);
        $this->register($first, self::GROUP, self::ENCOUNTER);
        $this->register($this->addRecord(self::GROUP, self::ENCOUNTER), self::GROUP, self::ENCOUNTER);
        $this->assertSame($first, GroupAttendanceForm::findId(self::GROUP, self::ENCOUNTER));
    }
}
