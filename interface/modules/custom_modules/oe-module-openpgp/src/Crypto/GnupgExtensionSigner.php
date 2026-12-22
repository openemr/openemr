<?php

/**
 * Detached signing via the PECL gnupg extension.
 *
 * Every PECL failure (including bare \Exception) is converted to
 * OpenPgpCryptoException so core fail-open can catch it.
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
use Throwable;

final class GnupgExtensionSigner implements SignerInterface
{
    /** @var null|callable(string, string, string): string */
    private $signCallback;

    /**
     * @param null|callable(string $payload, string $secretKeyArmored, string $passphrase): string $signCallback
     *        Test seam that replaces the PECL call.
     */
    public function __construct(?callable $signCallback = null)
    {
        $this->signCallback = $signCallback;
    }

    public function signDetached(string $payload, string $secretKeyArmored, string $passphrase): string
    {
        try {
            if ($this->signCallback !== null) {
                return ($this->signCallback)($payload, $secretKeyArmored, $passphrase);
            }
            return $this->signWithExtension($payload, $secretKeyArmored, $passphrase);
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Includes bare \Exception from PECL gnupg.
            throw OpenPgpCryptoException::fromThrowable($e, 'gnupg sign');
        }
    }

    private function signWithExtension(string $payload, string $secretKeyArmored, string $passphrase): string
    {
        if (!extension_loaded('gnupg')) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gnupg extension missing');
        }

        $home = GpgHome::createTemporary();
        $previousHome = getenv('GNUPGHOME');
        $hadPreviousHome = $previousHome !== false;
        try {
            // Import via gpg binary into temp home, then point PECL at it when possible.
            // PECL putenv GNUPGHOME is the portable approach.
            putenv('GNUPGHOME=' . $home->path);
            /** @var \gnupg $gpg */
            $gpg = new \gnupg();
            $gpg->seterrormode(\gnupg::ERROR_EXCEPTION);
            $import = $gpg->import($secretKeyArmored);
            $fingerprintRaw = is_array($import) ? ($import['fingerprint'] ?? null) : null;
            if (!is_string($fingerprintRaw) || $fingerprintRaw === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gnupg import');
            }
            $fingerprint = $fingerprintRaw;
            if (!$gpg->addsignkey($fingerprint, $passphrase)) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gnupg addsignkey');
            }
            $gpg->setsignmode(\gnupg::SIG_MODE_DETACH);
            $signature = $gpg->sign($payload);
            if (!is_string($signature) || $signature === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gnupg sign empty');
            }
            return $signature;
        } finally {
            if ($hadPreviousHome) {
                putenv('GNUPGHOME=' . $previousHome);
            } else {
                putenv('GNUPGHOME');
            }
            $home->destroy();
        }
    }
}
