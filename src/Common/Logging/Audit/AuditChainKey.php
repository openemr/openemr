<?php

/**
 * The site key used to link audit checksums.
 *
 * The key lives in the site document directory, with the other runtime
 * secrets, and is not part of the database. A copy of the database without
 * this file cannot rebuild a broken chain.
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

final readonly class AuditChainKey
{
    private function __construct(private string $key)
    {
    }

    public function value(): string
    {
        return $this->key;
    }

    public static function fromSiteDirectory(string $siteDir, bool $create = true): self
    {
        if ($siteDir === '' || !is_dir($siteDir)) {
            throw new \RuntimeException('The site directory is not available for the audit chain key.');
        }

        // Setup and cron can run as root while the web server runs as
        // another user. A directory or key that only the owner can read
        // then makes every later audit write fail closed.
        $directory = $siteDir . '/documents/logs_and_misc';
        if (!is_dir($directory)) {
            if (!$create) {
                throw new \RuntimeException('The audit chain key file is not usable.');
            }
            if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to store the audit chain key.');
            }
        }

        $path = $directory . '/audit-chain.key';
        $existing = self::read($path);
        if ($existing !== null) {
            return new self($existing);
        }
        if (!$create) {
            throw new \RuntimeException('The audit chain key file is not usable.');
        }

        $created = self::create($path);
        if ($created !== null) {
            return new self($created);
        }

        $existing = self::read($path);
        if ($existing === null) {
            throw new \RuntimeException('Unable to store the audit chain key.');
        }

        return new self($existing);
    }

    public static function stored(string $siteDir): bool
    {
        try {
            self::fromSiteDirectory($siteDir, false);

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Create the site key when this ledger has never been chained.
     * An already-chained ledger keeps a missing key missing, so a new
     * key cannot make the old links look valid.
     */
    public static function provisionOpenLedger(string $siteDir, bool $alreadyChained): void
    {
        if ($alreadyChained || $siteDir === '' || !is_dir($siteDir)) {
            return;
        }

        try {
            self::fromSiteDirectory($siteDir, true);
        } catch (\RuntimeException) {
            // The install still finishes. Writes stay unchained until the key can be stored.
        }
    }

    /**
     * Provisions the key and the signed anchor of an empty chain.
     * Returns false when an unchained ledger has no usable key, or when
     * the retained anchor was not signed by the current key.
     *
     * @param \Closure(string, list<string>): void $execute
     * @param \Closure(): (array<string, mixed>|null) $readAnchor The retained anchor and newest epoch, or null when there is no anchor.
     */
    public static function provision(string $siteDir, bool $alreadyChained, \Closure $execute, \Closure $readAnchor): bool
    {
        if ($alreadyChained) {
            return true;
        }
        $hadKey = true;
        try {
            $key = self::fromSiteDirectory($siteDir, false)->value();
        } catch (\RuntimeException) {
            $hadKey = false;
            $key = '';
        }
        if (!$hadKey) {
            // A retained anchor belongs to the key that is gone. Creating a
            // replacement key here would leave that anchor signed by another key.
            if (is_array($readAnchor())) {
                return false;
            }
            self::provisionOpenLedger($siteDir, false);
            try {
                $key = self::fromSiteDirectory($siteDir, false)->value();
            } catch (\RuntimeException) {
                return false;
            }
        }
        $execute(AuditChain::genesisAnchorStatement(), AuditChain::genesisAnchorValues($key));

        // The insert keeps an anchor that is already stored. A replacement
        // key must not be reported as ready when that anchor was signed by
        // the key that was lost.
        $anchor = $readAnchor();
        if (!is_array($anchor)) {
            return false;
        }
        $logId = self::anchorText($anchor['log_id'] ?? null);
        $chain = self::anchorText($anchor['chain'] ?? null);
        $mac = self::anchorText($anchor['mac'] ?? null);
        $epoch = self::anchorText($anchor['epoch'] ?? null);

        return $key !== '' && AuditChain::anchorIsValid($logId, $chain, $mac, AuditChain::anchorKey($key, $epoch));
    }

    private static function anchorText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Keeps a key under its fingerprint, so rows signed with it can still
     * be checked after another key becomes current.
     */
    public static function archive(string $siteDir, string $key): void
    {
        $directory = self::writableDirectory($siteDir);
        $path = self::archivePath($directory, AuditChainEpoch::keyId($key));
        if (self::read($path) === $key) {
            return;
        }
        if (self::create($path, $key) === null && self::read($path) !== $key) {
            throw new \RuntimeException('Unable to store the audit chain key.');
        }
    }

    /**
     * Makes an archived key the current one in a single rename.
     */
    public static function activate(string $siteDir, string $key): void
    {
        $directory = self::writableDirectory($siteDir);
        $staged = $directory . '/audit-chain.' . bin2hex(random_bytes(4)) . '.staged';
        self::create($staged, $key);
        if (!@rename($staged, $directory . '/audit-chain.key')) {
            unlink($staged);
            throw new \RuntimeException('Unable to store the audit chain key.');
        }
    }

    public static function archived(string $siteDir, string $keyId): string
    {
        if ($siteDir === '' || strlen($keyId) !== 64 || !ctype_xdigit($keyId)) {
            return '';
        }
        try {
            $key = self::read(self::archivePath($siteDir . '/documents/logs_and_misc', $keyId)) ?? '';
        } catch (\RuntimeException) {
            return '';
        }

        return $key !== '' && hash_equals(AuditChainEpoch::keyId($key), $keyId) ? $key : '';
    }

    public static function hasArchive(string $siteDir): bool
    {
        $found = self::archiveFiles($siteDir);

        return is_array($found) && $found !== [];
    }

    /**
     * Lists archived keys by reading the directory itself, so brackets in
     * the site path are not treated as a glob pattern.
     *
     * @return list<string>|false
     */
    public static function archiveFiles(string $siteDir): array|false
    {
        return self::listKeyFiles($siteDir, '/^audit-chain\..+\.key$/');
    }

    /**
     * Temporary and staged key files left by an interrupted create or activation.
     *
     * @return list<string>|false
     */
    public static function interruptedFiles(string $siteDir): array|false
    {
        return self::listKeyFiles(
            $siteDir,
            '/^audit-chain\.key\.[0-9a-f]+\.tmp$|^audit-chain\.[0-9a-f]+\.key\.[0-9a-f]+\.tmp$|^audit-chain\.[0-9a-f]+\.staged$|^audit-chain\.[0-9a-f]+\.staged\.[0-9a-f]+\.tmp$/',
        );
    }

    /**
     * @param non-empty-string $pattern
     * @return list<string>|false
     */
    private static function listKeyFiles(string $siteDir, string $pattern): array|false
    {
        $directory = $siteDir . '/documents/logs_and_misc';
        if ($siteDir === '' || !is_dir($directory)) {
            return [];
        }
        $names = scandir($directory);
        if ($names === false) {
            return false;
        }
        $found = [];
        foreach ($names as $name) {
            if (Preg::isMatch($pattern, $name)) {
                $found[] = $directory . '/' . $name;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * The current key, or an empty string when there is no key file.
     * A file that exists but cannot be used is an error, not a loss.
     */
    public static function current(string $siteDir): string
    {
        return self::read(self::writableDirectory($siteDir) . '/audit-chain.key') ?? '';
    }

    private static function writableDirectory(string $siteDir): string
    {
        $directory = $siteDir . '/documents/logs_and_misc';
        if ($siteDir === '' || !is_dir($siteDir)) {
            throw new \RuntimeException('The site directory is not available for the audit chain key.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to store the audit chain key.');
        }
        if (!is_writable($directory)) {
            throw new \RuntimeException('Unable to store the audit chain key.');
        }

        return $directory;
    }

    private static function archivePath(string $directory, string $keyId): string
    {
        return $directory . '/audit-chain.' . $keyId . '.key';
    }

    private static function read(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        if (!is_readable($path)) {
            throw new \RuntimeException('The audit chain key file is not usable.');
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new \RuntimeException('The audit chain key file is not usable.');
        }

        $key = trim($raw);
        if (strlen($key) !== 64 || !ctype_xdigit($key)) {
            throw new \RuntimeException('The audit chain key file is not usable.');
        }

        return $key;
    }

    private static function create(string $path, ?string $key = null): ?string
    {
        $key ??= self::generate();
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $previousUmask = umask(0077);
        try {
            $written = file_put_contents($temp, $key, LOCK_EX);
        } finally {
            umask($previousUmask);
        }
        if ($written !== 64) {
            if (is_file($temp)) {
                unlink($temp);
            }
            throw new \RuntimeException('Unable to store the audit chain key.');
        }
        if (!chmod($temp, 0600)) {
            unlink($temp);
            throw new \RuntimeException('Unable to store the audit chain key.');
        }
        if (!link($temp, $path)) {
            unlink($temp);

            return null;
        }
        unlink($temp);

        return $key;
    }
}
