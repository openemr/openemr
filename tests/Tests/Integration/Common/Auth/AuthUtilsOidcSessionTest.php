<?php

/**
 * Integration tests for AuthUtils::startOidcSession(), which starts a session
 * for the user an OIDC module names, after core's own account checks.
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

namespace OpenEMR\Tests\Integration\Common\Auth;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\TestCase;

final class AuthUtilsOidcSessionTest extends TestCase
{
    private const SESSION_KEYS = ['authUser', 'authPass', 'authUserID', 'authProvider', 'userauthorized'];

    private int $adminId = 0;
    private mixed $originalActive = null;

    /** @var array<string, mixed> */
    private array $originalSession = [];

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

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_KEYS as $key) {
            $this->originalSession[$key] = $session->get($key);
        }
    }

    protected function tearDown(): void
    {
        if ($this->adminId === 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = ? WHERE `id` = ?', [$this->originalActive, $this->adminId]);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ($this->originalSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    public function testStartsSessionForActiveUser(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = 1 WHERE `id` = ?', [$this->adminId]);

        self::assertTrue(AuthUtils::startOidcSession(self::identityFor($this->adminId)));

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        self::assertSame('admin', $session->get('authUser'));
        self::assertEquals($this->adminId, $session->get('authUserID'));
    }

    public function testRejectsInactiveUser(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = 0 WHERE `id` = ?', [$this->adminId]);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $session->set('authUser', null);

        self::assertFalse(AuthUtils::startOidcSession(self::identityFor($this->adminId)));
        self::assertNull($session->get('authUser'));
    }

    public function testRejectsUnknownUser(): void
    {
        $row = QueryUtils::querySingleRow('SELECT MAX(`id`) AS `max_id` FROM `users`');
        $maxId = is_array($row) && is_numeric($row['max_id'] ?? null) ? (int) $row['max_id'] : 0;

        self::assertFalse(AuthUtils::startOidcSession(self::identityFor($maxId + 1000)));
    }

    private static function identityFor(int $userId): ExternalIdentityMapping
    {
        return ExternalIdentityMapping::create($userId, 'https://issuer.example', 'auth-utils-oidc-session-test');
    }
}
