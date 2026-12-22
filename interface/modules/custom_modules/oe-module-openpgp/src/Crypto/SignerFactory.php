<?php

/**
 * Prefer PECL gnupg when loaded; otherwise gpg binary.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Crypto;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final readonly class SignerFactory
{
    public function __construct(
        private CryptoBackendDetector $detector,
    ) {
    }

    public function createSigner(): SignerInterface
    {
        if ($this->detector->hasGnupgExtension() && extension_loaded('gnupg')) {
            return new GnupgExtensionSigner();
        }
        $gpg = $this->detector->findGpgBinary();
        if ($gpg === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no crypto backend');
        }
        return new GpgBinarySigner($gpg);
    }

    public function createVerifier(): VerifierInterface
    {
        $gpg = $this->detector->findGpgBinary();
        if ($gpg === null) {
            // PECL-only installs: verification still goes through gpg when possible.
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg binary required for verify');
        }
        return new GpgBinaryVerifier($gpg);
    }
}
