<?php

/**
 * AclExtended::iHaveGroupPermissions() and iHavePermissionsOf() compare the signed-in user's
 * permissions with those of a group or of another user. A denied permission is not held, and
 * a denial takes precedence over an allowed entry, as in AclMain::aclCheckCore().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Common\Acl;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Gacl\GaclApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AclExtendedHeldPermissionsTest extends TestCase
{
    private const ME = 'fixture-held-me';
    private const OTHER = 'fixture-held-other';
    private const ALLOW = true;
    private const DENY = false;

    private GaclApi $gacl;
    private mixed $priorUser;

    /** @var array<string, int> ids by title */
    private array $groups = [];

    protected function setUp(): void
    {
        $this->gacl = new GaclApi();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->priorUser = $session->get('authUser');
        $session->set('authUser', self::ME);
        foreach ([self::ME, self::OTHER] as $username) {
            $this->gacl->add_object('users', $username, $username, 10, 0, 'ARO');
        }
        AclExtended::clearUserPermissionsCache();
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->groups) as $title) {
            $acls = $this->gacl->search_acl(false, false, false, false, $title, false, false, false, false);
            self::assertIsArray($acls);
            foreach ($acls as $acl) {
                self::assertIsNumeric($acl);
                $this->gacl->del_acl((int)$acl);
            }
        }
        foreach ([self::ME, self::OTHER] as $username) {
            $this->gacl->del_object($this->gacl->get_object_id('users', $username, 'ARO'), 'ARO', true);
        }
        foreach (array_reverse($this->groups) as $group) {
            $this->gacl->del_group($group, true, 'ARO');
        }
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $this->priorUser);
        AclExtended::clearUserPermissionsCache();
    }

    /**
     * Adds a group with entries for patients/med, and optionally a user in it.
     *
     * @param list<array{string, bool}> $entries  return value and whether it is allowed
     * @param list<array{string, bool}> $disabled the same, for entries that are disabled
     * @param string                    $parent   title of the group to put it under
     */
    private function addGroup(string $title, array $entries, string $member = '', array $disabled = [], string $parent = ''): void
    {
        $parentId = $parent === '' ? $this->gacl->get_root_group_id() : $this->groups[$parent];
        $group = $this->gacl->add_group(str_replace(' ', '-', strtolower($title)), $title, $parentId, 'ARO');
        $this->groups[$title] = $group;
        foreach ([1 => $entries, 0 => $disabled] as $enabled => $rows) {
            foreach ($rows as [$returnValue, $allow]) {
                $acl = $this->gacl->add_acl(['patients' => ['med']], [], [$group], null, null, $allow ? 1 : 0, $enabled, $returnValue, 'fixture');
                self::assertNotFalse($acl, $title . ' entry added');
            }
        }
        if ($member !== '') {
            self::assertTrue($this->gacl->add_group_object($group, 'users', $member, 'ARO'), $member . ' in ' . $title);
        }
    }

    /**
     * @return iterable<string, array{list<list<array{string, bool}>>, list<array{string, bool}>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function groupEntries(): iterable
    {
        $allowWrite = ['write', self::ALLOW];
        $denyWrite = ['write', self::DENY];
        $allowView = ['view', self::ALLOW];
        $denyView = ['view', self::DENY];
        yield 'allowed' => [[[$allowWrite]], [$allowWrite], true];
        yield 'no entry' => [[[]], [$allowWrite], false];
        yield 'denied' => [[[$denyWrite]], [$allowWrite], false];
        yield 'allowed in one group and denied in another' => [[[$allowWrite], [$denyWrite]], [$allowWrite], false];
        yield 'denied in one group and allowed in another' => [[[$denyWrite], [$allowWrite]], [$allowWrite], false];
        yield 'write includes view' => [[[$allowWrite]], [$allowView], true];
        yield 'denied write does not include view' => [[[$denyWrite]], [$allowView], false];
        yield 'write with view denied' => [[[$allowWrite, $denyView]], [$allowView], false];
        yield 'view with write denied' => [[[$allowView, $denyWrite]], [$allowView], true];
        yield 'a denial gives nothing to hold' => [[[]], [$denyWrite], true];
    }

    /**
     * @param list<list<array{string, bool}>> $mine   entries of each of the signed-in user's groups
     * @param list<array{string, bool}>       $theirs entries of the group compared with
     */
    #[DataProvider('groupEntries')]
    public function testOnlyAllowedPermissionsAreHeld(array $mine, array $theirs, bool $held): void
    {
        foreach ($mine as $i => $entries) {
            $this->addGroup('Fixture Held Mine ' . $i, $entries, self::ME);
        }
        $this->addGroup('Fixture Held Theirs', $theirs, self::OTHER);

        self::assertSame($held, AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertSame($held, AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testADisabledDenialDoesNotHideAGrant(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME);
        $this->addGroup('Fixture Held Theirs', [['write', self::ALLOW]], self::OTHER, [['write', self::DENY]]);

        self::assertFalse(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testADisabledGrantIsNotHeld(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME, [['write', self::ALLOW]]);
        $this->addGroup('Fixture Held Theirs', [['write', self::ALLOW]], self::OTHER);

        self::assertFalse(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testADenialForTheUserAloneCounts(): void
    {
        $this->addGroup('Fixture Held Mine', [['write', self::ALLOW]], self::ME);
        $this->addGroup('Fixture Held Theirs', [['write', self::ALLOW]], self::OTHER);
        $this->addUserEntry(self::ME, ['patients', 'med'], self::DENY);

        self::assertFalse(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testAGrantForTheOtherUserAloneCounts(): void
    {
        $this->addGroup('Fixture Held Shared', [], self::ME);
        $this->joinGroup('Fixture Held Shared', self::OTHER);
        self::assertTrue(AclExtended::iHavePermissionsOf(self::OTHER));

        $this->addUserEntry(self::OTHER, ['patients', 'med'], self::ALLOW);
        AclExtended::clearUserPermissionsCache();

        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testASuperuserGrantForTheOtherUserAloneCounts(): void
    {
        $this->addGroup('Fixture Held Shared', [], self::ME);
        $this->joinGroup('Fixture Held Shared', self::OTHER);
        $this->addUserEntry(self::OTHER, ['admin', 'super'], self::ALLOW);

        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testADenialForTheOtherUserAloneGivesNothingToHold(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME);
        $this->addGroup('Fixture Held Theirs', [['write', self::ALLOW]], self::OTHER);
        $this->addUserEntry(self::OTHER, ['patients', 'med'], self::DENY);

        self::assertTrue(AclExtended::iHavePermissionsOf(self::OTHER));
        self::assertFalse(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
    }

    public function testAGrantOnAParentGroupCounts(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME);
        $this->addGroup('Fixture Held Parent', [['write', self::ALLOW]]);
        $this->addGroup('Fixture Held Between', [], parent: 'Fixture Held Parent');
        $this->addGroup('Fixture Held Theirs', [], self::OTHER, parent: 'Fixture Held Between');

        self::assertFalse(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testADenialOnAParentGroupTakesPrecedence(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME);
        $this->addGroup('Fixture Held Parent', [['write', self::DENY]]);
        $this->addGroup('Fixture Held Theirs', [['write', self::ALLOW]], self::OTHER, parent: 'Fixture Held Parent');

        self::assertTrue(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertTrue(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testReturnValuesThatDifferInCaseAreSeparate(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME);
        $this->addGroup('Fixture Held Theirs', [['write', self::ALLOW]], self::OTHER);
        $this->addGroup('Fixture Held Upper', [['WRITE', self::DENY]], self::OTHER);

        self::assertTrue(AclMain::aclCheckCore('patients', 'med', self::OTHER, 'write'));
        self::assertFalse(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    public function testAGrantOnAChildGroupDoesNotCount(): void
    {
        $this->addGroup('Fixture Held Mine', [], self::ME);
        $this->addGroup('Fixture Held Theirs', [], self::OTHER);
        $this->addGroup('Fixture Held Child', [['write', self::ALLOW]], parent: 'Fixture Held Theirs');

        self::assertTrue(AclExtended::iHaveGroupPermissions('Fixture Held Theirs'));
        self::assertTrue(AclExtended::iHavePermissionsOf(self::OTHER));
    }

    private function joinGroup(string $title, string $username): void
    {
        self::assertTrue($this->gacl->add_group_object($this->groups[$title], 'users', $username, 'ARO'));
    }

    /**
     * Adds an entry for the user alone. GaclApi::add_acl() warns about its own debug text when
     * it is given users, so the entry is added for a group no one is in and then given to the user.
     *
     * @param array{string, string} $aco section and name
     */
    private function addUserEntry(string $username, array $aco, bool $allow): void
    {
        $this->addGroup('Fixture Held Entry', []);
        $added = $this->gacl->add_acl([$aco[0] => [$aco[1]]], [], [$this->groups['Fixture Held Entry']], null, null, $allow ? 1 : 0, 1, 'write', 'fixture');
        self::assertNotFalse($added);
        $acls = $this->gacl->search_acl(false, false, false, false, 'Fixture Held Entry', false, false, false, false);
        self::assertIsArray($acls);
        self::assertCount(1, $acls);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `gacl_aro_map` (`acl_id`, `section_value`, `value`) VALUES (?, 'users', ?)",
            [$acls[0], $username],
        );
    }
}
