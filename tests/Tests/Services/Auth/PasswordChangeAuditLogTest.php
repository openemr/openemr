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
    private ?string $username = null;
    private bool $sessionCaptured = false;
    private ?string $previousAuthPass = null;

    protected function setUp(): void
    {
        parent::setUp();

        // A self-service password change replaces the session's authPass, so tearDown puts it back.
        $authPass = SessionWrapperFactory::getInstance()->getActiveSession()->get('authPass');
        $this->previousAuthPass = is_string($authPass) ? $authPass : null;
        $this->sessionCaptured = true;

        $globals = OEGlobalsBag::getInstance();
        if (!$globals->getBoolean('enable_auditlog') || !$globals->getBoolean('audit_events_security-administration')) {
            // @codeCoverageIgnoreStart
            // Defensive: CI installs with audit logging on, so this skip is not exercised there.
            $this->markTestSkipped('audit logging of user administration is turned off in this environment');
            // @codeCoverageIgnoreEnd
        }

        // Record the username first, so tearDown can remove the fixture even if a later setup step throws.
        $uuid = Uuid::uuid4()->toString();
        $this->username = 'audit-log-fixture-' . $uuid;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `users` (`uuid`, `username`, `fname`, `lname`, `active`, `authorized`) VALUES (?, ?, ?, ?, 1, 0)',
            [UuidRegistry::uuidToBytes($uuid), $this->username, 'PasswordChangeAuditLogTest', 'Fixture'],
            noLog: true
        );
        $row = QueryUtils::querySingleRow('SELECT `id` FROM `users` WHERE `username` = ?', [$this->username], log: false);
        $id = is_array($row) ? $row['id'] ?? null : null;
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }
        if (!is_int($id)) {
            // @codeCoverageIgnoreStart
            // Defensive: only fires if the INSERT above silently wrote nothing, which CI does not exercise.
            $this->fail('the fixture user was not inserted');
            // @codeCoverageIgnoreEnd
        }
        $this->userId = $id;

        // Store the known password's hash without logging it.
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `users_secure` (`id`, `username`, `password`) VALUES (?, ?, ?)',
            [$this->userId, $this->username, password_hash(self::KNOWN_PASSWORD, PASSWORD_BCRYPT)],
            noLog: true
        );
    }

    protected function tearDown(): void
    {
        try {
            if ($this->username !== null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM `users_secure` WHERE `username` = ?', [$this->username], noLog: true);
                QueryUtils::sqlStatementThrowException('DELETE FROM `users` WHERE `username` = ?', [$this->username], noLog: true);
            }
        } finally {
            if ($this->sessionCaptured) {
                $session = SessionWrapperFactory::getInstance()->getActiveSession();
                if ($this->previousAuthPass === null) {
                    $session->remove('authPass');
                } else {
                    $session->set('authPass', $this->previousAuthPass);
                }
            }
            parent::tearDown();
        }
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

        $this->assertSame(1, $this->successfulEventsAfter($lastLogId, 'password-change'), 'the password change must still be audited');

        $comments = $this->logCommentsAfter($lastLogId);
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
            // @codeCoverageIgnoreStart
            // Defensive: setUp always stores a hash, so CI does not reach this.
            $this->fail('the fixture user has no stored hash');
            // @codeCoverageIgnoreEnd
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
        // @codeCoverageIgnoreStart
        // Defensive: COALESCE always yields a number, so CI does not reach this.
        $this->fail('MAX(id) returned no number');
        // @codeCoverageIgnoreEnd
    }

    private function successfulEventsAfter(int $id, string $event): int
    {
        $rows = QueryUtils::fetchRecordsNoLog('SELECT `id` FROM `log` WHERE `id` > ? AND `event` = ? AND `success` = 1', [$id, $event]);
        return count($rows);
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
                // @codeCoverageIgnoreStart
                // Defensive: the audit logger always base64-encodes comments, so CI does not reach this.
                $this->fail('an audit log comment was not valid base64');
                // @codeCoverageIgnoreEnd
            }
            $comments[] = $decoded;
        }
        return $comments;
    }
}
