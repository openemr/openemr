<?php

/**
 * Symmetric S2K / AEAD policy for OpenPGP packages.
 *
 * Default is maximally interoperable: AES-256 + iterated-salted S2K at max
 * count, no AEAD. Argon2/AEAD is only used when an admin setting opts in
 * (recipient uses a modern GnuPG that supports it).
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

enum S2kMethod: string
{
    case Argon2 = 'argon2';
    case IteratedSaltedMax = 'iterated-salted-max';
}

final class S2kCapability
{
    /** Minimum GnuPG major.minor for Argon2/AEAD passphrase packages. */
    public const ARGON2_MIN_GNUPG_VERSION = '2.4';

    /**
     * Default interoperable method — never assumes Argon2.
     */
    public function defaultMethod(): S2kMethod
    {
        return S2kMethod::IteratedSaltedMax;
    }

    /**
     * Resolve the method to use for encryption given the admin opt-in and
     * whether this server's gpg can produce Argon2/AEAD packages.
     */
    public function resolve(string $gpgBinary, bool $preferArgon2ForModernGnuPgRecipients): S2kMethod
    {
        if ($preferArgon2ForModernGnuPgRecipients && $this->supportsArgon2($gpgBinary)) {
            return S2kMethod::Argon2;
        }
        return S2kMethod::IteratedSaltedMax;
    }

    /**
     * @return list<string>
     */
    public function symmetricEncryptArgs(S2kMethod $method): array
    {
        return match ($method) {
            S2kMethod::Argon2 => [
                '--force-aead',
                '--aead-algo', 'OCB',
                '--cipher-algo', 'AES256',
                '--s2k-digest-algo', 'SHA512',
            ],
            S2kMethod::IteratedSaltedMax => [
                '--s2k-mode', '3',
                '--s2k-digest-algo', 'SHA512',
                '--s2k-count', '65011712',
                '--cipher-algo', 'AES256',
            ],
        };
    }

    public function supportsArgon2(string $gpgBinary): bool
    {
        $version = new Process([$gpgBinary, '--version']);
        $version->run();
        if (!$version->isSuccessful()) {
            return false;
        }
        $out = $version->getOutput() . "\n" . $version->getErrorOutput();
        if (Preg::match('/gpg\s+\(GnuPG\)\s+(\d+)\.(\d+)/i', $out, $m) !== 1) {
            return false;
        }
        $majorRaw = $m[1] ?? null;
        $minorRaw = $m[2] ?? null;
        if (!is_string($majorRaw) || !is_string($minorRaw)) {
            return false;
        }
        $major = (int) $majorRaw;
        $minor = (int) $minorRaw;
        if ($major < 2 || ($major === 2 && $minor < 4)) {
            return false;
        }

        $dump = new Process([$gpgBinary, '--dump-options']);
        $dump->run();
        $opts = strtolower($dump->getOutput() . "\n" . $dump->getErrorOutput());
        return str_contains($opts, 'argon') || str_contains($opts, 'aead');
    }
}
