<?php

/**
 * Checks that a password change leaves the stored hashes out of the audit log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Auth;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class PasswordChangeAuditLogTest extends TestCase
{
    private const KNOWN_PASSWORD = 'KnownFixturePwd-AuditLogTest-1!';

    private int $userId = 0;
    private ?string $previousAuthPass = null;

    protected function setUp(): void
    {
        parent::setUp();
        $globals = OEGlobalsBag::getInstance();
        if (!$globals->getBoolean('enable_auditlog') || !$globals->getBoolean('audit_events_security-administration')) {
            $this->markTestSkipped('audit logging of user administration is turned off in this environment');
        }

        // A self-service password change replaces the session's authPass, so tearDown puts it back.
        $authPass = SessionWrapperFactory::getInstance()->getActiveSession()->get('authPass');
        $this->previousAuthPass = is_string($authPass) ? $authPass : null;

        $uuid = Uuid::uuid4()->toString();
        $username = 'audit-log-fixture-' . $uuid;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `users` (`uuid`, `username`, `fname`, `lname`, `active`, `authorized`) VALUES (?, ?, ?, ?, 1, 0)',
            [UuidRegistry::uuidToBytes($uuid), $username, 'PasswordChangeAuditLogTest', 'Fixture'],
            noLog: true
        );
        $row = QueryUtils::querySingleRow('SELECT `id` FROM `users` WHERE `username` = ?', [$username], log: false);
        $id = is_array($row) ? $row['id'] ?? null : null;
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }
        if (!is_int($id)) {
            $this->fail('the fixture user was not inserted');
        }
        $this->userId = $id;

        // Store the known password's hash without logging it.
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `users_secure` (`id`, `username`, `password`) VALUES (?, ?, ?)',
            [$this->userId, $username, password_hash(self::KNOWN_PASSWORD, PASSWORD_BCRYPT)],
            noLog: true
        );
    }

    protected function tearDown(): void
    {
        if ($this->userId !== 0) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `users_secure` WHERE `id` = ?', [$this->userId], noLog: true);
            QueryUtils::sqlStatementThrowException('DELETE FROM `users` WHERE `id` = ?', [$this->userId], noLog: true);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if ($this->previousAuthPass === null) {
            $session->remove('authPass');
        } else {
            $session->set('authPass', $this->previousAuthPass);
        }
        parent::tearDown();
    }

    public function testPasswordChangeWritesNoHashToTheAuditLog(): void
    {
        $knownHash = $this->storedHash();
        $lastLogId = $this->lastLogId();

        $currentPwd = self::KNOWN_PASSWORD;
        $newPwd = 'ScratchNewPassword-AuditLogTest-1!';
        $ok = (new AuthUtils())->updatePassword($this->userId, $this->userId, $currentPwd, $newPwd);
        $this->assertTrue($ok, 'the password change must succeed');

        $newHash = $this->storedHash();
        $this->assertNotSame($knownHash, $newHash, 'the stored hash must change');

        $comments = $this->logCommentsAfter($lastLogId);
        $this->assertNotSame([], $comments, 'the password change must still be audited');
        foreach ($comments as $comment) {
            $this->assertStringNotContainsString($newHash, $comment, 'the new hash must not reach the audit log');
            $this->assertStringNotContainsString($knownHash, $comment, 'the previous hash must not reach the audit log');
        }
    }

    private function storedHash(): string
    {
        $row = QueryUtils::querySingleRow('SELECT `password` FROM `users_secure` WHERE `id` = ?', [$this->userId], log: false);
        $hash = is_array($row) ? $row['password'] ?? null : null;
        if (!is_string($hash) || $hash === '') {
            $this->fail('the fixture user has no stored hash');
        }
        return $hash;
    }

    private function lastLogId(): int
    {
        $row = QueryUtils::querySingleRow('SELECT COALESCE(MAX(`id`), 0) AS `id` FROM `log`', [], log: false);
        $id = is_array($row) ? $row['id'] ?? null : null;
        if (is_int($id)) {
            return $id;
        }
        if (is_string($id) && ctype_digit($id)) {
            return (int) $id;
        }
        $this->fail('MAX(id) returned no number');
    }

    /**
     * @return list<string> the decoded comments of every log row written after $id
     */
    private function logCommentsAfter(int $id): array
    {
        $rows = QueryUtils::fetchRecordsNoLog('SELECT `comments` FROM `log` WHERE `id` > ?', [$id]);
        $comments = [];
        foreach ($rows as $row) {
            $encoded = $row['comments'] ?? null;
            if (!is_string($encoded)) {
                continue;
            }
            $decoded = base64_decode($encoded, true);
            if ($decoded === false) {
                $this->fail('an audit log comment was not valid base64');
            }
            $comments[] = $decoded;
        }
        return $comments;
    }
}
