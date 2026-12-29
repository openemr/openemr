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
     * Returns false when an unchained ledger has no usable key.
     *
     * @param \Closure(string, list<string>): void $execute
     */
    public static function provision(string $siteDir, bool $alreadyChained, \Closure $execute): bool
    {
        if ($alreadyChained) {
            return true;
        }
        self::provisionOpenLedger($siteDir, false);
        try {
            $key = self::fromSiteDirectory($siteDir, false)->value();
        } catch (\RuntimeException) {
            return false;
        }
        $execute(AuditChain::genesisAnchorStatement(), AuditChain::genesisAnchorValues($key));

        return true;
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

    private static function create(string $path): ?string
    {
        $key = bin2hex(random_bytes(32));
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
