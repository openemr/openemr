<?php

/**
 * Optional database account used only to append audit rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Composer\Pcre\Preg;

final readonly class AuditDatabaseCredential
{
    private function __construct(
        public string $user,
        public string $password,
    ) {
    }

    public static function create(string $user, string $password): self
    {
        return new self($user, $password);
    }

    public static function path(string $siteDir): string
    {
        return $siteDir . '/documents/logs_and_misc/audit-db.php';
    }

    public static function legacyPath(string $siteDir): string
    {
        return $siteDir . '/documents/logs_and_misc/audit-db.json';
    }

    /**
     * Return the path of an existing credential file (audit-db.php or audit-db.json),
     * even when this process cannot read it, or null when neither file exists.
     */
    public static function existingPath(string $siteDir): ?string
    {
        foreach ([self::path($siteDir), self::legacyPath($siteDir)] as $candidate) {
            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Human-readable owner name (or numeric uid) for an existing credential file.
     */
    public static function ownerName(string $path): string
    {
        if (!function_exists('fileowner')) {
            return 'unknown';
        }
        $uid = @fileowner($path);
        if (!is_int($uid)) {
            return 'unknown';
        }
        if (function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid($uid);
            if (is_array($pw) && $pw['name'] !== '') {
                return $pw['name'];
            }
        }

        return 'uid ' . $uid;
    }

    public static function read(string $siteDir): ?self
    {
        $php = self::path($siteDir);
        if (file_exists($php)) {
            if (!self::readableByThisProcess($php)) {
                return null;
            }
            $decoded = include $php;

            return self::fromArray(is_array($decoded) ? $decoded : null);
        }

        $json = self::legacyPath($siteDir);
        if (!file_exists($json) || !self::readableByThisProcess($json)) {
            return null;
        }
        $raw = file_get_contents($json);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);

        return self::fromArray(is_array($decoded) ? $decoded : null);
    }

    /**
     * True when this process can create the credential file.
     *
     * A directory owned by another user looks missing to is_file() and must
     * not be treated as a reason to rotate the database password. An existing
     * credential this process cannot rewrite is the same case.
     */
    public static function canStore(string $siteDir): bool
    {
        if (!function_exists('fileowner') || self::currentEffectiveUid() === null) {
            return false;
        }
        foreach ([self::path($siteDir), self::legacyPath($siteDir)] as $path) {
            if (file_exists($path)) {
                return self::writableByThisProcess($path);
            }
        }
        $directory = $siteDir . '/documents/logs_and_misc';
        if (is_dir($directory)) {
            return is_writable($directory);
        }
        $parent = dirname($directory);

        return is_dir($parent) && is_writable($parent);
    }

    public function write(string $siteDir): void
    {
        // Owner-only. A file created as root is not readable by the web
        // server, and the application account still appends.
        $directory = $siteDir . '/documents/logs_and_misc';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to store the audit database account.');
        }
        $body = "<?php\n\nreturn " . var_export([
            'user' => $this->user,
            'password' => $this->password,
        ], true) . ";\n";
        $temporary = $directory . '/.audit-db.' . bin2hex(random_bytes(8)) . '.php';
        $previousUmask = umask(0077);
        try {
            $written = file_put_contents($temporary, $body, LOCK_EX);
        } finally {
            umask($previousUmask);
        }
        if ($written === false || $written !== strlen($body)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            throw new \RuntimeException('Unable to store the audit database account.');
        }
        if (!chmod($temporary, 0600)) {
            unlink($temporary);
            throw new \RuntimeException('Unable to store the audit database account.');
        }
        $target = self::path($siteDir);
        if (!rename($temporary, $target)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            throw new \RuntimeException('Unable to store the audit database account.');
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($target, true);
        }
        $legacy = self::legacyPath($siteDir);
        if (is_file($legacy) && self::writableByThisProcess($legacy)) {
            unlink($legacy);
        }
    }

    /**
     * @param array<mixed>|null $decoded
     */
    private static function fromArray(?array $decoded): ?self
    {
        if ($decoded === null) {
            return null;
        }
        $user = $decoded['user'] ?? null;
        $password = $decoded['password'] ?? null;
        if (!is_string($user) || $user === '' || !is_string($password) || $password === '') {
            return null;
        }

        return new self($user, $password);
    }

    private static function readableByThisProcess(string $path): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        return self::ownedByThisProcess($path);
    }

    private static function writableByThisProcess(string $path): bool
    {
        if (!self::readableByThisProcess($path) || !is_writable($path)) {
            return false;
        }

        return true;
    }

    private static function ownedByThisProcess(string $path): bool
    {
        // Fail closed. An ownership check that cannot run must not accept
        // a credential this process did not verify. The application account
        // still appends when the credential is refused.
        if (!function_exists('fileowner')) {
            return false;
        }
        $euid = self::currentEffectiveUid();
        if ($euid === null) {
            return false;
        }
        $owner = @fileowner($path);

        return is_int($owner) && $owner === $euid;
    }

    /**
     * Resolve the current process's effective UID. Falls back to Linux
     * /proc/self/status when ext-posix is absent (e.g. production Docker).
     */
    private static function currentEffectiveUid(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        if (is_readable('/proc/self/status')) {
            $status = @file_get_contents('/proc/self/status');
            if (is_string($status) && Preg::match('/^Uid:\s+\d+\s+(\d+)/m', $status, $match) === 1 && is_string($match[1] ?? null)) {
                return (int) $match[1];
            }
        }

        return null;
    }
}
