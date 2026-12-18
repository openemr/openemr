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
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class PasswordChangeAuditLogTest extends TestCase
{
    private const RESTORED_COLUMNS = [
        'password',
        'last_update_password',
        'password_history1',
        'password_history2',
        'password_history3',
        'password_history4',
        'login_fail_counter',
        'last_login_fail',
        'auto_block_emailed',
    ];

    public function testPasswordChangeWritesNoHashToTheAuditLog(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if (!$globals->getBoolean('enable_auditlog') || !$globals->getBoolean('audit_events_security-administration')) {
            $this->markTestSkipped('audit logging of user administration is turned off in this environment');
        }

        $userRow = QueryUtils::querySingleRow('SELECT `id` FROM `users` WHERE `username` = ?', ['admin']);
        $userId = is_array($userRow) ? $userRow['id'] ?? null : null;
        if (!is_int($userId) && !is_string($userId)) {
            $this->markTestSkipped('no admin user in this environment');
        }

        $original = QueryUtils::querySingleRow(
            'SELECT ' . implode(', ', array_map(fn(string $c): string => '`' . $c . '`', self::RESTORED_COLUMNS))
                . ' FROM `users_secure` WHERE `id` = ?',
            [$userId],
            log: false
        );
        if (!is_array($original)) {
            $this->markTestSkipped('admin has no users_secure row in this environment');
        }

        // Give admin a password this test knows, without logging the hash.
        $knownPwd = 'KnownAdminPwd-AuditLogTest-1!';
        $knownHash = password_hash($knownPwd, PASSWORD_BCRYPT);
        QueryUtils::sqlStatementThrowException(
            'UPDATE `users_secure` SET `password` = ? WHERE `id` = ?',
            [$knownHash, $userId],
            noLog: true
        );
        $lastLogId = $this->lastLogId();

        try {
            $currentPwd = $knownPwd;
            $newPwd = 'ScratchNewPassword-AuditLogTest-1!';
            $ok = (new AuthUtils())->updatePassword($userId, $userId, $currentPwd, $newPwd);
            $this->assertTrue($ok, 'the password change must succeed');

            $after = QueryUtils::querySingleRow(
                'SELECT `password` FROM `users_secure` WHERE `id` = ?',
                [$userId],
                log: false
            );
            $newHash = is_array($after) ? $after['password'] ?? null : null;
            $this->assertIsString($newHash);
            $this->assertNotSame($knownHash, $newHash, 'the stored hash must change');

            $comments = $this->logCommentsAfter($lastLogId);
            $this->assertNotSame([], $comments, 'the password change must still be audited');
            foreach ($comments as $comment) {
                $this->assertStringNotContainsString($newHash, $comment, 'the new hash must not reach the audit log');
                $this->assertStringNotContainsString($knownHash, $comment, 'the previous hash must not reach the audit log');
            }
        } finally {
            $assignments = implode(', ', array_map(fn(string $c): string => '`' . $c . '` = ?', self::RESTORED_COLUMNS));
            $binds = array_map(fn(string $c): mixed => $original[$c] ?? null, self::RESTORED_COLUMNS);
            $binds[] = $userId;
            QueryUtils::sqlStatementThrowException(
                'UPDATE `users_secure` SET ' . $assignments . ' WHERE `id` = ?',
                $binds,
                noLog: true
            );
        }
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
