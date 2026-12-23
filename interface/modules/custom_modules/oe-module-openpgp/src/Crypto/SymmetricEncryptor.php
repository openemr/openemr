<?php

/**
 * Passphrase-based (--symmetric) OpenPGP encryption/decryption via gpg.
 *
 * Passphrases are NFC-normalized before being passed to gpg so that an
 * NFD-typed passphrase still decrypts packages created by this module.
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
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseEncoding;
use Throwable;

final readonly class SymmetricEncryptor
{
    public function __construct(
        private string $gpgBinary,
        private S2kCapability $s2k = new S2kCapability(),
    ) {
    }

    /**
     * Encrypt $plaintext with a passphrase using the given S2K method.
     *
     * @throws OpenPgpCryptoException
     */
    public function encrypt(string $plaintext, string $passphrase, S2kMethod $method): string
    {
        $passphrase = PassphraseEncoding::nfc($passphrase);
        $home = GpgHome::createTemporary();
        try {
            $inFile = $home->path . '/plain.bin';
            if (file_put_contents($inFile, $plaintext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write plaintext');
            }
            $args = [
                '--batch',
                '--yes',
                '--symmetric',
                '--armor',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                ...$this->s2k->symmetricEncryptArgs($method),
                '--output', '-',
                $inFile,
            ];
            [$code, $stdout, $stderr] = $home->run($this->gpgBinary, $args, $passphrase . "\n");
            if ($code !== 0 || $stdout === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg symmetric encrypt');
            }
            return $stdout;
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg symmetric encrypt');
        } finally {
            $home->destroy();
        }
    }

    /**
     * Decrypt a symmetric package. User input is NFC-normalized before gpg.
     *
     * @throws OpenPgpCryptoException
     */
    public function decrypt(string $ciphertext, string $passphrase): string
    {
        $passphrase = PassphraseEncoding::nfc($passphrase);
        $home = GpgHome::createTemporary();
        try {
            $inFile = $home->path . '/cipher.asc';
            if (file_put_contents($inFile, $ciphertext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write ciphertext');
            }
            $args = [
                '--batch',
                '--yes',
                '--decrypt',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--output', '-',
                $inFile,
            ];
            [$code, $stdout, $stderr] = $home->run($this->gpgBinary, $args, $passphrase . "\n");
            if ($code !== 0) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg symmetric decrypt');
            }
            return $stdout;
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg symmetric decrypt');
        } finally {
            $home->destroy();
        }
    }
}
