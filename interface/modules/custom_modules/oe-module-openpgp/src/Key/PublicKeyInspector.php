<?php

/**
 * Read fingerprint (and basic validity) from an armored public key via gpg.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

use Composer\Pcre\Preg;
use OpenEMR\Modules\OpenPgp\Crypto\GpgHome;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final readonly class PublicKeyInspector
{
    public function __construct(
        private string $gpgBinary,
    ) {
    }

    /**
     * @return non-empty-string Primary key fingerprint (uppercase hex)
     */
    public function fingerprintFromArmored(string $armoredPublicKey): string
    {
        if (
            str_contains($armoredPublicKey, 'BEGIN PGP PRIVATE KEY')
            || str_contains($armoredPublicKey, 'BEGIN PGP SECRET KEY')
        ) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: secret key material rejected');
        }
        $home = GpgHome::createTemporary();
        try {
            [$code, $stdout, $stderr] = $home->run($this->gpgBinary, [
                '--batch',
                '--with-colons',
                '--import-options', 'show-only',
                '--import',
            ], $armoredPublicKey);
            $out = $stdout . "\n" . $stderr;
            if (Preg::match('/^(sec|ssb):/mi', $out) === 1) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: secret key material rejected');
            }
            if ($code !== 0 && !str_contains($out, 'fpr:')) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: inspect public key');
            }
            if (Preg::match('/^fpr:::::::::([A-F0-9]+):/mi', $out, $m) !== 1) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: fingerprint missing');
            }
            $fingerprint = $m[1] ?? null;
            if (!is_string($fingerprint)) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: fingerprint missing');
            }
            return strtoupper($fingerprint);
        } finally {
            $home->destroy();
        }
    }
}
