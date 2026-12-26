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
        return $siteDir . '/documents/logs_and_misc/audit-db.json';
    }

    public static function read(string $siteDir): ?self
    {
        $path = self::path($siteDir);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $user = $decoded['user'] ?? null;
        $password = $decoded['password'] ?? null;
        if (!is_string($user) || $user === '' || !is_string($password) || $password === '') {
            return null;
        }

        return new self($user, $password);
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
        $path = self::path($siteDir);
        if (file_exists($path)) {
            // An unreadable file is not a missing credential. Rewriting it
            // would rotate the database password we can no longer read.
            // A file owned by someone else can still be group-writable, and
            // chmod then fails after a valid credential has been written.
            if (!is_readable($path) || !is_writable($path)) {
                return false;
            }
            if (function_exists('posix_geteuid') && function_exists('fileowner')) {
                $owner = fileowner($path);
                if (is_int($owner) && $owner !== posix_geteuid()) {
                    return false;
                }
            }

            return true;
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
        $encoded = json_encode(['user' => $this->user, 'password' => $this->password]);
        if (!is_string($encoded)) {
            throw new \RuntimeException('Unable to store the audit database account.');
        }
        $previousUmask = umask(0077);
        try {
            $written = file_put_contents(self::path($siteDir), $encoded, LOCK_EX);
        } finally {
            umask($previousUmask);
        }
        if ($written === false) {
            throw new \RuntimeException('Unable to store the audit database account.');
        }
        $path = self::path($siteDir);
        if (!chmod($path, 0600)) {
            if (is_file($path)) {
                unlink($path);
            }
            throw new \RuntimeException('Unable to store the audit database account.');
        }
    }
}
