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
        foreach ($this->groups as $group) {
            $this->gacl->del_group($group, true, 'ARO');
        }
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $this->priorUser);
        AclExtended::clearUserPermissionsCache();
    }

    /**
     * Adds a group with entries for patients/med, and optionally a user in it.
     *
     * @param list<array{string, bool}> $entries return value and whether it is allowed
     */
    private function addGroup(string $title, array $entries, string $member = ''): void
    {
        $group = $this->gacl->add_group(str_replace(' ', '-', strtolower($title)), $title, $this->gacl->get_root_group_id(), 'ARO');
        $this->groups[$title] = $group;
        foreach ($entries as [$returnValue, $allow]) {
            $acl = $this->gacl->add_acl(['patients' => ['med']], [], [$group], null, null, $allow ? 1 : 0, 1, $returnValue, 'fixture');
            self::assertNotFalse($acl, $title . ' entry added');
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
}
