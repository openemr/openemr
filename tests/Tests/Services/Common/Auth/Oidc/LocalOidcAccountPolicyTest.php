<?php

/**
 * LocalOidcAccountPolicy against a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Auth\Oidc\Session\LocalOidcAccountPolicy;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\ValidationUtils;
use PHPUnit\Framework\TestCase;

final class LocalOidcAccountPolicyTest extends TestCase
{
    private const ISSUER = 'https://oidc-policy-test.example';
    private const TEST_USERNAME = 'oidc-policy-test';
    private const MISSING_USER_ID = 990003;

    private LocalOidcAccountPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new LocalOidcAccountPolicy(new ExternalIdentityRepository());
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
    }

    public function testAllowsTheInstalledAdministrator(): void
    {
        $admin = $this->link(self::adminId(), 'admin-subject');

        self::assertNull($this->policy->denyReason($admin));
    }

    public function testDeniesAnIdentityNoLongerLinked(): void
    {
        $identity = new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'unlinked');

        self::assertSame('external identity is no longer linked', $this->policy->denyReason($identity));
    }

    public function testDeniesAnIdentityNowLinkedToAnotherUser(): void
    {
        $this->link(self::MISSING_USER_ID, 'moved');

        self::assertSame(
            'external identity is now linked to another user',
            $this->policy->denyReason(new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'moved')),
        );
    }

    public function testDeniesALinkToAMissingUser(): void
    {
        $identity = $this->link(self::MISSING_USER_ID, 'missing');

        self::assertSame('user is not in the user table', $this->policy->denyReason($identity));
    }

    public function testDeniesAnInactiveUser(): void
    {
        $identity = $this->link(self::insertUser(active: false), 'inactive');

        self::assertSame('user is not active', $this->policy->denyReason($identity));
    }

    public function testDeniesAUserInNoGroup(): void
    {
        $identity = $this->link(self::insertUser(active: true), 'groupless');

        self::assertSame('user does not belong to a group', $this->policy->denyReason($identity));
    }

    public function testDeniesAUserInNoAccessControlGroup(): void
    {
        $identity = $this->link(self::insertUser(active: true), 'aclless');
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `groups` (`name`, `user`) VALUES (?, ?)',
            ['Default', self::TEST_USERNAME],
            true,
        );

        self::assertSame('user is not in any phpGACL groups', $this->policy->denyReason($identity));
    }

    private function link(int $userId, string $subject): ExternalIdentityMapping
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `oidc_external_identity` (`user_id`, `issuer`, `external_id`) VALUES (?, ?, ?)',
            [$userId, self::ISSUER, $subject],
            true,
        );

        return new ExternalIdentityMapping($userId, self::ISSUER, $subject);
    }

    private static function adminId(): int
    {
        $id = QueryUtils::fetchSingleValue('SELECT `id` FROM `users` WHERE `username` = ?', 'id', ['admin']);
        $id = ValidationUtils::parsePositiveInt($id);
        self::assertNotNull($id);

        return $id;
    }

    private static function insertUser(bool $active): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO `users` (`username`, `active`, `authorized`) VALUES (?, ?, 0)',
            [self::TEST_USERNAME, $active ? 1 : 0],
        );
    }

    private function deleteTestRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `oidc_external_identity` WHERE `issuer` = ?',
            [self::ISSUER],
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE `user` = ?', [self::TEST_USERNAME]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `users` WHERE `username` = ?', [self::TEST_USERNAME]);
    }
}
