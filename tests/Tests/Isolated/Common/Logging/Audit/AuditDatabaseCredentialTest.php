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
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can still read a mode 0000 file.');
        }
        $root = sys_get_temp_dir() . '/oe-audit-cred-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        $path = AuditDatabaseCredential::path($site);
        file_put_contents($path, '{"user":"oe_audit_x","password":"secret"}');
        chmod($path, 0000);
        try {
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
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can still read a mode 0200 file.');
        }
        $root = sys_get_temp_dir() . '/oe-audit-cred-' . bin2hex(random_bytes(4));
        $site = $root . '/site';
        $logs = $site . '/documents/logs_and_misc';
        mkdir($logs, 0700, true);
        $path = AuditDatabaseCredential::path($site);
        file_put_contents($path, '{"user":"oe_audit_x","password":"secret"}');
        chmod($path, 0200);
        try {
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
            $this->assertTrue(AuditDatabaseCredential::canStore($site));
        } finally {
            rmdir($logs);
            rmdir($site . '/documents');
            rmdir($site);
            rmdir($root);
        }
    }
}
