<?php

/**
 * Detects PECL gnupg and/or a usable gpg binary (2.2+).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Crypto;

use Composer\Pcre\Preg;
use Symfony\Component\Process\Process;

final readonly class CryptoBackendDetector
{
    public function __construct(
        private ?string $pathEnv = null,
        private ?bool $forceAvailable = null,
    ) {
    }

    public static function alwaysAvailable(): self
    {
        return new self(forceAvailable: true);
    }

    public static function neverAvailable(): self
    {
        return new self(forceAvailable: false);
    }

    public function hasGnupgExtension(): bool
    {
        if ($this->forceAvailable === true) {
            return true;
        }
        if ($this->forceAvailable === false) {
            return false;
        }
        return extension_loaded('gnupg');
    }

    /**
     * Absolute path to gpg if found and version is 2.2 or later.
     */
    public function findGpgBinary(): ?string
    {
        if ($this->forceAvailable === false) {
            return null;
        }
        if ($this->forceAvailable === true) {
            return '/usr/bin/gpg';
        }
        $candidates = [];
        $which = $this->searchPath('gpg');
        if ($which !== null) {
            $candidates[] = $which;
        }
        foreach (['/usr/bin/gpg', '/usr/local/bin/gpg', '/bin/gpg'] as $path) {
            $candidates[] = $path;
        }

        foreach (array_unique($candidates) as $path) {
            if ($path === '' || !is_executable($path)) {
                continue;
            }
            if ($this->gpgVersionAtLeast($path, '2.2')) {
                return $path;
            }
        }
        return null;
    }

    public function isAvailable(): bool
    {
        return $this->hasGnupgExtension() || $this->findGpgBinary() !== null;
    }

    public function describeAvailability(): string
    {
        $parts = [];
        if ($this->hasGnupgExtension()) {
            $parts[] = 'PECL gnupg extension loaded';
        }
        $gpg = $this->findGpgBinary();
        if ($gpg !== null) {
            $parts[] = 'gpg binary at ' . $gpg;
        }
        if ($parts === []) {
            return 'Neither the PECL gnupg extension nor a gpg 2.2+ binary is available. OpenPGP features cannot be turned on.';
        }
        return implode('; ', $parts);
    }

    private function searchPath(string $binary): ?string
    {
        $pathEnv = $this->pathEnv ?? (getenv('PATH') ?: '');
        if ($pathEnv === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $binary;
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function gpgVersionAtLeast(string $gpgPath, string $minimum): bool
    {
        try {
            $process = new Process([$gpgPath, '--version']);
            $process->run();
        } catch (\RuntimeException | \LogicException) {
            // proc_open disabled or the binary cannot be started.
            return false;
        }
        if (!$process->isSuccessful()) {
            return false;
        }
        $stdout = $process->getOutput();
        if ($stdout === '') {
            return false;
        }
        $lines = Preg::split('/\R/', $stdout);
        $firstLine = $lines[0] ?? '';
        if ($firstLine === '' || Preg::match('/gpg\s+\(GnuPG\)\s+(\d+\.\d+(?:\.\d+)?)/i', $firstLine, $m) !== 1) {
            return false;
        }
        $version = $m[1] ?? null;
        if (!is_string($version)) {
            return false;
        }
        return version_compare($version, $minimum, '>=');
    }
}
