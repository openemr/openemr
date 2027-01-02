<?php

/**
 * An unreadable audit credential must not be treated as missing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\AuditDatabaseCredential;
use PHPUnit\Framework\TestCase;

final class AuditDatabaseCredentialTest extends TestCase
{
    public function testAnUnreadableCredentialIsLeftAlone(): void
    {
        $root = sys_get_temp_dir() . '/oe-audit-cred-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        $path = AuditDatabaseCredential::path($site);
        file_put_contents($path, '{"user":"oe_audit_x","password":"secret"}');
        chmod($path, 0000);
        try {
            if (is_readable($path)) {
                self::markTestSkipped('This platform still lets the owner read mode 0000.');
            }
            $this->assertNull(AuditDatabaseCredential::read($site));
            $this->assertFalse(AuditDatabaseCredential::canStore($site));
        } finally {
            chmod($path, 0600);
            unlink($path);
            rmdir($logs);
            rmdir($site . '/documents');
            rmdir($site);
            rmdir($root);
        }
    }

    public function testAWriteOnlyCredentialIsNotReplaced(): void
    {
        $root = sys_get_temp_dir() . '/oe-audit-cred-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        $path = AuditDatabaseCredential::path($site);
        file_put_contents($path, '{"user":"oe_audit_x","password":"secret"}');
        chmod($path, 0200);
        try {
            if (is_readable($path)) {
                self::markTestSkipped('This platform still lets the owner read mode 0200.');
            }
            $this->assertNull(AuditDatabaseCredential::read($site));
            $this->assertFalse(AuditDatabaseCredential::canStore($site));
        } finally {
            chmod($path, 0600);
            unlink($path);
            rmdir($logs);
            rmdir($site . '/documents');
            rmdir($site);
            rmdir($root);
        }
    }

    public function testAMissingCredentialCanBeStored(): void
    {
        $root = sys_get_temp_dir() . '/oe-audit-cred-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        try {
            $this->assertNull(AuditDatabaseCredential::read($site));
            // Without a way to read the effective UID, storage fails closed.
            $hasUid = function_exists('posix_geteuid') || is_readable('/proc/self/status');
            $this->assertSame($hasUid, AuditDatabaseCredential::canStore($site));
        } finally {
            rmdir($logs);
            rmdir($site . '/documents');
            rmdir($site);
            rmdir($root);
        }
    }

    public function testEmptyUserCredentialIsRejected(): void
    {
        $root = sys_get_temp_dir() . '/oe-audit-empty-user-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        $path = AuditDatabaseCredential::path($site);
        file_put_contents($path, "<?php return ['user' => '', 'password' => 'secret'];\n");
        chmod($path, 0600);
        try {
            $this->assertNull(AuditDatabaseCredential::read($site));
        } finally {
            @unlink($path);
            @rmdir($logs);
            @rmdir($site . '/documents');
            @rmdir($site);
            @rmdir($root);
        }
    }

    public function testACredentialOwnedByAnotherUserIsNotReadable(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('Ownership cannot be compared without posix_geteuid.');
        }
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root owns the foreign fixture, so ownership would match.');
        }
        $foreign = '/etc/passwd';
        if (!is_file($foreign) || !is_readable($foreign) || fileowner($foreign) === posix_geteuid()) {
            self::markTestSkipped('No readable file owned by another user is available.');
        }
        $root = sys_get_temp_dir() . '/oe-audit-foreign-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        $path = AuditDatabaseCredential::path($site);
        try {
            if (!@symlink($foreign, $path)) {
                self::markTestSkipped('This platform cannot create the ownership symlink.');
            }
            $this->assertSame(fileowner($foreign), fileowner($path));
            $this->assertNotSame(posix_geteuid(), fileowner($path));
            $this->assertNull(AuditDatabaseCredential::read($site));
            $this->assertFalse(AuditDatabaseCredential::canStore($site));
        } finally {
            if (is_link($path)) {
                @unlink($path);
            }
            @rmdir($logs);
            @rmdir($site . '/documents');
            @rmdir($site);
            @rmdir($root);
        }
    }

    public function testOwnershipCheckFailsClosedAndMatchesCanStoreCapability(): void
    {
        $owned = new \ReflectionMethod(AuditDatabaseCredential::class, 'ownedByThisProcess');
        $canStore = new \ReflectionMethod(AuditDatabaseCredential::class, 'canStore');
        $euid = new \ReflectionMethod(AuditDatabaseCredential::class, 'currentEffectiveUid');
        $filename = $owned->getFileName();
        $this->assertIsString($filename);
        $lines = file($filename);
        $this->assertIsArray($lines);

        $ownedSource = implode('', array_slice($lines, $owned->getStartLine() - 1, $owned->getEndLine() - $owned->getStartLine() + 1));
        $canStoreSource = implode('', array_slice($lines, $canStore->getStartLine() - 1, $canStore->getEndLine() - $canStore->getStartLine() + 1));
        $euidSource = implode('', array_slice($lines, $euid->getStartLine() - 1, $euid->getEndLine() - $euid->getStartLine() + 1));

        $this->assertStringContainsString('self::currentEffectiveUid()', $ownedSource);
        $this->assertStringContainsString('self::currentEffectiveUid()', $canStoreSource);
        $this->assertStringContainsString('/proc/self/status', $euidSource);
        $this->assertStringContainsString('return is_int($owner) && $owner === $euid;', $ownedSource);
        $this->assertStringNotContainsString('return true;', $ownedSource);
    }
}
