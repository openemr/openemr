<?php

/**
 * Integration tests for LocalOidcAccountPolicy, the account checks an OIDC
 * session must pass each time it is refreshed.
 *
 * Uses the seeded admin user and restores every value it changes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Integration\Common\Auth\Oidc\Session;

use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Auth\Oidc\Session\LocalOidcAccountPolicy;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class LocalOidcAccountPolicyTest extends TestCase
{
    private const ISSUER = 'https://local-oidc-account-policy-test.example';
    private const SUBJECT = 'local-oidc-account-policy-test-subject';

    private ExternalIdentityRepository $repository;
    private LocalOidcAccountPolicy $policy;
    private int $adminId = 0;
    private mixed $originalActive = null;
    private ?ExternalIdentityMapping $originalLink = null;

    protected function setUp(): void
    {
        if (getenv('DISABLE_DATABASE') === '1') {
            self::markTestSkipped('Integration test requires database');
        }

        $row = QueryUtils::querySingleRow('SELECT `id`, `active` FROM `users` WHERE `username` = ?', ['admin']);
        $id = is_array($row) ? ($row['id'] ?? null) : null;
        if (!is_numeric($id)) {
            self::markTestSkipped('this install has no seeded admin user');
        }
        $this->adminId = (int) $id;
        $this->originalActive = $row['active'] ?? null;

        $this->repository = new ExternalIdentityRepository();
        $this->policy = new LocalOidcAccountPolicy($this->repository);
        $this->originalLink = $this->repository->findByUserId($this->adminId);
        $this->repository->save(ExternalIdentityMapping::create($this->adminId, self::ISSUER, self::SUBJECT));
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = 1 WHERE `id` = ?', [$this->adminId]);
    }

    protected function tearDown(): void
    {
        if ($this->adminId === 0) {
            return;
        }
        $this->repository->remove($this->adminId);
        if ($this->originalLink instanceof ExternalIdentityMapping) {
            $this->repository->save($this->originalLink);
        }
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = ? WHERE `id` = ?', [$this->originalActive, $this->adminId]);
    }

    public function testAllowsLinkedActiveUser(): void
    {
        self::assertNull($this->policy->denyReason($this->sessionIdentity()));
    }

    public function testDeniesUserDisabledSinceSignIn(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = 0 WHERE `id` = ?', [$this->adminId]);

        self::assertSame('user is not active', $this->policy->denyReason($this->sessionIdentity()));
    }

    public function testDeniesIdentityUnlinkedSinceSignIn(): void
    {
        $this->repository->remove($this->adminId);

        self::assertSame('external identity is no longer linked', $this->policy->denyReason($this->sessionIdentity()));
    }

    public function testDeniesIdentityRelinkedToAnotherUser(): void
    {
        // The link now names the admin, but the session belongs to someone else.
        $identity = new ExternalIdentityMapping($this->adminId + 1000, self::ISSUER, self::SUBJECT);

        self::assertSame('external identity is now linked to another user', $this->policy->denyReason($identity));
    }

    private function sessionIdentity(): ExternalIdentityMapping
    {
        return new ExternalIdentityMapping($this->adminId, self::ISSUER, self::SUBJECT);
    }
}
